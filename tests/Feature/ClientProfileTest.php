<?php
namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Client;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClientProfileTest extends TestCase
{
    use RefreshDatabase;

    private function client(string $phone = '987654321', bool $history = true): Client
    {
        $client = Client::create(['name' => 'Cliente Prueba', 'phone' => $phone, 'active' => true]);
        if ($history) {
            $barber = Barber::create(['name' => 'Barbero principal']);
            $service = Service::create(['name' => 'Corte clásico', 'duration_minutes' => 30, 'price_cents' => 3000]);
            Appointment::create([
                'idempotency_key' => (string) Str::uuid(), 'request_hash' => hash('sha256', $phone),
                'barber_id' => $barber->id, 'service_id' => $service->id, 'client_id' => $client->id,
                'starts_at' => now()->subDays(2)->setTime(10, 0), 'ends_at' => now()->subDays(2)->setTime(10, 30),
                'status' => 'completed', 'source' => 'web', 'notes' => 'Nota privada',
            ]);
        }
        return $client;
    }

    private function challenge(string $phone = '987654321'): array
    {
        return $this->postJson('/api/profile/challenge', ['phone' => $phone])
            ->assertOk()->assertJsonCount(4, 'challenge.options')
            ->assertJsonMissingPath('challenge.answer')->assertJsonMissingPath('challenge.client_id')
            ->json('challenge');
    }

    private function storedChallenge(string $phone = '987654321'): array
    {
        $key = 'p:'.hash_hmac('sha256', $phone, (string) config('app.key'));
        return json_decode(DB::table('client_profile_verifications')->where('bucket', $key)->value('challenge'), true);
    }

    public function test_profile_is_private_and_session_only_reveals_its_own_appointments(): void
    {
        $client = $this->client();
        $other = $this->client('987654322');
        $client->forceFill(['booking_restricted' => true])->save();
        $this->getJson('/api/profile?client_id='.$other->id)->assertUnauthorized();
        $challenge = $this->challenge();
        $this->getJson('/api/profile/challenge')->assertJsonPath('challenge.id', $challenge['id']);
        $this->assertSame($challenge, $this->challenge());
        $verified = $this->postJson('/api/profile/verify', [
            'challenge_id' => $challenge['id'], 'option_id' => $this->storedChallenge()['answer'],
        ])->assertOk()->assertJsonPath('verified', true);
        $cookie = $verified->getCookie('elegant_lion_profile');
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertDatabaseCount('client_profile_sessions', 1);
        $this->withCookie('elegant_lion_profile', $cookie->getValue())
            ->getJson('/api/profile?client_id='.$other->id.'&phone='.$other->phone)
            ->assertOk()->assertJsonPath('booking_restricted', true)->assertJsonCount(1, 'history')
            ->assertJsonPath('history.0.id', $client->appointments()->first()->id)
            ->assertJsonPath('name', $client->name)->assertJsonMissingPath('phone')->assertJsonMissingPath('history.0.notes');
        $this->postJson('/api/profile/logout')->assertOk();
        $this->assertDatabaseCount('client_profile_sessions', 0);
        $this->getJson('/api/profile')->assertUnauthorized();
    }

    public function test_profile_history_is_paginated_and_preserves_deleted_barber_name(): void
    {
        $client = $this->client();
        $original = $client->appointments()->first();
        $barber = $original->barber;
        for ($i = 1; $i <= 6; $i++) {
            $copy = $original->replicate();
            $copy->idempotency_key = (string) Str::uuid();
            $copy->starts_at = $original->starts_at->copy()->subDays($i);
            $copy->ends_at = $original->ends_at->copy()->subDays($i);
            $copy->save();
        }
        $barber->delete();
        $token = bin2hex(random_bytes(32));
        DB::table('client_profile_sessions')->insert([
            'token_hash' => hash('sha256', $token), 'client_id' => $client->id, 'expires_at' => now()->addHour(),
        ]);
        $this->withCookie('elegant_lion_profile', $token)->getJson('/api/profile?page=1')
            ->assertOk()->assertJsonCount(5, 'history')->assertJsonPath('total', 7)
            ->assertJsonPath('last_page', 2)->assertJsonPath('history.0.barber', $barber->name);
        $this->getJson('/api/profile?page=2')->assertOk()->assertJsonCount(2, 'history')
            ->assertJsonPath('page', 2)->assertJsonPath('from', 6)->assertJsonPath('to', 7);
    }

    public function test_only_authenticated_client_can_change_own_name(): void
    {
        $client = $this->client();
        $other = $this->client('987654322');
        $this->patchJson('/api/profile/name', ['name' => 'Nuevo Nombre'])->assertUnauthorized();
        $token = bin2hex(random_bytes(32));
        DB::table('client_profile_sessions')->insert([
            'token_hash' => hash('sha256', $token), 'client_id' => $client->id, 'expires_at' => now()->addHour(),
        ]);
        $this->withCookie('elegant_lion_profile', $token)
            ->patchJson('/api/profile/name', ['name' => '  María   Pérez  ', 'client_id' => $other->id, 'phone' => $other->phone, 'booking_restricted' => true])
            ->assertOk()->assertJsonPath('name', 'María Pérez');
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'name' => 'María Pérez', 'phone' => $client->phone, 'booking_restricted' => false]);
        $this->assertDatabaseHas('clients', ['id' => $other->id, 'name' => 'Cliente Prueba']);
        $this->getJson('/api/profile')->assertOk()->assertJsonPath('name', 'María Pérez');
        $this->patchJson('/api/profile/name', ['name' => '123'])->assertUnprocessable();
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'name' => 'María Pérez']);
    }

    public function test_challenge_is_single_use_and_limit_survives_new_session(): void
    {
        $this->client();
        $first = $this->challenge();
        $stored = $this->storedChallenge();
        $wrong = collect($first['options'])->first(fn ($o) => $o['id'] !== $stored['answer'])['id'];
        $this->postJson('/api/profile/verify', ['challenge_id' => $first['id'], 'option_id' => $wrong])->assertForbidden();
        $this->postJson('/api/profile/verify', ['challenge_id' => $first['id'], 'option_id' => $stored['answer']])->assertForbidden();
        $second = $this->challenge();
        $this->assertNotSame($first['id'], $second['id']);
        $this->withSession(['profile_browser' => 'different-browser'])->postJson('/api/profile/challenge', ['phone' => '987654321'])->assertTooManyRequests();
        $this->travel(6)->minutes();
        $this->postJson('/api/profile/challenge', ['phone' => '987654321'])->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->postJson('/api/profile/challenge', ['phone' => '987654321'])->assertTooManyRequests();
        $this->assertDatabaseCount('client_profile_sessions', 0);
    }

    public function test_registered_client_without_appointments_can_access_profile(): void
    {
        $client = $this->client('987654321', false);
        $challenge = $this->challenge();
        $this->assertSame('¿Con qué nombre te registraste?', $challenge['question']);
        $stored = $this->storedChallenge();
        $this->assertSame($client->name, collect($challenge['options'])->firstWhere('id', $stored['answer'])['label']);
        $this->postJson('/api/profile/verify', [
            'challenge_id' => $challenge['id'], 'option_id' => $stored['answer'],
        ])->assertOk()->assertJsonPath('verified', true);
        $this->assertDatabaseCount('client_profile_sessions', 1);
    }

    public function test_single_word_names_and_non_attended_reservations_can_generate_questions(): void
    {
        $client = $this->client('987654321', false);
        $client->update(['name' => 'Luis']);
        $generator = app(\App\Services\ClientProfileQuestions::class);
        $question = $generator->generate($client);
        $this->assertCount(4, $question['options']);
        $this->assertSame('Luis', collect($question['options'])->firstWhere('id', $question['answer'])['label']);

        $other = $this->client('987654322');
        foreach (['confirmed', 'cancelled', 'no_show'] as $status) {
            $other->appointments()->update(['status' => $status]);
            $this->assertCount(4, $generator->generate($other)['options']);
        }
    }

    public function test_shared_ip_does_not_block_second_client_after_two_attempts(): void
    {
        $this->client('987654321', false);
        $this->client('987654322', false);
        $first = $this->challenge();
        $stored = $this->storedChallenge();
        $wrong = collect($first['options'])->first(fn ($o) => $o['id'] !== $stored['answer'])['id'];
        $this->postJson('/api/profile/verify', ['challenge_id' => $first['id'], 'option_id' => $wrong])->assertForbidden();
        $this->challenge();
        $this->challenge('987654322');
    }

    public function test_ip_daily_limit_and_unknown_number(): void
    {
        $this->client('987654321', false);
        $this->postJson('/api/profile/challenge', ['phone' => '987654322'])->assertForbidden();
        $key = 'i:'.hash_hmac('sha256', '127.0.0.1', (string) config('app.key'));
        DB::table('client_profile_verifications')->where('bucket', $key)->update(['attempts' => 20]);
        $this->postJson('/api/profile/challenge', ['phone' => '987654321'])->assertTooManyRequests();
    }

    public function test_expired_question_and_expired_profile_token_are_rejected(): void
    {
        $client = $this->client();
        $challenge = $this->challenge();
        $answer = $this->storedChallenge()['answer'];
        $this->travel(6)->minutes();
        $this->postJson('/api/profile/verify', ['challenge_id' => $challenge['id'], 'option_id' => $answer])->assertForbidden();
        $token = str_repeat('a', 64);
        DB::table('client_profile_sessions')->insert([
            'token_hash' => hash('sha256', $token), 'client_id' => $client->id, 'expires_at' => now()->subSecond(),
        ]);
        $this->withCookie('elegant_lion_profile', $token)->getJson('/api/profile')->assertUnauthorized();
    }
}
