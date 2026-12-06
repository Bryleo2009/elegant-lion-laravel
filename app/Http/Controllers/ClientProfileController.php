<?php
namespace App\Http\Controllers;

use App\Models\Client;
use App\Services\ClientProfileQuestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

class ClientProfileController extends Controller
{
    private const COOKIE = 'elegant_lion_profile';
    private const MESSAGE = 'No pudimos verificar tu acceso. Si necesitas ayuda, comunícate con la barbería.';
    private const PHONE_LIMIT = 2;
    private const IP_LIMIT = 20;
    private const LIMIT_MESSAGE = 'Demasiados intentos de acceso. Inténtalo más tarde o comunícate con la barbería.';

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }

    private function key(string $type, string $value): string
    {
        return $type.':'.hash_hmac('sha256', $value, (string) config('app.key'));
    }

    private function browser(Request $request): string
    {
        if (! $request->session()->has('profile_browser')) {
            $request->session()->put('profile_browser', bin2hex(random_bytes(32)));
        }
        return $request->session()->get('profile_browser');
    }

    private function publicChallenge(array $challenge): array
    {
        return ['id' => $challenge['id'], 'question' => $challenge['question'],
            'options' => $challenge['options'], 'expires_at' => $challenge['expires_at']];
    }

    private function decode(?string $value): ?array
    {
        return $value ? json_decode($value, true) : null;
    }

    public function challenge(Request $request, ClientProfileQuestions $questions): JsonResponse
    {
        $request->merge(['phone' => preg_replace('/\D+/', '', (string) $request->input('phone', ''))]);
        $data = $request->validate(['phone' => ['required', 'regex:/^9[0-9]{8}$/']]);
        $phoneKey = $this->key('p', $data['phone']);
        $ipKey = $this->key('i', (string) $request->ip());
        $browser = $this->browser($request);

        return DB::transaction(function () use ($request, $data, $questions, $phoneKey, $ipKey, $browser) {
            $keys = [$phoneKey, $ipKey];
            sort($keys);
            $rows = [];
            foreach ($keys as $key) {
                DB::table('client_profile_verifications')->insertOrIgnore([
                    'bucket' => $key, 'attempts' => 0, 'reset_at' => now()->addHours(24),
                ]);
                $row = DB::table('client_profile_verifications')->where('bucket', $key)->lockForUpdate()->first();
                if (now()->gte($row->reset_at)) {
                    $row->attempts = 0;
                    $row->reset_at = now()->addHours(24);
                    $row->challenge = null;
                    DB::table('client_profile_verifications')->where('bucket', $key)->update([
                        'attempts' => 0, 'reset_at' => $row->reset_at, 'challenge' => null,
                    ]);
                }
                $rows[$key] = $row;
            }
            $existing = $this->decode($rows[$phoneKey]->challenge);
            if ($existing && $existing['expires_at'] > now()->timestamp) {
                if (! hash_equals($existing['browser'], $browser)) return $this->response(['message' => self::MESSAGE], 429);
                $request->session()->put('profile_pending', $phoneKey);
                return $this->response(['challenge' => $this->publicChallenge($existing)]);
            }

            // Los desafíos emitidos cuentan como intentos, incluso si se abandonan.
            // Los límites son globales por teléfono e IP, no por cookie ni navegador.
            foreach ($rows as $key => $row) {
                $limit = $key === $phoneKey ? self::PHONE_LIMIT : self::IP_LIMIT;
                if ($row->attempts >= $limit) {
                    return $this->response(['message' => self::LIMIT_MESSAGE], 429);
                }
            }
            foreach ($keys as $key) {
                DB::table('client_profile_verifications')->where('bucket', $key)->increment('attempts');
            }
            $client = Client::where('phone', $data['phone'])->where('active', true)->first();
            $question = $client ? $questions->generate($client) : null;
            if (! $question) return $this->response(['message' => self::MESSAGE], 403);

            $challenge = $question + [
                'id' => bin2hex(random_bytes(16)), 'browser' => $browser,
                'client_id' => $client->id, 'expires_at' => now()->addMinutes(5)->timestamp,
            ];
            DB::table('client_profile_verifications')->where('bucket', $phoneKey)
                ->update(['challenge' => json_encode($challenge, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            $request->session()->put('profile_pending', $phoneKey);
            return $this->response(['challenge' => $this->publicChallenge($challenge)]);
        }, 3);
    }

    public function pending(Request $request): JsonResponse
    {
        $key = $request->session()->get('profile_pending');
        $browser = $request->session()->get('profile_browser');
        $row = $key ? DB::table('client_profile_verifications')->where('bucket', $key)->first() : null;
        $challenge = $this->decode($row?->challenge);
        if (! $browser || ! $challenge || $challenge['expires_at'] <= now()->timestamp
            || ! hash_equals($challenge['browser'], $browser)) {
            return $this->response(['challenge' => null]);
        }
        return $this->response(['challenge' => $this->publicChallenge($challenge)]);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge_id' => ['required', 'regex:/^[a-f0-9]{32}$/'],
            'option_id' => ['required', 'regex:/^[a-f0-9]{32}$/']]);
        $key = $request->session()->get('profile_pending');
        $browser = $request->session()->get('profile_browser');
        if (! $key || ! $browser) return $this->response(['message' => self::MESSAGE], 403);

        $token = DB::transaction(function () use ($request, $key, $browser, $data) {
            $row = DB::table('client_profile_verifications')->where('bucket', $key)->lockForUpdate()->first();
            $challenge = $this->decode($row?->challenge);
            if (! $challenge || ! hash_equals($challenge['browser'], $browser)
                || ! hash_equals($challenge['id'], $data['challenge_id'])) return null;

            // Consumir siempre antes de validar: la misma pregunta solo admite una respuesta.
            DB::table('client_profile_verifications')->where('bucket', $key)->update(['challenge' => null]);
            $request->session()->forget('profile_pending');
            if ($challenge['expires_at'] <= now()->timestamp
                || ! hash_equals($challenge['answer'], $data['option_id'])) return null;
            if (! Client::whereKey($challenge['client_id'])->where('active', true)->exists()) return null;

            $previous = $request->cookie(self::COOKIE);
            if (is_string($previous)) DB::table('client_profile_sessions')->where('token_hash', hash('sha256', $previous))->delete();
            $token = bin2hex(random_bytes(32));
            DB::table('client_profile_sessions')->insert([
                'token_hash' => hash('sha256', $token), 'client_id' => $challenge['client_id'],
                'expires_at' => now()->addHours(24),
            ]);
            return $token;
        }, 3);

        if (! $token) return $this->response(['message' => self::MESSAGE], 403);
        $cookie = cookie(self::COOKIE, $token, 1440, '/api/profile', null,
            (bool) (config('session.secure') ?? $request->isSecure()), true, false, 'lax');
        return $this->response(['verified' => true])->withCookie($cookie);
    }

    private function client(Request $request): ?Client
    {
        $token = $request->cookie(self::COOKIE);
        if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        $session = DB::table('client_profile_sessions')->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())->first();
        return $session ? Client::whereKey($session->client_id)->where('active', true)->first() : null;
    }

    public function show(Request $request): JsonResponse
    {
        $client = $this->client($request);
        if (! $client) return $this->response(['message' => 'Verifica tu identidad para acceder al perfil.'], 401);

        // Nunca aceptar client_id ni teléfono desde el frontend para consultar el historial.
        $map = fn ($a) => [
            'id' => $a->id, 'date' => $a->starts_at->format('Y-m-d'), 'time' => $a->starts_at->format('H:i'),
            'status' => $a->status, 'service' => $a->service->name, 'barber' => $a->barber_display_name,
            'price_cents' => $a->price_cents,
        ];
        $upcoming = $client->appointments()->with(['service:id,name', 'barber:id,name'])
            ->where('status', 'confirmed')->where('ends_at', '>', now())->orderBy('starts_at')->limit(30)->get()->map($map);
        $history = $client->appointments()->with(['service:id,name', 'barber:id,name'])
            ->where(fn ($q) => $q->where('status', '!=', 'confirmed')->orWhere('ends_at', '<=', now()))
            ->orderByDesc('starts_at')->orderByDesc('id')->paginate(5);
        return $this->response([
            'name' => $client->name,
            'booking_restricted' => (bool) $client->booking_restricted,
            'upcoming' => $upcoming,
            'history' => $history->getCollection()->map($map)->values(),
            'page' => $history->currentPage(), 'last_page' => $history->lastPage(),
            'total' => $history->total(), 'per_page' => $history->perPage(),
            'from' => $history->firstItem(), 'to' => $history->lastItem(),
        ]);
    }

    public function updateName(Request $request): JsonResponse
    {
        $client = $this->client($request);
        if (! $client) return $this->response(['message' => 'Verifica tu identidad para acceder al perfil.'], 401);

        $name = $request->input('name');
        if (is_string($name)) $request->merge(['name' => trim(preg_replace('/\s+/u', ' ', $name) ?? $name)]);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120', 'regex:/^[\p{L}\p{M}][\p{L}\p{M} .\'’-]*$/u'],
        ], ['name.regex' => 'Ingresa un nombre válido, sin números ni caracteres especiales.']);

        // La identidad se obtiene exclusivamente de la sesión de perfil, no del cuerpo.
        $client->update(['name' => $data['name']]);

        return $this->response(['name' => $client->name]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->cookie(self::COOKIE);
        if (is_string($token)) DB::table('client_profile_sessions')->where('token_hash', hash('sha256', $token))->delete();
        $request->session()->forget('profile_pending');
        return $this->response(['ok' => true])->withCookie(cookie()->forget(self::COOKIE, '/api/profile'));
    }
}
