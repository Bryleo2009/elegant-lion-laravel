<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Client;
use App\Models\Service;
use App\Models\User;
use App\Services\BookingConflict;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class TimeOffConflictTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_conflict_autoloads_without_loading_booking_service(): void
    {
        $this->assertFalse(class_exists(BookingService::class, false));
        $this->assertTrue(class_exists(BookingConflict::class));
        $this->assertFalse(class_exists(BookingService::class, false));
        $this->assertInstanceOf(\RuntimeException::class, new BookingConflict('Conflicto'));
    }

    private function confirmedAppointment(): Appointment
    {
        $barber = Barber::create(['name' => 'Luis', 'active' => true]);
        $client = Client::create(['name' => 'Cliente Prueba', 'phone' => '987654321', 'active' => true]);
        $service = Service::create(['name' => 'Corte', 'duration_minutes' => 30, 'price_cents' => 3000, 'active' => true]);

        // Insert directly: do not instantiate BookingService or call the booking API.
        return Appointment::create([
            'barber_id' => $barber->id, 'client_id' => $client->id, 'service_id' => $service->id,
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'time-off-conflict'),
            'starts_at' => now()->addDays(2)->setTime(10, 0),
            'ends_at' => now()->addDays(2)->setTime(10, 30),
            'status' => 'confirmed', 'source' => 'web',
        ]);
    }

    public function test_admin_cannot_block_range_containing_confirmed_appointment(): void
    {
        $appointment = $this->confirmedAppointment();
        $admin = User::create(['name' => 'Owner', 'email' => 'admin-conflict@example.test',
            'password' => 'admin-password-123', 'is_admin' => true]);

        $this->assertFalse(class_exists(BookingService::class, false));
        $this->actingAs($admin, 'web')->postJson('/api/admin/time-offs', [
            'barber_id' => $appointment->barber_id,
            'day' => $appointment->starts_at->copy()->subDay()->toDateString(),
            'ends_on' => $appointment->starts_at->copy()->addDay()->toDateString(),
        ])->assertStatus(409)->assertJsonPath('message',
            'Hay citas confirmadas dentro del rango. Coordina esas citas antes de bloquearlo.');

        $this->assertDatabaseCount('time_offs', 0);
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => 'confirmed']);
    }

    public function test_barber_cannot_block_day_containing_confirmed_appointment(): void
    {
        $appointment = $this->confirmedAppointment();
        $account = User::create(['name' => 'Luis', 'email' => 'barber-conflict@example.test',
            'password' => 'barber-password-123', 'is_admin' => false,
            'barber_id' => $appointment->barber_id, 'barber_access_enabled' => true,
            'barber_access_version' => 1]);
        $day = $appointment->starts_at->toDateString();

        $this->assertFalse(class_exists(BookingService::class, false));
        $this->actingAs($account, 'barber')->withSession(['barber_access_version' => 1])
            ->postJson('/api/barber/time-offs', ['day' => $day, 'ends_on' => $day])
            ->assertStatus(409)->assertJsonPath('message',
                'Hay citas confirmadas dentro del rango. Coordina esas citas antes de bloquearlo.');

        $this->assertDatabaseCount('time_offs', 0);
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => 'confirmed']);
    }
}
