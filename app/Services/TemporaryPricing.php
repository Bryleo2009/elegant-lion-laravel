<?php
namespace App\Services;

use App\Models\Service;
use Illuminate\Support\Facades\DB;

class TemporaryPricing
{
    public function quote(Service $service, string $date, bool $locked = false): array
    {
        $query = DB::table('temporary_prices')->where('service_id', $service->id)
            ->where('active', true)->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)
            ->orderByDesc('id');
        // El servicio ya está bloqueado al confirmar; lectura actual en MySQL.
        if ($locked) $query->lockForUpdate();
        $rule = $query->first();
        return ['price_cents' => (int) ($rule?->price_cents ?? $service->price_cents),
            'base_price_cents' => (int) $service->price_cents, 'temporary' => $rule !== null];
    }
}
