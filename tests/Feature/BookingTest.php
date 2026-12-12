<?php
namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Barber;
use App\Models\Client;
use App\Models\Service;
use App\Models\User;
use App\Models\TimeOff;
use App\Models\WorkSchedule;
use App\Services\BookingConflict;
use App\Services\BookingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use RefreshDatabase;

    private function setupCatalog(): array
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $barber = Barber::firstOrFail();
        $barber->update(['booking_days_ahead' => 14]);
        return [$barber, Service::where('duration_minutes', 30)->firstOrFail()];
    }

    private function findAvailable(Barber $barber, Service $service): array
    {
        $engine = app(BookingService::class);
        for ($day = 2; $day <= 10; $day++) {
            $date = CarbonImmutable::now(config('app.timezone'))->addDays($day)->toDateString();
            $slots = $engine->availability($barber->id, $service->id, $date);
            if (count($slots) >= 2) return [$date, $slots[0], $slots[1]];
        }
        $this->fail('No hay horarios de prueba');
    }

    private function bookingData(Barber $barber, Service $service): array
    {
        [$date, $time] = $this->findAvailable($barber, $service);
        return [
            'barber_id' => $barber->id, 'service_id' => $service->id,
            'date' => $date, 'time' => $time, 'client_name' => 'Cliente Prueba',
            'phone' => '987654321', 'idempotency_key' => (string) Str::uuid(),
        ];
    }

    public function test_scheduled_announcements_are_visible_only_during_enabled_dates(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-24 10:00:00', config('app.timezone')));
        $admin = User::create(['name'=>'Owner','email'=>'settings@example.test','password'=>bcrypt('long-password'),'is_admin'=>true]);
        $data = ['title'=>'Festividades','message'=>'Horario especial','type'=>'warning','starts_on'=>'2026-12-24','ends_on'=>'2026-12-25','active'=>true];
        $this->postJson('/api/admin/announcements',$data)->assertUnauthorized();
        $id = $this->actingAs($admin)->postJson('/api/admin/announcements',$data)->assertOk()->json('item.id');
        $this->getJson('/api/public/announcements')->assertJsonCount(1,'announcements')->assertJsonPath('announcements.0.id',$id);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-25 23:59:00',config('app.timezone')));
        $this->getJson('/api/public/announcements')->assertJsonCount(1,'announcements');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-26 00:00:00',config('app.timezone')));
        $this->getJson('/api/public/announcements')->assertJsonCount(0,'announcements');
        $this->travelBack();
    }

    public function test_temporary_prices_follow_appointment_date_and_are_preserved(): void
    {
        [$barber,$service] = $this->setupCatalog();
        $booking = $this->bookingData($barber,$service);
        $admin = User::create(['name'=>'Owner','email'=>'prices@example.test','password'=>bcrypt('long-password'),'is_admin'=>true]);
        $rule = ['service_id'=>$service->id,'price_cents'=>5500,'starts_on'=>$booking['date'],'ends_on'=>$booking['date'],'active'=>true];
        $this->postJson('/api/admin/temporary-prices',$rule)->assertUnauthorized();
        $id = $this->actingAs($admin)->postJson('/api/admin/temporary-prices',$rule)->assertOk()->json('item.id');
        $this->postJson('/api/admin/temporary-prices',$rule)->assertUnprocessable();
        $this->getJson('/api/public/availability?'.http_build_query(['barber_id'=>$barber->id,'service_id'=>$service->id,'date'=>$booking['date']]))
            ->assertOk()->assertJsonPath('quote.price_cents',5500);
        $this->postJson('/api/bookings',$booking+['expected_price_cents'=>1])->assertStatus(409)->assertJsonPath('code','BOOKING_PRICE_CHANGED');
        $appointment = $this->postJson('/api/bookings',$booking+['expected_price_cents'=>5500])->assertCreated()->assertJsonPath('appointment.price_cents',5500)->json('appointment.id');
        $this->deleteJson('/api/admin/temporary-prices/'.$id)->assertOk();
        $this->assertDatabaseHas('appointments',['id'=>$appointment,'price_cents'=>5500]);
        $this->getJson('/api/public/availability?'.http_build_query(['barber_id'=>$barber->id,'service_id'=>$service->id,'date'=>$booking['date']]))
            ->assertJsonPath('quote.price_cents',$service->price_cents);
    }

    public function test_cancelled_appointment_allows_optional_booking_restriction(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $data = $this->bookingData($barber, $service);
        $appointmentId = $this->postJson('/api/bookings', $data)->assertCreated()->json('appointment.id');
        $client = Appointment::findOrFail($appointmentId)->client;
        $admin = User::create(['name' => 'Admin', 'email' => 'cancellation-restriction@example.test', 'password' => bcrypt('test-password'), 'is_admin' => true]);
        $endpoint = "/api/admin/clients/{$client->id}/booking-restriction";

        $this->actingAs($admin)->patchJson("/api/admin/appointments/{$appointmentId}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'booking_restricted' => false]);
        $this->assertDatabaseCount('client_booking_restrictions', 0);
        $this->getJson('/api/admin/clients?search='.$client->phone)->assertOk()
            ->assertJsonPath('clients.0.last_restrictable_appointment_id', $appointmentId)
            ->assertJsonPath('clients.0.cancellations', 1)
            ->assertJsonPath('clients.0.no_shows', 0);

        $this->postJson($endpoint, ['appointment_id' => $appointmentId])->assertOk();
        $this->assertDatabaseHas('client_booking_restrictions', [
            'client_id' => $client->id, 'appointment_id' => $appointmentId, 'reason' => 'Cancelación de una reserva.',
        ]);
        $next = $this->bookingData($barber, $service);
        $this->postJson('/api/bookings', $next)->assertForbidden()->assertJsonPath('code', 'BOOKING_RESTRICTED');
        $this->postJson('/api/admin/appointments', $next)->assertCreated();
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'booking_restricted' => true]);
        $this->deleteJson($endpoint)->assertOk();
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'booking_restricted' => false]);
    }

    public function test_no_show_restriction_blocks_web_but_allows_manual_until_released(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $data = $this->bookingData($barber, $service);
        $appointmentId = $this->postJson('/api/bookings', $data)->assertCreated()->json('appointment.id');
        $appointment = Appointment::findOrFail($appointmentId);
        $client = $appointment->client;
        $admin = User::create(['name' => 'Admin', 'email' => 'restriction@example.test', 'password' => bcrypt('test-password'), 'is_admin' => true]);
        $endpoint = "/api/admin/clients/{$client->id}/booking-restriction";
        $this->postJson($endpoint, ['appointment_id' => $appointmentId])->assertUnauthorized();
        $this->actingAs($admin)->postJson($endpoint, ['appointment_id' => $appointmentId])->assertStatus(409);
        $this->travelTo($appointment->starts_at->copy()->addMinutes(1));
        $this->patchJson("/api/admin/appointments/{$appointmentId}/status", ['status' => 'no_show'])->assertOk();
        $this->postJson($endpoint, ['appointment_id' => $appointmentId])->assertOk();
        $this->postJson($endpoint, ['appointment_id' => $appointmentId])->assertOk();
        $this->assertDatabaseCount('client_booking_restrictions', 1);
        $this->getJson($endpoint)->assertOk()->assertJsonCount(1, 'restrictions')->assertJsonPath('restrictions.0.appointment_id', $appointmentId);
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'booking_restricted' => true]);
        $this->getJson('/api/public/client-lookup?phone='.$data['phone'])
            ->assertExactJson(['exists' => true, 'restricted' => true]);
        $next = $this->bookingData($barber, $service);
        $this->postJson('/api/bookings', $next)->assertForbidden()->assertJsonPath('code', 'BOOKING_RESTRICTED');
        $this->assertDatabaseCount('appointments', 1);
        $this->postJson('/api/admin/appointments', $next)->assertCreated();
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'booking_restricted' => true]);
        $this->deleteJson($endpoint)->assertOk();
        $this->assertDatabaseHas('client_booking_restrictions', ['client_id' => $client->id, 'released_by' => $admin->id]);
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'booking_restricted' => false]);
        [$date, $first, $second] = $this->findAvailable($barber, $service);
        $next['date'] = $date;
        $next['time'] = $second;
        $next['idempotency_key'] = (string) Str::uuid();
        $this->postJson('/api/bookings', $next)->assertCreated();
        $this->travelBack();
    }

    public function test_lookup_detects_existing_client_without_exposing_personal_data(): void
    {
        Client::create(['name' => 'María Rodríguez', 'phone' => '987654321', 'active' => true]);

        $this->getJson('/api/public/client-lookup?phone=987%20654%20321')
            ->assertOk()
            ->assertExactJson(['exists' => true])
            ->assertHeader('Cache-Control', 'private, no-store');

        $this->assertDatabaseCount('clients', 1);
    }

    public function test_lookup_of_new_client_does_not_register_until_booking(): void
    {
        $this->getJson('/api/public/client-lookup?phone=987654321')
            ->assertOk()
            ->assertExactJson(['exists' => false]);

        $this->assertDatabaseCount('clients', 0);
    }

    public function test_lookup_rejects_invalid_phone(): void
    {
        $this->getJson('/api/public/client-lookup?phone=12345678')->assertUnprocessable();
    }

    public function test_booking_uses_registered_name_and_prevents_duplicate_client(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $client = Client::create(['name' => 'Cliente Original', 'phone' => '987654321', 'active' => true]);
        $data = $this->bookingData($barber, $service);
        unset($data['client_name']);

        $this->postJson('/api/bookings', $data)
            ->assertCreated()
            ->assertJsonPath('appointment.name', 'Cliente Original');

        $this->assertDatabaseCount('clients', 1);
        $this->assertDatabaseHas('appointments', ['client_id' => $client->id]);
    }

    public function test_new_client_must_provide_name_at_booking(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $data = $this->bookingData($barber, $service);
        unset($data['client_name']);

        $this->postJson('/api/bookings', $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('client_name');
        $this->assertDatabaseCount('clients', 0);
    }

    public function test_repeating_identical_request_does_not_create_duplicate(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $data = $this->bookingData($barber, $service);
        $this->postJson('/api/bookings', $data)->assertCreated();
        $this->postJson('/api/bookings', $data)->assertCreated();
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('appointment_slots', 2);
    }

    public function test_different_keys_cannot_book_same_time(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $data = $this->bookingData($barber, $service);
        $this->postJson('/api/bookings', $data)->assertCreated();
        $data['idempotency_key'] = (string) Str::uuid();
        $data['phone'] = '987654322';
        $this->postJson('/api/bookings', $data)->assertStatus(409);
        $this->assertDatabaseCount('appointments', 1);
    }

    public function test_same_key_cannot_be_reused_with_different_details(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $data = $this->bookingData($barber, $service);
        $this->postJson('/api/bookings', $data)->assertCreated();
        $data['phone'] = '987654322';
        $this->postJson('/api/bookings', $data)->assertStatus(409);
    }

    public function test_overlapping_long_service_blocks_short_service(): void
    {
        [$barber, $short] = $this->setupCatalog();
        $long = Service::where('duration_minutes', 60)->firstOrFail();
        $long->update(['duration_minutes' => 90]);
        [$date, $time, $next] = $this->findAvailable($barber, $long);
        $data = [
            'barber_id'=>$barber->id,'service_id'=>$long->id,'date'=>$date,'time'=>$time,
            'client_name'=>'Cliente Uno','phone'=>'987654321','idempotency_key'=>(string) Str::uuid(),
        ];
        $this->postJson('/api/bookings',$data)->assertCreated();
        $data['service_id'] = $short->id;
        $data['time'] = $next;
        $data['phone'] = '987654322';
        $data['idempotency_key'] = (string) Str::uuid();
        $this->postJson('/api/bookings',$data)->assertStatus(409);
    }

    public function test_cancel_releases_slot_and_audits_status(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $data = $this->bookingData($barber, $service);
        $res = $this->postJson('/api/bookings', $data)->assertCreated();
        $admin = User::create(['name'=>'Owner','email'=>'owner@example.test','password'=>'a-long-password-for-tests','is_admin'=>true]);
        $id = $res->json('appointment.id');
        $this->actingAs($admin)->patchJson("/api/admin/appointments/$id/status", ['status'=>'cancelled'])->assertOk();
        $this->assertDatabaseCount('appointment_slots', 0);
        $this->assertDatabaseHas('appointment_events', ['appointment_id'=>$id,'to_status'=>'cancelled']);
        $data['phone'] = '987654322';
        $data['idempotency_key'] = (string) Str::uuid();
        $this->postJson('/api/bookings', $data)->assertCreated();
        $this->assertDatabaseCount('appointments', 2);
    }


    public function test_no_show_releases_slots_without_erasing_client_history(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $data = $this->bookingData($barber, $service);
        $response = $this->postJson('/api/bookings', $data)->assertCreated();
        $id = $response->json('appointment.id');
        $appointment = Appointment::findOrFail($id);
        // La cita ya pasó: el administrador marca inasistencia. Se conserva el historial.
        $appointment->update(['starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addMinutes(30)]);
        $admin = User::create(['name'=>'Owner','email'=>'owner2@example.test','password'=>'a-long-password-for-tests','is_admin'=>true]);
        $this->actingAs($admin)->patchJson("/api/admin/appointments/$id/status", ['status'=>'no_show'])->assertOk();
        $this->assertDatabaseHas('appointments', ['id'=>$id,'status'=>'no_show']);
        $this->assertDatabaseHas('appointment_events', ['appointment_id'=>$id,'to_status'=>'no_show']);
        $this->assertDatabaseCount('appointment_slots', 0);
        $this->assertDatabaseHas('clients', ['phone' => '987654321']);
    }

    public function test_time_off_prevents_booking(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $data = $this->bookingData($barber, $service);
        TimeOff::create(['barber_id'=>$barber->id,'day'=>$data['date'],'reason'=>'Descanso']);
        $this->postJson('/api/bookings', $data)->assertStatus(409);
    }

    public function test_public_cannot_manage_appointments(): void
    {
        $this->getJson('/api/admin/appointments')->assertUnauthorized();
    }

    public function test_slot_unique_constraint_guards_against_double_booking(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $data = $this->bookingData($barber, $service);
        $a = app(BookingService::class)->book($data);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        AppointmentSlot::create([
            'appointment_id'=>$a->id, 'barber_id'=>$barber->id,
            'day'=>$data['date'], 'slot_time'=>$data['time'].':00',
        ]);
    }

    public function test_barber_booking_horizon_is_enforced_by_server(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $barber->update(['booking_days_ahead' => 3]);
        $date = CarbonImmutable::now(config('app.timezone'))->addDays(4)->toDateString();

        $response = $this->postJson('/api/bookings', [
            'barber_id' => $barber->id, 'service_id' => $service->id,
            'date' => $date, 'time' => '10:00', 'client_name' => 'Cliente Horizonte',
            'phone' => '987654329', 'idempotency_key' => (string) Str::uuid(),
        ]);

        $response->assertStatus(409);
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_availability_combines_multiple_non_overlapping_blocks(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $barber->update(['booking_days_ahead' => 14]);
        $date = CarbonImmutable::now(config('app.timezone'))->addDays(2);
        WorkSchedule::where('barber_id', $barber->id)->where('weekday', $date->dayOfWeek)->delete();
        WorkSchedule::create(['barber_id'=>$barber->id,'weekday'=>$date->dayOfWeek,'opens_at'=>'09:00','closes_at'=>'12:00','sort_order'=>0]);
        WorkSchedule::create(['barber_id'=>$barber->id,'weekday'=>$date->dayOfWeek,'opens_at'=>'15:00','closes_at'=>'18:00','sort_order'=>1]);

        $slots = app(BookingService::class)->availability($barber->id, $service->id, $date->toDateString());

        $this->assertContains('09:00', $slots);
        $this->assertContains('15:00', $slots);
        $this->assertNotContains('12:30', $slots);
    }

    public function test_overview_offers_another_barber_when_first_has_no_schedule(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $other = Barber::whereKeyNot($barber->id)->firstOrFail();
        $date = CarbonImmutable::now(config('app.timezone'))->addDay();
        $day = $date->toDateString();

        WorkSchedule::where('barber_id', $barber->id)->where('weekday', $date->dayOfWeek)->delete();
        WorkSchedule::where('barber_id', $other->id)->where('weekday', $date->dayOfWeek)->delete();
        WorkSchedule::create([
            'barber_id' => $other->id, 'weekday' => $date->dayOfWeek,
            'opens_at' => '10:00', 'closes_at' => '18:00',
        ]);

        $response = $this->getJson("/api/public/availability-overview?service_id={$service->id}&date={$day}&days=1")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store');

        $this->assertSame([], $response->json("dates.{$day}.{$barber->id}"));
        $this->assertContains('10:00', $response->json("dates.{$day}.{$other->id}"));

        TimeOff::create(['barber_id' => $other->id, 'day' => $day, 'reason' => 'Ausencia']);
        $blocked = $this->getJson("/api/public/availability-overview?service_id={$service->id}&date={$day}")
            ->assertOk();
        $this->assertSame([], $blocked->json("dates.{$day}.{$other->id}"));
    }

    public function test_overview_rejects_excessive_date_ranges(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $day = CarbonImmutable::now(config('app.timezone'))->toDateString();

        $this->getJson("/api/public/availability-overview?service_id={$service->id}&date={$day}&days=90")
            ->assertUnprocessable();
        $this->getJson("/api/public/availability-overview?service_id={$service->id}&date=2020-01-01")
            ->assertUnprocessable();
    }

    public function test_public_availability_starts_every_hour_even_when_schedule_opens_at_half_hour(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $date = CarbonImmutable::now(config('app.timezone'))->addDays(2);
        WorkSchedule::where('barber_id', $barber->id)->where('weekday', $date->dayOfWeek)->delete();
        WorkSchedule::create(['barber_id'=>$barber->id,'weekday'=>$date->dayOfWeek,'opens_at'=>'09:30','closes_at'=>'12:30','sort_order'=>0]);

        $slots = app(BookingService::class)->availability($barber->id, $service->id, $date->toDateString());

        $this->assertSame(['10:00', '11:00', '12:00'], $slots);
    }

    public function test_public_booking_rejects_half_hour_start_time(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $data = $this->bookingData($barber, $service);
        $data['time'] = substr($data['time'], 0, 2).':30';

        $this->postJson('/api/bookings', $data)->assertStatus(409);
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_time_off_range_blocks_every_included_day(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $barber->update(['booking_days_ahead' => 14]);
        $start = CarbonImmutable::now(config('app.timezone'))->addDays(2);
        TimeOff::create(['barber_id'=>$barber->id,'day'=>$start->toDateString(),'ends_on'=>$start->addDays(2)->toDateString(),'reason'=>'Vacaciones']);

        foreach (range(0, 2) as $offset) {
            $this->assertSame([], app(BookingService::class)->availability($barber->id, $service->id, $start->addDays($offset)->toDateString()));
        }
    }

    public function test_unused_service_can_be_deleted_but_historical_service_is_preserved(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $admin = User::create(['name'=>'Owner','email'=>'services@example.test','password'=>'a-long-password-for-tests','is_admin'=>true]);
        $unused = Service::create(['name'=>'Servicio temporal','duration_minutes'=>30,'price_cents'=>1000,'active'=>true]);

        $this->actingAs($admin)->deleteJson("/api/admin/services/{$unused->id}")->assertOk();
        $this->assertDatabaseMissing('services', ['id'=>$unused->id]);

        app(BookingService::class)->book($this->bookingData($barber, $service));
        $this->actingAs($admin)->deleteJson("/api/admin/services/{$service->id}")->assertStatus(409);
        $this->assertDatabaseHas('services', ['id'=>$service->id]);
    }

    public function test_admin_can_save_multiple_blocks_and_booking_window(): void
    {
        [$barber] = $this->setupCatalog();
        $admin = User::create(['name'=>'Owner','email'=>'schedule@example.test','password'=>'a-long-password-for-tests','is_admin'=>true]);
        $rules = collect(range(0, 6))->map(fn ($weekday) => [
            'weekday' => $weekday,
            'blocks' => $weekday === 1 ? [
                ['opens_at'=>'09:00','closes_at'=>'13:00'],
                ['opens_at'=>'15:00','closes_at'=>'19:00'],
            ] : [],
        ])->all();

        $this->actingAs($admin)->putJson('/api/admin/schedules', [
            'barber_id'=>$barber->id,
            'booking_days_ahead'=>5,
            'rules'=>$rules,
        ])->assertOk();

        $this->assertDatabaseHas('barbers', ['id'=>$barber->id,'booking_days_ahead'=>5]);
        $this->assertSame(2, WorkSchedule::where('barber_id', $barber->id)->count());
    }

    public function test_admin_can_create_a_time_off_range(): void
    {
        [$barber] = $this->setupCatalog();
        $admin = User::create(['name'=>'Owner','email'=>'range@example.test','password'=>'a-long-password-for-tests','is_admin'=>true]);
        $start = CarbonImmutable::now(config('app.timezone'))->addDays(4)->toDateString();
        $end = CarbonImmutable::now(config('app.timezone'))->addDays(6)->toDateString();

        $this->actingAs($admin)->postJson('/api/admin/time-offs', [
            'barber_id'=>$barber->id,'day'=>$start,'ends_on'=>$end,'reason'=>'Vacaciones',
        ])->assertCreated();

        $this->assertDatabaseHas('time_offs', ['barber_id'=>$barber->id,'day'=>$start,'ends_on'=>$end]);
    }

    public function test_admin_can_delete_unused_barber_and_its_schedule_and_days_off(): void
    {
        $barber = Barber::create(['name' => 'Barbero duplicado', 'active' => false]);
        WorkSchedule::create([
            'barber_id' => $barber->id, 'weekday' => 1,
            'opens_at' => '10:00', 'closes_at' => '18:00',
        ]);
        TimeOff::create([
            'barber_id' => $barber->id,
            'day' => CarbonImmutable::now(config('app.timezone'))->addDay()->toDateString(),
            'reason' => 'Día libre',
        ]);
        $admin = User::create([
            'name' => 'Owner', 'email' => 'delete-barber@example.test',
            'password' => 'a-long-password-for-tests', 'is_admin' => true,
        ]);

        $this->actingAs($admin)->deleteJson("/api/admin/barbers/{$barber->id}")
            ->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseMissing('barbers', ['id' => $barber->id]);
        $this->assertDatabaseCount('work_schedules', 0);
        $this->assertDatabaseCount('time_offs', 0);
    }

    public function test_barber_deletion_preserves_appointment_history_and_requires_pending_confirmation(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $originalName = $barber->name;
        $appointment = app(BookingService::class)->book($this->bookingData($barber, $service));
        $admin = User::create([
            'name' => 'Owner', 'email' => 'keep-history@example.test',
            'password' => 'a-long-password-for-tests', 'is_admin' => true,
        ]);
        $barber->update(['name' => 'Nombre cambiado', 'active' => false]);
        $this->actingAs($admin)->deleteJson("/api/admin/barbers/{$barber->id}")
            ->assertStatus(409)->assertJsonPath('code', 'BARBER_PENDING_APPOINTMENTS');
        $this->assertDatabaseHas('barbers', ['id' => $barber->id]);
        $this->deleteJson("/api/admin/barbers/{$barber->id}", ['cancel_pending' => true])
            ->assertOk()->assertJsonPath('cancelled', 1);
        $this->assertDatabaseMissing('barbers', ['id' => $barber->id]);
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'barber_id' => null,
            'barber_original_id' => $barber->id, 'barber_name' => $originalName, 'status' => 'cancelled']);
        $this->assertDatabaseHas('appointment_events', ['appointment_id' => $appointment->id, 'to_status' => 'cancelled']);
        $this->assertDatabaseMissing('appointment_slots', ['appointment_id' => $appointment->id]);
        $this->getJson('/api/admin/appointments?date='.$appointment->starts_at->format('Y-m-d'))
            ->assertOk()->assertJsonPath('appointments.0.barber_name', $originalName);
    }

    public function test_admin_can_delete_barber_with_completed_history(): void
    {
        [$barber, $service] = $this->setupCatalog();
        $appointment = app(BookingService::class)->book($this->bookingData($barber, $service));
        $admin = User::create(['name' => 'Owner', 'email' => 'history-delete@example.test',
            'password' => 'a-long-password-for-tests', 'is_admin' => true]);
        $this->travelTo($appointment->ends_at->copy()->addMinute());
        $this->actingAs($admin)->deleteJson("/api/admin/barbers/{$barber->id}")->assertOk();
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => 'completed',
            'barber_id' => null, 'barber_original_id' => $barber->id, 'barber_name' => $barber->name]);
        $this->travelBack();
    }

    public function test_barber_photo_limits_respect_php_and_multipart_overhead(): void
    {
        $class = \App\Services\BarberPhotoLimits::class;
        $this->assertSame(2 * 1024 * 1024, $class::effectiveMaxBytes(2 * 1024 * 1024, 8 * 1024 * 1024));
        $this->assertSame(3 * 1024 * 1024, $class::effectiveMaxBytes(5 * 1024 * 1024, 0));
        $this->assertSame(1024 * 1024 - 65536, $class::effectiveMaxBytes(5 * 1024 * 1024, 1024 * 1024));
        $this->assertSame(0, $class::effectiveMaxBytes(0, 0));
        $admin = User::create(['name'=>'Owner','email'=>'limits@example.test','password'=>'long-password-123','is_admin'=>true]);
        $this->actingAs($admin)->getJson('/api/admin/barbers')->assertOk()
            ->assertJsonStructure(['photo_limits'=>['enabled','max_bytes','max_dimension','mime_types']]);
    }

    public function test_failed_barber_photo_upload_returns_friendly_validation_error(): void
    {
        $admin = User::create(['name' => 'Owner', 'email' => 'upload-error@example.test',
            'password' => 'a-long-password-for-tests', 'is_admin' => true]);
        $file = new \Illuminate\Http\UploadedFile('', 'barber.png', 'image/png', UPLOAD_ERR_INI_SIZE, true);
        $this->actingAs($admin)->post('/api/admin/barbers', [
            'name' => 'Barbero no guardado', 'photo' => $file,
        ], ['Accept' => 'application/json'])->assertUnprocessable()
            ->assertJsonPath('errors.photo.0', 'La fotografía supera el límite de carga del servidor. Intenta con una imagen más pequeña o contacta con soporte.');
        $this->assertDatabaseMissing('barbers', ['name' => 'Barbero no guardado']);
    }

    public function test_admin_can_upload_update_and_remove_barber_photo(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $admin = User::create(['name' => 'Owner', 'email' => 'photo-admin@example.test',
            'password' => 'a-long-password-for-tests', 'is_admin' => true]);
        $file = \Illuminate\Http\UploadedFile::fake()->image('barber.jpg', 100, 100);
        $result = $this->actingAs($admin)->post('/api/admin/barbers', [
            'name' => 'Luis Pérez', 'subtitle' => 'Cortes clásicos', 'photo' => $file,
        ], ['Accept' => 'application/json'])->assertCreated();
        $barber = Barber::findOrFail($result->json('barber.id'));
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($barber->photo_path);
        $url = $result->json('barber.photo_url');
        $this->assertStringNotContainsString('.', basename($url));
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $oldPath = $barber->photo_path;

        // The browser uses multipart POST with PATCH method spoofing when editing.
        $this->post("/api/admin/barbers/{$barber->id}", [
            '_method' => 'PATCH', 'photo_upload' => '1', 'name' => 'Luis Pérez',
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->assertSame($oldPath, $barber->fresh()->photo_path);

        $updated = $this->post("/api/admin/barbers/{$barber->id}", [
            '_method' => 'PATCH', 'photo_upload' => '1', 'name' => 'Luis Pérez',
            'photo' => \Illuminate\Http\UploadedFile::fake()->image('replacement.png', 80, 80),
        ], ['Accept' => 'application/json'])->assertOk();
        $barber->refresh();
        $newUrl = $updated->json('barber.photo_url');
        $this->assertNotSame($url, $newUrl);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($barber->photo_path);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($oldPath);
        $this->get($newUrl)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get($url)->assertNotFound();
        $this->getJson('/api/admin/barbers')->assertJsonFragment(['id' => $barber->id, 'photo_url' => $newUrl]);
        $this->getJson('/api/public/setup')->assertJsonFragment(['id' => $barber->id, 'photo_url' => $newUrl]);
        $this->patchJson("/api/admin/barbers/{$barber->id}", ['subtitle' => 'Especialista', 'remove_photo' => true])
            ->assertOk()->assertJsonPath('barber.subtitle', 'Especialista')->assertJsonPath('barber.photo_url', null);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($barber->photo_path);
    }

    public function test_non_admin_cannot_delete_barber(): void
    {
        $barber = Barber::create(['name' => 'Protegido']);
        $this->deleteJson("/api/admin/barbers/{$barber->id}")->assertUnauthorized();
        $this->assertDatabaseHas('barbers', ['id' => $barber->id]);
    }
}
