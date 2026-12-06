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

    public function test_barber_login_and_password_reset_invalidate_old_sessions(): void
    {
        $barber=Barber::create(['name'=>'Luis','active'=>true]);
        $account=User::create(['name'=>'Luis','email'=>'staff@example.test','password'=>'barber-password-123','barber_id'=>$barber->id,'barber_access_enabled'=>true,'barber_access_version'=>1,'is_admin'=>false]);
        $this->postJson('/api/barber/login',['email'=>$account->email,'password'=>'incorrect-password'])->assertUnprocessable();
        $this->postJson('/api/barber/login',['email'=>$account->email,'password'=>'barber-password-123'])->assertOk()->assertJsonPath('profile.id',$barber->id);
        $this->getJson('/api/barber/session')->assertJsonPath('profile.id',$barber->id);
        $this->patchJson('/api/barber/password',['current_password'=>'barber-password-123','password'=>'new-password-123','password_confirmation'=>'new-password-123'])->assertOk();
        $this->assertSame(2,$account->fresh()->barber_access_version);
        $this->withSession(['barber_access_version'=>1])->getJson('/api/barber/agenda')->assertUnauthorized();
    }
}
