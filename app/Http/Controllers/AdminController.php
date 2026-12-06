<?php
namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\AppointmentEvent;
use App\Models\Barber;
use App\Models\Client;
use App\Models\Service;
use App\Models\TimeOff;
use App\Models\WorkSchedule;
use App\Services\AppointmentCompletionService;
use App\Services\BookingConflict;
use App\Services\BookingService;
use App\Services\BookingPriceChanged;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required','email'], 'password' => ['required','string']]);
        if (! Auth::attempt($data)) throw ValidationException::withMessages(['email' => 'Credenciales incorrectas.']);
        if (! $request->user()?->is_admin) {
            Auth::logout();
            throw ValidationException::withMessages(['email' => 'No tienes permisos de administración.']);
        }
        $request->session()->regenerate();
        return response()->json(['user' => $request->user()->only(['id','name','email'])]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return response()->json(['ok' => true, 'csrf_token' => csrf_token()]);
    }

    public function session(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $request->user()?->is_admin ? $request->user()->only(['id','name','email']) : null,
        ]);
    }

    public function overview(Request $request, AppointmentCompletionService $completion): JsonResponse
    {
        $completion->completeExpired();
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'barber_id' => ['sometimes', 'required', 'integer', 'exists:barbers,id'],
        ]);
        $day = $filters['date'] ?? now()->toDateString();
        $query = Appointment::with(['client:id,name,phone,booking_restricted','barber:id,name','service:id,name,duration_minutes,price_cents'])
            ->whereDate('starts_at', $day);
        if (isset($filters['barber_id'])) {
            $query->where('barber_id', $filters['barber_id']);
        }
        $query->orderBy('starts_at');
        $appointments = $query->get();
        $autoCompletedIds = AppointmentEvent::query()
            ->whereIn('appointment_id', $appointments->pluck('id'))
            ->where('to_status', 'completed')
            ->where('note', AppointmentCompletionService::AUDIT_NOTE)
            ->pluck('appointment_id')->flip();

        $appointments->each(function (Appointment $item) use ($autoCompletedIds) {
            $item->setAttribute('day', $item->starts_at->format('Y-m-d'));
            $item->setAttribute('time', $item->starts_at->format('H:i'));
            $item->setAttribute('auto_completed', $item->status === 'completed' && $autoCompletedIds->has($item->id));
        });
        return response()->json([
            'appointments' => $appointments,
            'stats' => [
                'total' => $appointments->count(),
                'confirmed' => $appointments->where('status', 'confirmed')->count(),
                'completed' => $appointments->where('status', 'completed')->count(),
                'no_show' => $appointments->where('status', 'no_show')->count(),
            ],
        ]);
    }

    public function manualBooking(Request $request, BookingService $booking): JsonResponse
    {
        $request->merge(['phone' => preg_replace('/\D+/', '', (string) $request->input('phone', ''))]);
        $data = $request->validate([
            'barber_id' => ['required', 'integer', 'exists:barbers,id'],
            'service_id' => ['required', 'integer', 'exists:services,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'client_name' => ['required', 'string', 'min:3', 'max:120'],
            'phone' => ['required', 'regex:/^9[0-9]{8}$/'],
            'idempotency_key' => ['required', 'uuid'],
            'expected_price_cents' => ['sometimes', 'required', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        try {
            return response()->json(['appointment' => $booking->book($data, 'admin', $request->user()->id)], 201);
        } catch (BookingPriceChanged $e) {
            return response()->json(['code' => 'BOOKING_PRICE_CHANGED', 'message' => $e->getMessage()], 409);
        } catch (BookingConflict $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function status(Request $request, Appointment $appointment, BookingService $booking): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:cancelled,completed,no_show']]);
        try {
            return response()->json(['appointment' => $booking->changeStatus($appointment, $data['status'], $request->user()->id)]);
        } catch (BookingConflict $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function clients(Request $request): JsonResponse
    {
        $query = Client::query()->withCount([
            'appointments as visits' => fn ($q) => $q->where('status', 'completed'),
            'appointments as no_shows' => fn ($q) => $q->where('status', 'no_show'),
            'appointments as cancellations' => fn ($q) => $q->where('status', 'cancelled'),
        ])->addSelect(['last_restrictable_appointment_id' => Appointment::select('id')
            ->whereColumn('client_id', 'clients.id')->whereIn('status', ['no_show', 'cancelled'])
            ->latest('starts_at')->orderByDesc('id')->limit(1)]);
        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(fn ($q) => $q->where('name', 'like', "%$search%")
                ->orWhere('phone', 'like', "%$search%"));
        }
        return response()->json(['clients' => $query->latest()->limit(200)->get()]);
    }

    public function clientStore(Request $request): JsonResponse
    {
        $request->merge(['phone' => preg_replace('/\D+/', '', (string) $request->input('phone', ''))]);
        $data = $request->validate([
            'name' => ['required','string','min:3','max:120'],
            'phone' => ['required','regex:/^9[0-9]{8}$/','unique:clients,phone'],
            'notes' => ['nullable','string','max:1000'],
        ]);
        return response()->json(['client' => Client::create($data)], 201);
    }

    public function clientUpdate(Request $request, Client $client): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes','required','string','min:3','max:120'],
            'notes' => ['nullable','string','max:1000'],
            'active' => ['sometimes','required','boolean'],
        ]);
        $client->update($data);
        // Archivar no elimina citas ni historial de inasistencias.
        return response()->json(['client' => $client]);
    }

    public function bookingRestrictionHistory(Client $client): JsonResponse
    {
        return response()->json(['restrictions' => DB::table('client_booking_restrictions as r')
            ->leftJoin('users as restricted_user', 'restricted_user.id', '=', 'r.restricted_by')
            ->leftJoin('users as released_user', 'released_user.id', '=', 'r.released_by')
            ->where('r.client_id', $client->id)
            ->orderByDesc('r.id')
            ->get(['r.id', 'r.appointment_id', 'r.reason', 'r.restricted_at', 'r.released_at',
                'r.release_reason', 'restricted_user.name as restricted_by_name', 'released_user.name as released_by_name'])]);
    }

    public function restrictBooking(Request $request, Client $client): JsonResponse
    {
        $data = $request->validate([
            'appointment_id' => ['required', 'integer', 'exists:appointments,id'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        return DB::transaction(function () use ($request, $client, $data) {
            $client = Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $appointment = Appointment::whereKey($data['appointment_id'])->where('client_id', $client->id)
                ->whereIn('status', ['no_show', 'cancelled'])->first();
            if (! $appointment) {
                return response()->json(['message' => 'La restricción requiere una cita cancelada o una inasistencia registrada de este cliente.'], 409);
            }
            if (! $client->booking_restricted) {
                $client->forceFill(['booking_restricted' => true])->save();
                DB::table('client_booking_restrictions')->insert([
                    'client_id' => $client->id,
                    'appointment_id' => $data['appointment_id'],
                    'reason' => $data['reason'] ?? ($appointment->status === 'cancelled' ? 'Cancelación de una reserva.' : 'Inasistencia a una reserva.'),
                    'restricted_by' => $request->user()->id,
                    'restricted_at' => now(),
                ]);
            }
            return response()->json(['client' => $client]);
        }, 3);
    }

    public function releaseBooking(Request $request, Client $client): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        return DB::transaction(function () use ($request, $client, $data) {
            $client = Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
            if ($client->booking_restricted) {
                DB::table('client_booking_restrictions')->where('client_id', $client->id)
                    ->whereNull('released_at')->update([
                        'released_by' => $request->user()->id,
                        'released_at' => now(),
                        'release_reason' => $data['reason'] ?? 'Habilitación manual.',
                    ]);
                $client->forceFill(['booking_restricted' => false])->save();
            }
            return response()->json(['client' => $client]);
        }, 3);
    }

    public function barbers(): JsonResponse
    {
        return response()->json(['barbers' => Barber::with('account:id,barber_id,email,barber_access_enabled')->withCount([
            'appointments as pending_appointments_count' => fn ($q) => $q->where('status', 'confirmed')->where('ends_at', '>', now()),
        ])->orderBy('sort_order')->orderBy('name')->get(),
            'photo_limits' => app(\App\Services\BarberPhotoLimits::class)->limits(),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function barberPhotoMessages(): array
    {
        return [
            'photo.uploaded' => 'No se pudo recibir la fotografía. Verifica el límite de carga del servidor o intenta con una imagen más pequeña.',
            'photo.image' => 'Selecciona una fotografía válida.',
            'photo.mimes' => 'La fotografía debe ser JPG, PNG o WEBP.',
            'photo.max' => 'La fotografía no debe superar los 3 MB.',
            'photo.dimensions' => 'La fotografía no debe superar los 4096 × 4096 píxeles.',
        ];
    }

    private function validatePhotoTransport(Request $request): void
    {
        $photo = $request->file('photo');
        if (! $photo instanceof \Symfony\Component\HttpFoundation\File\UploadedFile || $photo->isValid()) return;

        $message = match ($photo->getError()) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'La fotografía supera el límite de carga del servidor. Intenta con una imagen más pequeña o contacta con soporte.',
            UPLOAD_ERR_PARTIAL => 'La fotografía se recibió incompleta. Vuelve a intentar la carga.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'El servidor no pudo recibir la fotografía. Contacta con soporte.',
            default => $this->barberPhotoMessages()['photo.uploaded'],
        };
        throw \Illuminate\Validation\ValidationException::withMessages(['photo' => $message]);
    }

    private function storeBarberPhoto(Request $request): ?string
    {
        if (! $request->hasFile('photo')) return null;
        $path = $request->file('photo')->store('barber-photos', 'local');
        if (! $path) throw new \RuntimeException('No se pudo guardar la foto del barbero.');
        return $path;
    }

    public function barberStore(Request $request): JsonResponse
    {
        $this->validatePhotoTransport($request);
        $data = $request->validate([
            'name' => ['required','string','min:2','max:100'],
            'subtitle' => ['nullable','string','max:120'],
            'booking_days_ahead' => ['sometimes','integer','between:1,90'],
            'photo' => ['nullable','image','mimes:jpg,jpeg,png,webp','max:3072','dimensions:max_width=4096,max_height=4096'],
        ], $this->barberPhotoMessages());
        unset($data['photo']);
        $photo = $this->storeBarberPhoto($request);
        if ($photo) $data['photo_path'] = $photo;
        try {
            $barber = DB::transaction(function () use ($data) {
                $barber = Barber::create($data);
                foreach (range(1, 6) as $day) WorkSchedule::create([
                    'barber_id' => $barber->id, 'weekday' => $day,
                    'sort_order' => 0, 'enabled' => true, 'opens_at' => '10:00:00', 'closes_at' => '19:00:00',
                ]);
                return $barber;
            });
        } catch (\Throwable $e) {
            if ($photo) Storage::disk('local')->delete($photo);
            throw $e;
        }
        return response()->json(['barber' => $barber], 201);
    }

    public function barberUpdate(Request $request, Barber $barber): JsonResponse
    {
        $this->validatePhotoTransport($request);
        $data = $request->validate([
            'name' => ['sometimes','required','string','min:2','max:100'],
            'subtitle' => ['nullable','string','max:120'],
            'active' => ['sometimes','required','boolean'],
            'booking_days_ahead' => ['sometimes','required','integer','between:1,90'],
            'photo' => ['nullable','image','mimes:jpg,jpeg,png,webp','max:3072','dimensions:max_width=4096,max_height=4096'],
            'remove_photo' => ['sometimes','boolean'],
        ], $this->barberPhotoMessages());
        unset($data['photo'], $data['remove_photo']);
        $photo = $this->storeBarberPhoto($request);
        if ($photo) $data['photo_path'] = $photo;
        elseif ($request->boolean('remove_photo')) $data['photo_path'] = null;
        try {
            [$barber, $oldPhoto] = DB::transaction(function () use ($barber, $data) {
                $barber = Barber::whereKey($barber->id)->lockForUpdate()->firstOrFail();
                $oldPhoto = $barber->photo_path;
                $barber->update($data);
                if (array_key_exists('active', $data) && ! $barber->active) {
                    $barber->account()->increment('barber_access_version');
                }
                return [$barber, $oldPhoto];
            }, 3);
        } catch (\Throwable $e) {
            if ($photo) Storage::disk('local')->delete($photo);
            throw $e;
        }
        if ($oldPhoto && $oldPhoto !== $barber->photo_path) Storage::disk('local')->delete($oldPhoto);
        return response()->json(['barber' => $barber]);
    }

    public function barberDestroy(Request $request, Barber $barber): JsonResponse
    {
        $request->validate(['cancel_pending' => ['sometimes','boolean']]);
        $result = DB::transaction(function () use ($request, $barber) {
            // Mismo orden de locks que el motor de reservas.
            $barber = Barber::whereKey($barber->id)->lockForUpdate()->firstOrFail();
            $pending = $barber->appointments()->where('status', 'confirmed')->lockForUpdate()->get();
            $now = now();
            $future = $pending->filter(fn ($a) => $a->ends_at->gt($now));
            if ($future->isNotEmpty() && ! $request->boolean('cancel_pending')) {
                return ['conflict' => $future->count()];
            }
            foreach ($pending as $appointment) {
                $status = $appointment->ends_at->lte($now) ? 'completed' : 'cancelled';
                $appointment->update(['status' => $status]);
                $appointment->events()->create([
                    'user_id' => $status === 'completed' ? null : $request->user()->id,
                    'from_status' => 'confirmed', 'to_status' => $status,
                    'note' => $status === 'completed' ? AppointmentCompletionService::AUDIT_NOTE : 'Cancelación por eliminación del barbero.',
                ]);
            }
            // Conserva las reservas, los eventos y los snapshots; libera los slots y la FK queda NULL.
            DB::table('appointments')->where('barber_id', $barber->id)->whereNull('barber_name')->update(['barber_name' => $barber->name]);
            DB::table('appointments')->where('barber_id', $barber->id)->whereNull('barber_original_id')->update(['barber_original_id' => $barber->id]);
            DB::table('appointment_slots')->where('barber_id', $barber->id)->delete();
            $photo = $barber->photo_path;
            $barber->delete();
            return ['photo' => $photo, 'cancelled' => $future->count()];
        }, 3);
        if (isset($result['conflict'])) {
            return response()->json(['code' => 'BARBER_PENDING_APPOINTMENTS', 'pending_count' => $result['conflict'],
                'message' => 'Este barbero tiene citas pendientes. Confirma su cancelación antes de eliminarlo.'], 409);
        }
        if ($result['photo']) Storage::disk('local')->delete($result['photo']);
        return response()->json(['ok' => true, 'cancelled' => $result['cancelled'], 'message' => 'Barbero eliminado. Historial conservado.']);
    }

    public function services(): JsonResponse { return response()->json(['services' => Service::orderBy('name')->get()]); }

    public function serviceStore(Request $request): JsonResponse
    {
        $data = $this->validateService($request);
        return response()->json(['service' => Service::create($data)], 201);
    }

    public function serviceUpdate(Request $request, Service $service): JsonResponse
    {
        $data = $this->validateService($request);
        $service->update($data);
        return response()->json(['service' => $service]);
    }

    public function serviceDestroy(Service $service): JsonResponse
    {
        if ($service->appointments()->exists()) {
            return response()->json(['message' => 'Este servicio tiene reservas registradas. Desactívalo para conservar el historial.'], 409);
        }
        $service->delete();
        return response()->json(['ok' => true]);
    }

    private function validateService(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required','string','min:2','max:100'],
            'duration_minutes' => ['required','integer','between:15,180'],
            'price_cents' => ['required','integer','min:0'],
            'active' => ['sometimes','boolean'],
        ]);
        if ($data['duration_minutes'] % 15 !== 0) {
            throw ValidationException::withMessages(['duration_minutes' => 'La duración debe ser múltiplo de 15 minutos.']);
        }
        return $data;
    }

    public function schedules(Request $request): JsonResponse
    {
        $data = $request->validate(['barber_id' => ['required','integer','exists:barbers,id']]);
        $blocks = WorkSchedule::where('barber_id', $data['barber_id'])->where('enabled', true)
            ->orderBy('weekday')->orderBy('sort_order')->get()->groupBy('weekday');
        return response()->json([
            'barber' => Barber::findOrFail($data['barber_id'])->only(['id','name','booking_days_ahead']),
            'rules' => collect(range(0, 6))->map(fn ($weekday) => [
                'weekday' => $weekday,
                'blocks' => ($blocks[$weekday] ?? collect())->map(fn ($block) => [
                    'opens_at' => substr($block->opens_at, 0, 5),
                    'closes_at' => substr($block->closes_at, 0, 5),
                ])->values(),
            ]),
            'time_offs' => TimeOff::where('barber_id', $data['barber_id'])->orderBy('day')->get(),
        ]);
    }

    public function scheduleUpdate(Request $request, \App\Services\WorkScheduleEditor $editor): JsonResponse
    {
        $data = $request->validate([
            'barber_id' => ['required','integer','exists:barbers,id'],
            'booking_days_ahead' => ['required','integer','between:1,90'],
        ] + $editor::rules());
        DB::transaction(function () use ($data,$editor) {
            $barber = Barber::whereKey($data['barber_id'])->lockForUpdate()->firstOrFail();
            $editor->replaceLocked($barber,$data['rules']);
            $barber->update(['booking_days_ahead'=>$data['booking_days_ahead']]);
        },3);
        return response()->json(['ok'=>true,'message'=>'Los cambios aplican a nuevas reservas; no cancelan citas existentes.']);
    }

    public function timeOffStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'barber_id' => ['required','integer','exists:barbers,id'],
            'day' => ['required','date_format:Y-m-d'],
            'ends_on' => ['required','date_format:Y-m-d','after_or_equal:day'],
            'reason' => ['nullable','string','max:200'],
        ]);
        try {
            $off = DB::transaction(function () use ($data) {
                Barber::whereKey($data['barber_id'])->lockForUpdate()->firstOrFail();
                if (Appointment::where('barber_id', $data['barber_id'])
                    ->whereBetween('starts_at', [$data['day'].' 00:00:00', $data['ends_on'].' 23:59:59'])
                    ->where('status', 'confirmed')->exists()) {
                    throw new BookingConflict('Hay citas confirmadas dentro del rango. Cancélalas antes de bloquearlo.');
                }
                return TimeOff::updateOrCreate(
                    ['barber_id' => $data['barber_id'], 'day' => $data['day']],
                    ['ends_on' => $data['ends_on'], 'reason' => $data['reason'] ?? null]
                );
            });
            return response()->json(['time_off' => $off], 201);
        } catch (BookingConflict $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function timeOffDestroy(TimeOff $timeOff): JsonResponse
    {
        DB::transaction(function () use ($timeOff) {
            Barber::whereKey($timeOff->barber_id)->lockForUpdate()->firstOrFail();
            $timeOff->delete();
        });
        return response()->json(['ok' => true]);
    }
}
