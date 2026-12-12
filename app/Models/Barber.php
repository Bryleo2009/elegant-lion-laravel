<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Barber extends Model
{
    protected $fillable = ['name', 'subtitle', 'active', 'sort_order', 'booking_days_ahead', 'photo_path'];
    protected $hidden = ['photo_path'];
    protected $appends = ['photo_url'];
    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path ? '/api/public/barbers/'.$this->id.'/photo/'.pathinfo($this->photo_path, PATHINFO_FILENAME) : null;
    }
    protected function casts(): array { return ['active' => 'boolean']; }
    public function account(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(User::class); }
    public function appointments(): HasMany { return $this->hasMany(Appointment::class); }
    public function schedules(): HasMany { return $this->hasMany(WorkSchedule::class); }
    public function timeOffs(): HasMany { return $this->hasMany(TimeOff::class); }
}
