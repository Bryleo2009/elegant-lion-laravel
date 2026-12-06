<?php
namespace App\Services;

use App\Models\Barber;
use App\Models\WorkSchedule;
use Illuminate\Validation\ValidationException;

class WorkScheduleEditor
{
    public static function rules(): array
    {
        return [
            'rules' => ['required','array','size:7'],
            'rules.*.weekday' => ['required','integer','between:0,6','distinct'],
            'rules.*.blocks' => ['present','array','max:4'],
            'rules.*.blocks.*.opens_at' => ['required','date_format:H:i'],
            'rules.*.blocks.*.closes_at' => ['required','date_format:H:i'],
        ];
    }

    // Debe ejecutarse dentro de una transacción con el barbero bloqueado.
    public function replaceLocked(Barber $barber, array $rules): void
    {
        foreach ($rules as $rule) {
            $blocks = collect($rule['blocks'])->sortBy('opens_at')->values();
            foreach ($blocks as $index => $block) {
                if ($block['opens_at'] >= $block['closes_at'] ||
                    (int) substr($block['opens_at'],3,2) % 30 !== 0 ||
                    (int) substr($block['closes_at'],3,2) % 30 !== 0 ||
                    ($index > 0 && $blocks[$index-1]['closes_at'] > $block['opens_at'])) {
                    throw ValidationException::withMessages(['rules'=>'Los bloques deben tener pasos de 30 minutos, fin posterior al inicio y no solaparse.']);
                }
            }
        }
        WorkSchedule::where('barber_id',$barber->id)->delete();
        foreach ($rules as $rule) {
            foreach (collect($rule['blocks'])->sortBy('opens_at')->values() as $index=>$block) {
                WorkSchedule::create([
                    'barber_id'=>$barber->id,'weekday'=>$rule['weekday'],'sort_order'=>$index,
                    'enabled'=>true,'opens_at'=>$block['opens_at'],'closes_at'=>$block['closes_at'],
                ]);
            }
        }
    }
}
