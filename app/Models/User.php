<?php
namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    protected $fillable = ['name', 'email', 'password', 'is_admin', 'barber_id', 'barber_access_enabled', 'barber_access_version'];
    protected $hidden = ['password', 'remember_token'];
    protected function casts(): array { return ['is_admin' => 'boolean', 'barber_access_enabled' => 'boolean', 'barber_access_version' => 'integer', 'password' => 'hashed', 'email_verified_at' => 'datetime']; }
}
