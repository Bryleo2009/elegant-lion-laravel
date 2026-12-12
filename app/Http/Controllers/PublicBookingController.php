<?php
namespace App\Http\Controllers;

use App\Models\Barber;
use App\Models\Client;
use App\Models\Service;
use App\Services\BookingConflict;
use App\Services\BookingService;
use App\Services\BookingPriceChanged;
use App\Services\BookingRestricted;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;

class PublicBookingController extends Controller
{
    public function setup(): JsonResponse
    {
        return response()->json([
            'barbers' => Barber::where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id','name','subtitle','booking_days_ahead','photo_path']),
            'services' => Service::where('active', true)->orderBy('price_cents')->get(['id','name','duration_minutes','price_cents']),
            'notice_minutes' => config('booking.notice_minutes'),
            'days_ahead' => config('booking.days_ahead'),
            'today' => now()->toDateString(),
            'booking_contact_whatsapp' => config('booking.contact_whatsapp'),
        ]);
    }

    public function barberPhoto(Barber $barber, string $filename)
    {
        // Extensionless versioned URLs reach Laravel even when Nginx handles static image extensions.
        // Accept the old full filename as well for backward compatibility.
        abort_unless($barber->photo_path && in_array($filename, [
            pathinfo($barber->photo_path, PATHINFO_FILENAME),
            basename($barber->photo_path),
        ], true), 404);
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        abort_unless($disk->exists($barber->photo_path), 404);
        return $disk->response($barber->photo_path, null, [
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Consulta únicamente existencia, sin exponer nombres ni otros datos personales. */
    public function lookupClient(Request $request): JsonResponse
    {
        $request->merge(['phone' => preg_replace('/\D+/', '', (string) $request->input('phone', ''))]);
        $data = $request->validate([
            'phone' => ['required', 'regex:/^9[0-9]{8}$/'],
        ]);

        $client = Client::where('phone', $data['phone'])->first(['id', 'booking_restricted']);
        $result = ['exists' => $client !== null];
        if ($client?->booking_restricted) $result['restricted'] = true;

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function availability(Request $request, BookingService $booking): JsonResponse
    {
        $data = $request->validate([
            'barber_id' => ['required', 'integer', 'exists:barbers,id'],
            'service_id' => ['required', 'integer', 'exists:services,id'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
        return response()->json(['slots' => $booking->availability($data['barber_id'], $data['service_id'], $data['date']),
            'quote' => app(\App\Services\TemporaryPricing::class)->quote(Service::findOrFail($data['service_id']), $data['date'])])
            ->header('Cache-Control', 'no-store');
    }

    /** Disponibilidad real por profesional, para mostrar alternativas sin mezclar agendas. */
    public function availabilityOverview(Request $request, BookingService $booking): JsonResponse
    {
        $data = $request->validate([
            'service_id' => ['required', 'integer', 'exists:services,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'days' => ['sometimes', 'integer', 'between:1,3'],
        ]);

        $timezone = config('app.timezone', 'America/Lima');
        $today = CarbonImmutable::today($timezone);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $data['date'], $timezone);
        if ($start->lt($today) || $start->gt($today->addDays(89))) {
            throw ValidationException::withMessages(['date' => 'La fecha está fuera del rango de reservas.']);
        }

        $barbers = Barber::where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id']);
        $dates = [];
        for ($offset = 0; $offset < ($data['days'] ?? 1); $offset++) {
            $day = $start->addDays($offset)->toDateString();
            $dates[$day] = [];
            foreach ($barbers as $barber) {
                $dates[$day][$barber->id] = $booking->availability($barber->id, $data['service_id'], $day);
            }
        }

        return response()->json(['dates' => $dates])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, BookingService $booking): JsonResponse
    {
        $request->merge(['phone' => preg_replace('/\D+/', '', (string) $request->input('phone', ''))]);
        $data = $request->validate([
            'barber_id' => ['required', 'integer', 'exists:barbers,id'],
            'service_id' => ['required', 'integer', 'exists:services,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'client_name' => ['nullable', 'string', 'min:3', 'max:120'],
            'phone' => ['required', 'regex:/^9[0-9]{8}$/'],
            'idempotency_key' => ['required', 'uuid'],
            'expected_price_cents' => ['sometimes', 'required', 'integer', 'min:0'],
        ]);
        if (! Client::where('phone', $data['phone'])->exists()
            && trim((string) ($data['client_name'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'client_name' => 'Ingresa tu nombre completo para registrarte.',
            ]);
        }
        try {
            $appointment = $booking->book($data);
            return response()->json(['appointment' => [
                'id' => $appointment->id,
                'status' => $appointment->status,
                'date' => $appointment->starts_at->format('Y-m-d'),
                'time' => $appointment->starts_at->format('H:i'),
                'barber' => $appointment->barber_display_name,
                'service' => $appointment->service->name,
                'name' => $appointment->client->name,
                'price_cents' => $appointment->price_cents,
            ]], 201);
        } catch (BookingPriceChanged $e) {
            return response()->json(['code' => 'BOOKING_PRICE_CHANGED', 'message' => $e->getMessage()], 409);
        } catch (BookingRestricted $e) {
            return response()->json(['code' => 'BOOKING_RESTRICTED', 'message' => $e->getMessage()], 403)
                ->header('Cache-Control', 'private, no-store');
        } catch (BookingConflict $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }
}
