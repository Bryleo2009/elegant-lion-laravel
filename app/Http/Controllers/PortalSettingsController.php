<?php
namespace App\Http\Controllers;

use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PortalSettingsController
{
    public function publicAnnouncements(): JsonResponse
    {
        $today = now(config('app.timezone'))->toDateString();
        return response()->json(['announcements' => DB::table('announcements')
            ->where('active', true)->where('starts_on', '<=', $today)->where('ends_on', '>=', $today)
            ->orderByDesc('id')->get(['id','title','message','type'])])
            ->header('Cache-Control', 'no-store');
    }

    public function announcements(): JsonResponse
    {
        return response()->json(['items' => DB::table('announcements')->orderByDesc('starts_on')->orderByDesc('id')->get()]);
    }

    public function saveAnnouncement(Request $request, ?int $id = null): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required','string','max:120'],
            'message' => ['required','string','max:1000'],
            'type' => ['required','in:info,warning,promotion'],
            'starts_on' => ['required','date_format:Y-m-d'],
            'ends_on' => ['required','date_format:Y-m-d','after_or_equal:starts_on'],
            'active' => ['required','boolean'],
        ]);
        $data['updated_at'] = now();
        if ($id === null) {
            $id = DB::table('announcements')->insertGetId($data + ['created_at' => now()]);
        } else {
            abort_unless(DB::table('announcements')->where('id',$id)->exists(),404);
            DB::table('announcements')->where('id',$id)->update($data);
        }
        return response()->json(['item' => DB::table('announcements')->find($id)]);
    }

    public function deleteAnnouncement(int $id): JsonResponse
    {
        abort_unless(DB::table('announcements')->where('id',$id)->delete(),404);
        return response()->json(['ok' => true]);
    }

    public function prices(): JsonResponse
    {
        return response()->json(['items' => DB::table('temporary_prices')->join('services','services.id','=','temporary_prices.service_id')
            ->orderByDesc('temporary_prices.starts_on')->orderByDesc('temporary_prices.id')
            ->get(['temporary_prices.*','services.name as service_name','services.price_cents as base_price_cents'])]);
    }

    public function savePrice(Request $request, ?int $id = null): JsonResponse
    {
        $data = $request->validate([
            'service_id' => ['required','integer','exists:services,id'],
            'price_cents' => ['required','integer','between:0,99999999'],
            'starts_on' => ['required','date_format:Y-m-d'],
            'ends_on' => ['required','date_format:Y-m-d','after_or_equal:starts_on'],
            'active' => ['required','boolean'],
        ]);
        return DB::transaction(function () use ($data,$id) {
            // Mantener el servicio de una regla existente inmutable; todos los cambios
            // se serializan con el mismo lock usado al confirmar una reserva.
            Service::whereKey($data['service_id'])->lockForUpdate()->firstOrFail();
            if ($id !== null) {
                $old = DB::table('temporary_prices')->where('id',$id)->lockForUpdate()->first();
                abort_unless($old,404);
                if ((int) $old->service_id !== (int) $data['service_id']) {
                    throw ValidationException::withMessages(['service_id' => 'Para cambiar el servicio, crea otra regla.']);
                }
            }
            if ($data['active']) {
                $overlap = DB::table('temporary_prices')->where('service_id',$data['service_id'])->where('active',true)
                    ->where('starts_on','<=',$data['ends_on'])->where('ends_on','>=',$data['starts_on'])
                    ->when($id !== null, fn ($q) => $q->where('id','!=',$id))->lockForUpdate()->first();
                if ($overlap) throw ValidationException::withMessages(['starts_on' => 'Ya existe un precio temporal activo para ese servicio en fechas que se cruzan.']);
            }
            $data['updated_at'] = now();
            if ($id === null) $id = DB::table('temporary_prices')->insertGetId($data + ['created_at' => now()]);
            else DB::table('temporary_prices')->where('id',$id)->update($data);
            return response()->json(['item' => DB::table('temporary_prices')->find($id)]);
        },3);
    }

    public function deletePrice(int $id): JsonResponse
    {
        return DB::transaction(function () use ($id) {
            $rule = DB::table('temporary_prices')->find($id);
            abort_unless($rule,404);
            Service::whereKey($rule->service_id)->lockForUpdate()->firstOrFail();
            abort_unless(DB::table('temporary_prices')->where('id',$id)->delete(),404);
            return response()->json(['ok' => true]);
        },3);
    }
}
