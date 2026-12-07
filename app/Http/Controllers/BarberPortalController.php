<?php
namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\AppointmentEvent;
use App\Models\Barber;
use App\Models\TimeOff;
use App\Models\WorkSchedule;
use App\Services\AppointmentCompletionService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class BarberPortalController
{
    private function respond(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data,$status)->header('Cache-Control','private, no-store');
    }

    private function account(Request $request): ?\App\Models\User
    {
        return app(\App\Services\StaffAccess::class)->barberAccount($request);
    }

    private function profile(\App\Models\User $account): array
    {
        $barber = Barber::findOrFail($account->barber_id);
        return ['id'=>$barber->id,'name'=>$barber->name,'subtitle'=>$barber->subtitle,
            'photo_url'=>$barber->photo_url,'email'=>$account->email];
    }

    public function session(Request $request): JsonResponse
    {
        $account = $this->account($request);
        return $this->respond(['profile'=>$account ? $this->profile($account) : null]);
    }

    public function agenda(Request $request, AppointmentCompletionService $completion): JsonResponse
    {
        $account = $this->account($request);
        if (! $account) return $this->respond(['message'=>'Inicia sesión como barbero.'],401);
        $data = $request->validate(['date'=>['nullable','date_format:Y-m-d']]);
        $day = $data['date'] ?? now(config('app.timezone'))->toDateString();
        // Solo cerrar citas de este profesional en esta consulta.
        $completion->completeExpired((int)$account->barber_id);
        $appointments = Appointment::where('barber_id',$account->barber_id)->whereDate('starts_at',$day)
            ->with(['client:id,name,phone','service:id,name,duration_minutes'])->orderBy('starts_at')->orderBy('id')->get()
            ->map(fn ($a)=>[
                'id'=>$a->id,'time'=>$a->starts_at->format('H:i'),'end_time'=>$a->ends_at->format('H:i'),
                'status'=>$a->status,'client_name'=>$a->client->name,'phone'=>$a->client->phone,
                'service'=>$a->service->name,'price_cents'=>$a->price_cents,
            ]);
        return $this->respond(['date'=>$day,'appointments'=>$appointments]);
    }

    public function schedules(Request $request): JsonResponse
    {
        $account = $this->account($request);
        if (! $account) return $this->respond(['message'=>'Inicia sesión como barbero.'],401);
        $blocks = WorkSchedule::where('barber_id',$account->barber_id)->where('enabled',true)
            ->orderBy('weekday')->orderBy('sort_order')->get()->groupBy('weekday');
        return $this->respond([
            'rules'=>collect(range(0,6))->map(fn ($day)=>[
                'weekday'=>$day,'blocks'=>($blocks[$day] ?? collect())->map(fn ($b)=>[
                    'opens_at'=>substr($b->opens_at,0,5),'closes_at'=>substr($b->closes_at,0,5),
                ])->values(),
            ]),
            'time_offs'=>TimeOff::where('barber_id',$account->barber_id)
                ->where(fn ($q)=>$q->whereDate('day','>=',now()->toDateString())->orWhereDate('ends_on','>=',now()->toDateString()))
                ->orderBy('day')->get(['id','day','ends_on','reason']),
        ]);
    }

    public function updateSchedules(Request $request, \App\Services\WorkScheduleEditor $editor): JsonResponse
    {
        $account = $this->account($request);
        if (! $account) return $this->respond(['message'=>'Inicia sesión como barbero.'],401);
        $data = $request->validate([
            'barber_id'=>['prohibited'],
            'booking_days_ahead'=>['prohibited'],
        ] + $editor::rules());

        DB::transaction(function () use ($account,$data,$editor,$request) {
            // Igual orden de bloqueo que la administración y el motor de reservas.
            $barber = $this->lockOwnBarber($request,$account);
            $editor->replaceLocked($barber,$data['rules']);
        },3);
        return $this->respond(['ok'=>true,'message'=>'Horario actualizado. Las citas existentes se conservan.']);
    }

    private function lockOwnBarber(Request $request, \App\Models\User $account): Barber
    {
        $barber = Barber::whereKey($account->barber_id)->lockForUpdate()->first();
        $fresh = \App\Models\User::whereKey($account->id)->lockForUpdate()->first();
        abort_unless($barber && $barber->active && $fresh && ! $fresh->is_admin
            && $fresh->barber_access_enabled && (int)$fresh->barber_id === (int)$barber->id
            && $fresh->barber_access_version === $request->session()->get('barber_access_version'),401);
        return $barber;
    }

    public function timeOffStore(Request $request, \App\Services\TimeOffEditor $editor): JsonResponse
    {
        $account = $this->account($request);
        if (! $account) return $this->respond(['message'=>'Inicia sesión como barbero.'],401);
        $rules = $editor::rules();
        $rules['day'][] = 'after_or_equal:'.now(config('app.timezone'))->toDateString();
        $data = $request->validate(['barber_id'=>['prohibited']] + $rules);
        try {
            $off = DB::transaction(function () use ($request,$account,$data,$editor) {
                return $editor->storeLocked($this->lockOwnBarber($request,$account),$data);
            },3);
            return $this->respond(['time_off'=>$off,'message'=>'Fechas bloqueadas para nuevas reservas.'],201);
        } catch (\App\Services\BookingConflict $e) {
            return $this->respond(['message'=>$e->getMessage()],409);
        }
    }

    public function timeOffDestroy(Request $request, int $id, \App\Services\TimeOffEditor $editor): JsonResponse
    {
        $account = $this->account($request);
        if (! $account) return $this->respond(['message'=>'Inicia sesión como barbero.'],401);
        DB::transaction(function () use ($request,$account,$id,$editor) {
            $editor->removeLocked($this->lockOwnBarber($request,$account),$id);
        },3);
        return $this->respond(['ok'=>true,'message'=>'Bloqueo retirado.']);
    }

    public function password(Request $request): JsonResponse
    {
        $account = $this->account($request);
        if (! $account) return $this->respond(['message'=>'Inicia sesión como barbero.'],401);
        $data = $request->validate(['current_password'=>['required','string','max:72'],
            'password'=>['required','string','min:12','max:72','confirmed']]);
        $version = DB::transaction(function () use ($account,$data) {
            $locked = \App\Models\User::whereKey($account->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->barber_access_enabled && $locked->barber_access_version === $account->barber_access_version,401);
            if (! Hash::check($data['current_password'],$locked->password)) {
                throw ValidationException::withMessages(['current_password'=>'La contraseña actual es incorrecta.']);
            }
            $locked->password = $data['password'];
            $locked->barber_access_version++;
            $locked->save();
            return $locked->barber_access_version;
        },3);
        $request->session()->regenerate();
        $request->session()->put('barber_access_version',$version);
        return $this->respond(['ok'=>true,'csrf_token'=>csrf_token()]);
    }

}
