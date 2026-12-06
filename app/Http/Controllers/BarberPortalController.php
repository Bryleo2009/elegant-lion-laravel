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
        $account = Auth::guard('barber')->user();
        if (! $account || $account->is_admin || ! $account->barber_id || ! $account->barber_access_enabled
            || $request->session()->get('barber_access_version') !== $account->barber_access_version
            || ! Barber::whereKey($account->barber_id)->where('active',true)->exists()) return null;
        return $account;
    }

    private function profile(\App\Models\User $account): array
    {
        $barber = Barber::findOrFail($account->barber_id);
        return ['id'=>$barber->id,'name'=>$barber->name,'subtitle'=>$barber->subtitle,
            'photo_url'=>$barber->photo_url,'email'=>$account->email];
    }

    public function login(Request $request): JsonResponse
    {
        $request->merge(['email'=>mb_strtolower(trim((string)$request->input('email','')))]);
        $data = $request->validate(['email'=>['required','email','max:191'],'password'=>['required','string','max:72']]);
        $guard = Auth::guard('barber');
        if (! $guard->attempt($data + ['is_admin'=>false,'barber_access_enabled'=>true], false)) {
            throw ValidationException::withMessages(['email'=>'Credenciales incorrectas o acceso deshabilitado.']);
        }
        $account = $guard->user();
        if (! $account->barber_id || ! Barber::whereKey($account->barber_id)->where('active',true)->exists()) {
            $guard->logout();
            $request->session()->forget('barber_access_version');
            throw ValidationException::withMessages(['email'=>'Credenciales incorrectas o acceso deshabilitado.']);
        }
        $request->session()->regenerate();
        $request->session()->put('barber_access_version',$account->barber_access_version);
        return $this->respond(['profile'=>$this->profile($account),'csrf_token'=>csrf_token()]);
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
            $barber = Barber::whereKey($account->barber_id)->lockForUpdate()->first();
            $fresh = \App\Models\User::whereKey($account->id)->lockForUpdate()->first();
            abort_unless($barber && $barber->active && $fresh && ! $fresh->is_admin
                && $fresh->barber_access_enabled && (int)$fresh->barber_id === (int)$barber->id
                && $fresh->barber_access_version === $request->session()->get('barber_access_version'),401);
            $editor->replaceLocked($barber,$data['rules']);
        },3);
        return $this->respond(['ok'=>true,'message'=>'Horario actualizado. Las citas existentes se conservan.']);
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

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('barber')->logout();
        $request->session()->forget('barber_access_version');
        return $this->respond(['ok'=>true]);
    }
}
