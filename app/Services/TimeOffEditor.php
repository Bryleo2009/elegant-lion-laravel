<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\TimeOff;

class TimeOffEditor
{
    public static function rules(): array
    {
        return [
            'day' => ['required','date_format:Y-m-d'],
            'ends_on' => ['required','date_format:Y-m-d','after_or_equal:day'],
            'reason' => ['nullable','string','max:200'],
        ];
    }

    // Caller must hold the barber row lock, shared with booking creation.
    public function storeLocked(Barber $barber, array $data): TimeOff
    {
        if (Appointment::where('barber_id', $barber->id)
            ->whereBetween('starts_at', [$data['day'].' 00:00:00', $data['ends_on'].' 23:59:59'])
            ->where('status', 'confirmed')->lockForUpdate()->first()) {
            throw new BookingConflict('Hay citas confirmadas dentro del rango. Coordina esas citas antes de bloquearlo.');
        }
        return TimeOff::updateOrCreate(
            ['barber_id' => $barber->id, 'day' => $data['day']],
            ['ends_on' => $data['ends_on'], 'reason' => $data['reason'] ?? null]
        );
    }

    public function removeLocked(Barber $barber, int $id): void
    {
        TimeOff::where('barber_id', $barber->id)->whereKey($id)->firstOrFail()->delete();
    }
}
