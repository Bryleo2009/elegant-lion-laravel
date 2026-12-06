<?php
namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Client;
use App\Models\Service;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BarberPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_barber_portal_scopes_data_and_admin_can_revoke_access(): void
    {
        $barber=Barber::create(['name'=>'Luis Pérez','active'=>true]);
        $other=Barber::create(['name'=>'Otro barbero','active'=>true]);
        $admin=User::create(['name'=>'Owner','email'=>'owner@example.test','password'=>'admin-password-123','is_admin'=>true]);
        $data=['email'=>'barber@example.test','password'=>'barber-password-123','enabled'=>true];
        $this->putJson("/api/admin/barbers/{$barber->id}/account",$data)->assertUnauthorized();
        $this->actingAs($admin)->putJson("/api/admin/barbers/{$barber->id}/account",$data)->assertOk();
        $account=$barber->account()->firstOrFail();
        $this->assertFalse($account->is_admin);
        $this->assertNotSame($data['password'],$account->password);
        $client=Client::create(['name'=>'Cliente','phone'=>'987654321','active'=>true]);
        $service=Service::create(['name'=>'Corte','duration_minutes'=>30,'price_cents'=>3000]);
        foreach([$barber,$other] as $b) {
            WorkSchedule::create(['barber_id'=>$b->id,'weekday'=>1,'opens_at'=>'09:00','closes_at'=>'18:00','enabled'=>true]);
            Appointment::create(['barber_id'=>$b->id,'client_id'=>$client->id,'service_id'=>$service->id,
                'idempotency_key'=>(string)Str::uuid(),'request_hash'=>hash('sha256',(string)$b->id),
                'starts_at'=>now()->addDay()->setTime(10,0),'ends_at'=>now()->addDay()->setTime(10,30),'status'=>'confirmed','source'=>'web']);
        }
        $this->getJson('/api/barber/agenda')->assertUnauthorized();
        $this->actingAs($account,'barber')->withSession(['barber_access_version'=>$account->barber_access_version]);
        $this->getJson('/api/barber/agenda?date='.now()->addDay()->toDateString().'&barber_id='.$other->id)
            ->assertOk()->assertJsonCount(1,'appointments')->assertJsonPath('appointments.0.id',$barber->appointments()->first()->id);
        $this->getJson('/api/barber/schedules?barber_id='.$other->id)->assertOk()->assertJsonPath('rules.1.blocks.0.opens_at','09:00');
        $this->actingAs($account,'web')->getJson('/api/admin/barbers')->assertForbidden();
        $this->actingAs($admin,'web')->putJson("/api/admin/barbers/{$barber->id}/account",['email'=>$data['email'],'enabled'=>false])->assertOk();
        $this->actingAs($account->fresh(),'barber')->getJson('/api/barber/agenda')->assertUnauthorized();
    }

    public function test_barber_can_edit_only_own_weekly_schedule_and_existing_bookings_remain(): void
    {
        $barber=Barber::create(['name'=>'Luis','active'=>true,'booking_days_ahead'=>7]);
        $other=Barber::create(['name'=>'Otro','active'=>true]);
        $account=User::create(['name'=>'Luis','email'=>'schedule@example.test','password'=>'barber-password-123',
            'barber_id'=>$barber->id,'barber_access_enabled'=>true,'barber_access_version'=>1,'is_admin'=>false]);
        WorkSchedule::create(['barber_id'=>$other->id,'weekday'=>1,'opens_at'=>'08:00','closes_at'=>'17:00','enabled'=>true]);
        $client=Client::create(['name'=>'Cliente','phone'=>'987654321','active'=>true]);
        $service=Service::create(['name'=>'Corte','duration_minutes'=>30,'price_cents'=>3000]);
        $appointment=Appointment::create(['barber_id'=>$barber->id,'client_id'=>$client->id,'service_id'=>$service->id,
            'idempotency_key'=>(string)Str::uuid(),'request_hash'=>hash('sha256','schedule-test'),
            'starts_at'=>now()->addDay()->setTime(10,0),'ends_at'=>now()->addDay()->setTime(10,30),'status'=>'confirmed','source'=>'web']);
        $rules=array_map(fn($day)=>['weekday'=>$day,'blocks'=>$day===1?[
            ['opens_at'=>'09:00','closes_at'=>'12:00'],['opens_at'=>'14:00','closes_at'=>'18:00']
        ]:[]],range(0,6));
        $this->putJson('/api/barber/schedules',['rules'=>$rules])->assertUnauthorized();
        $this->actingAs($account,'barber')->withSession(['barber_access_version'=>1]);
        $this->putJson('/api/barber/schedules',['barber_id'=>$other->id,'rules'=>$rules])->assertUnprocessable();
        $this->putJson('/api/barber/schedules',['booking_days_ahead'=>90,'rules'=>$rules])->assertUnprocessable();
        $this->putJson('/api/barber/schedules',['rules'=>$rules])->assertOk();
        $this->getJson('/api/barber/schedules')->assertJsonCount(2,'rules.1.blocks')
            ->assertJsonPath('rules.1.blocks.0.opens_at','09:00');
        $this->assertDatabaseHas('work_schedules',['barber_id'=>$other->id,'weekday'=>1,'opens_at'=>'08:00:00']);
        $this->assertSame(7,(int)$barber->fresh()->booking_days_ahead);
        $this->assertDatabaseHas('appointments',['id'=>$appointment->id,'status'=>'confirmed']);
        $rules[1]['blocks'][1]['opens_at']='11:00';
        $this->putJson('/api/barber/schedules',['rules'=>$rules])->assertUnprocessable();
        $this->getJson('/api/barber/schedules')->assertJsonPath('rules.1.blocks.1.opens_at','14:00');
        $account->update(['barber_access_enabled'=>false]);
        $this->actingAs($account->fresh(),'barber')->putJson('/api/barber/schedules',['rules'=>$rules])->assertUnauthorized();
    }

    public function test_barber_can_block_and_release_own_dates_only(): void
    {
        $barber=Barber::create(['name'=>'Luis','active'=>true,'booking_days_ahead'=>10]);
        $other=Barber::create(['name'=>'Otro','active'=>true]);
        $account=User::create(['name'=>'Luis','email'=>'timeoff@example.test','password'=>'barber-password-123',
            'barber_id'=>$barber->id,'barber_access_enabled'=>true,'barber_access_version'=>1,'is_admin'=>false]);
        $start=now()->addDays(2)->toDateString();
        $end=now()->addDays(3)->toDateString();
        $data=['day'=>$start,'ends_on'=>$end,'reason'=>'Descanso'];
        $foreign=\App\Models\TimeOff::create(['barber_id'=>$other->id]+$data);
        $this->postJson('/api/barber/time-offs',$data)->assertUnauthorized();
        $this->actingAs($account,'barber')->withSession(['barber_access_version'=>1]);
        $this->postJson('/api/barber/time-offs',$data+['barber_id'=>$other->id])->assertUnprocessable();
        $this->postJson('/api/barber/time-offs',['day'=>$end,'ends_on'=>$start])->assertUnprocessable();
        $id=$this->postJson('/api/barber/time-offs',$data)->assertCreated()->json('time_off.id');
        $this->getJson('/api/barber/schedules')->assertJsonCount(1,'time_offs')->assertJsonPath('time_offs.0.id',$id);
        $this->deleteJson('/api/barber/time-offs/'.$foreign->id)->assertNotFound();
        $this->assertDatabaseHas('time_offs',['id'=>$foreign->id]);
        $service=Service::create(['name'=>'Corte','duration_minutes'=>30,'price_cents'=>3000,'active'=>true]);
        foreach ([now()->addDays(2),now()->addDays(3)] as $d) {
            WorkSchedule::create(['barber_id'=>$barber->id,'weekday'=>$d->dayOfWeek,'opens_at'=>'09:00','closes_at'=>'18:00','enabled'=>true]);
            $this->getJson('/api/public/availability?'.http_build_query(['barber_id'=>$barber->id,'service_id'=>$service->id,'date'=>$d->toDateString()]))
                ->assertOk()->assertJsonCount(0,'slots');
        }
        $this->deleteJson('/api/barber/time-offs/'.$id)->assertOk();
        $this->assertDatabaseMissing('time_offs',['id'=>$id]);
        $client=Client::create(['name'=>'Cliente','phone'=>'987654321','active'=>true]);
        $appointment=Appointment::create(['barber_id'=>$barber->id,'client_id'=>$client->id,'service_id'=>$service->id,
            'idempotency_key'=>(string)Str::uuid(),'request_hash'=>hash('sha256','time-off-test'),
            'starts_at'=>now()->addDays(2)->setTime(10,0),'ends_at'=>now()->addDays(2)->setTime(10,30),'status'=>'confirmed','source'=>'web']);
        $this->postJson('/api/barber/time-offs',['day'=>$start,'ends_on'=>$start])->assertStatus(409);
        $this->assertDatabaseHas('appointments',['id'=>$appointment->id,'status'=>'confirmed']);
        $this->postJson('/api/barber/time-offs',['day'=>$end,'ends_on'=>$end])->assertCreated();
        $this->assertDatabaseHas('time_offs',['barber_id'=>$barber->id,'day'=>$end,'ends_on'=>$end]);
    }

    public function test_barber_login_and_password_reset_invalidate_old_sessions(): void
    {
        $barber=Barber::create(['name'=>'Luis','active'=>true]);
        $account=User::create(['name'=>'Luis','email'=>'staff@example.test','password'=>'barber-password-123','barber_id'=>$barber->id,'barber_access_enabled'=>true,'barber_access_version'=>1,'is_admin'=>false]);
        $this->postJson('/api/login',['email'=>$account->email,'password'=>'incorrect-password'])->assertUnprocessable();
        $this->postJson('/api/login',['email'=>$account->email,'password'=>'barber-password-123'])->assertOk()->assertJsonPath('role','barber')->assertJsonPath('redirect','/barbero');
        $this->getJson('/api/barber/session')->assertJsonPath('profile.id',$barber->id);
        $this->patchJson('/api/barber/password',['current_password'=>'barber-password-123','password'=>'new-password-123','password_confirmation'=>'new-password-123'])->assertOk();
        $this->assertSame(2,$account->fresh()->barber_access_version);
        $this->withSession(['barber_access_version'=>1])->getJson('/api/barber/agenda')->assertUnauthorized();
    }
}
