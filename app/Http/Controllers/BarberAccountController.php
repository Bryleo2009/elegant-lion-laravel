<?php
namespace App\Http\Controllers;

use App\Models\Barber;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BarberAccountController
{
    public function save(Request $request, Barber $barber): JsonResponse
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email','')))]);
        return DB::transaction(function () use ($request,$barber) {
            $barber = Barber::whereKey($barber->id)->lockForUpdate()->firstOrFail();
            $account = $barber->account()->lockForUpdate()->first();
            if ($account?->is_admin) abort(409, 'La cuenta está vinculada a un administrador.');
            $data = $request->validate([
                'email' => ['required','email','max:191',Rule::unique('users','email')->ignore($account?->id)],
                'password' => [$account ? 'nullable' : 'required','string','min:12','max:72'],
                'enabled' => ['required','boolean'],
            ]);
            if ($data['enabled'] && ! $barber->active) {
                throw ValidationException::withMessages(['enabled' => 'Activa primero al barbero.']);
            }
            $account ??= new User(['barber_id'=>$barber->id,'is_admin'=>false]);
            $account->name = $barber->name;
            $account->email = $data['email'];
            $account->barber_access_enabled = $data['enabled'];
            $account->barber_access_version = ((int) $account->barber_access_version) + 1;
            if (! empty($data['password'])) $account->password = $data['password'];
            $account->save();

            return response()->json(['account'=>$account->only(['id','email','barber_access_enabled'])]);
        },3);
    }
}
