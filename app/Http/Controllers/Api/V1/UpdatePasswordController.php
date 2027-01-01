<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdatePasswordRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class UpdatePasswordController extends Controller
{
    public function __invoke(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! Hash::check($request->input('current_password'), $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => trans('auth.password'),
            ]);
        }

        $user->forceFill([
            'password' => $request->input('password'),
        ])->save();

        // Revoke every bearer token except the one used for this request,
        // so a password change also kicks out other token sessions. In
        // cookie mode there is no current database token, so all tokens
        // are revoked. (The exists check excludes Sanctum::actingAs test
        // doubles, which are mocks of the token model without a DB row.)
        $currentToken = $user->currentAccessToken();
        $user->tokens()
            ->when(
                $currentToken instanceof PersonalAccessToken && $currentToken->exists,
                fn (Builder $query): Builder => $query->whereKeyNot($currentToken->getKey())
            )
            ->delete();

        return response()->json(['message' => 'Password updated successfully']);
    }
}
