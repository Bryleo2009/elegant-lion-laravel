<?php

namespace Tests\Feature;

use App\Models\Barber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_uses_one_login_page(): void
    {
        $this->withoutVite();
        $this->get('/login')->assertOk();
        $this->get('/admin')->assertRedirect('/login');
        $this->get('/barbero')->assertRedirect('/login');
    }

    public function test_admin_and_barber_share_credentials_entry_but_not_permissions(): void
    {
        $this->withoutVite();
        $admin = User::create(['name'=>'Owner','email'=>'owner@example.test','password'=>'owner-password-123','is_admin'=>true]);
        $barber = Barber::create(['name'=>'Luis','active'=>true]);
        $account = User::create(['name'=>'Luis','email'=>'staff@example.test','password'=>'staff-password-123',
            'is_admin'=>false,'barber_id'=>$barber->id,'barber_access_enabled'=>true,'barber_access_version'=>1]);

        $this->postJson('/api/login',['email'=>$admin->email,'password'=>'owner-password-123'])
            ->assertOk()->assertJsonPath('role','admin')->assertJsonPath('redirect','/admin');
        $this->assertAuthenticatedAs($admin,'web');
        $this->assertGuest('barber');
        $this->get('/login')->assertRedirect('/admin');
        $this->get('/barbero')->assertRedirect('/admin');
        $this->get('/admin')->assertOk();
        $this->getJson('/api/barber/agenda')->assertUnauthorized();

        $this->postJson('/api/login',['email'=>$account->email,'password'=>'staff-password-123'])
            ->assertOk()->assertJsonPath('role','barber')->assertJsonPath('redirect','/barbero');
        $this->assertAuthenticatedAs($account,'barber');
        $this->assertGuest('web');
        $this->get('/login')->assertRedirect('/barbero');
        $this->get('/admin')->assertRedirect('/barbero');
        $this->get('/barbero')->assertOk();
        $this->getJson('/api/admin/barbers')->assertUnauthorized();
        $this->getJson('/api/barber/session')->assertJsonPath('profile.id',$barber->id);

        $this->postJson('/api/logout')->assertOk()->assertJsonPath('redirect','/login');
        $this->assertGuest('web');
        $this->assertGuest('barber');
        $this->get('/barbero')->assertRedirect('/login');
    }

    public function test_disabled_staff_cannot_sign_in(): void
    {
        $barber = Barber::create(['name'=>'Luis','active'=>true]);
        $user = User::create(['name'=>'Luis','email'=>'disabled@example.test','password'=>'staff-password-123',
            'is_admin'=>false,'barber_id'=>$barber->id,'barber_access_enabled'=>false]);
        $credentials=['email'=>$user->email,'password'=>'staff-password-123'];
        $this->postJson('/api/login',$credentials)->assertUnprocessable();
        $user->update(['barber_access_enabled'=>true]);
        $barber->update(['active'=>false]);
        $this->postJson('/api/login',$credentials)->assertUnprocessable();
        $this->assertGuest('web');
        $this->assertGuest('barber');
    }
}
