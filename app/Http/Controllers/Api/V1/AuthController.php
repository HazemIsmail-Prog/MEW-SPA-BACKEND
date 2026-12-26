<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $this->ensureIsNotRateLimited($request);

        $credentials = $request->only(['username', 'password']);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($this->throttleKey($request));

            throw ValidationException::withMessages([
                'username' => trans('auth.failed'),
            ]);
        }

        $user = Auth::user();

        if (! $user->is_active) {
            Auth::logout();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
            RateLimiter::hit($this->throttleKey($request));

            throw ValidationException::withMessages([
                'username' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey($request));

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return $this->userResponse($request, $user);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Logged out successfully'])
            ->withCookie(Cookie::forget('impersonator_id'));
    }

    public function me(Request $request): JsonResponse
    {
        return $this->userResponse($request, $request->user());
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->update($request->validated());

        return $this->userResponse($request, $user);
    }

    public function switchParty(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'party_id' => ['required', 'integer', 'exists:parties,id'],
        ]);

        $user = $request->user();

        abort_unless($user->parties()->whereKey($validated['party_id'])->exists(), 403);

        $user->parties()->newPivotQuery()
            ->where('user_id', $user->id)
            ->update(['is_current' => false]);
        $user->parties()->syncWithoutDetaching([$validated['party_id'] => ['is_current' => true]]);

        return $this->userResponse($request, $user->fresh());
    }

    public function impersonate(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('users.impersonate') ?? false, 403);
        abort_if($request->cookie('impersonator_id') !== null, 403);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $target = User::query()->findOrFail($validated['user_id']);

        if ((int) $target->id === (int) $request->user()->id) {
            throw ValidationException::withMessages([
                'user_id' => 'لا يمكنك تسجيل الدخول باسم نفسك.',
            ]);
        }

        if (! $target->is_active) {
            throw ValidationException::withMessages([
                'user_id' => 'المستخدم غير مفعّل.',
            ]);
        }

        $originalId = $request->user()->id;
        $originalName = $request->user()->name;

        $this->loginAsUser($target);

        return $this->userResponse($request, $target, ['id' => $originalId, 'name' => $originalName], false)
            ->withCookie(Cookie::make(
                'impersonator_id',
                $this->signedImpersonatorValue($originalId),
                480,
                '/',
                null,
                $request->isSecure(),
                true,
                false,
                'lax',
            ));
    }

    public function stopImpersonating(Request $request): JsonResponse
    {
        $impersonatorId = $this->impersonatorIdFromRequest($request);

        abort_unless(filled($impersonatorId), 403);

        $original = User::query()->findOrFail($impersonatorId);

        $this->loginAsUser($original);

        return $this->userResponse($request, $original, null, false)
            ->withCookie(Cookie::forget('impersonator_id'));
    }

    private function loginAsUser(User $user): void
    {
        Auth::guard('web')->login($user);
        Auth::guard('sanctum')->setUser($user);
    }

    /**
     * @param  array{id: int, name: string}|null  $impersonator
     */
    private function userResponse(Request $request, User $user, ?array $impersonator = null, bool $resolveImpersonatorFromCookie = true): JsonResponse
    {
        $data = (new UserResource($user->load(['projects', 'permissions', 'parties'])))->resolve($request);
        $data['impersonator'] = $resolveImpersonatorFromCookie ? $this->impersonatorPayload($request) : $impersonator;

        return response()->json(['data' => $data]);
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private function signedImpersonatorValue(int $userId): string
    {
        return $userId.'.'.hash_hmac('sha256', (string) $userId, (string) config('app.key'));
    }

    private function impersonatorIdFromRequest(Request $request): ?int
    {
        $raw = $request->cookie('impersonator_id');

        if (! filled($raw) || ! str_contains((string) $raw, '.')) {
            return null;
        }

        [$id, $signature] = explode('.', (string) $raw, 2);

        if (! ctype_digit($id) || ! hash_equals(hash_hmac('sha256', $id, (string) config('app.key')), $signature)) {
            return null;
        }

        return (int) $id;
    }

    private function impersonatorPayload(Request $request): ?array
    {
        $impersonatorId = $this->impersonatorIdFromRequest($request);

        if (! filled($impersonatorId)) {
            return null;
        }

        $impersonator = User::query()->find($impersonatorId);

        return $impersonator !== null
            ? ['id' => $impersonator->id, 'name' => $impersonator->name]
            : null;
    }

    protected function ensureIsNotRateLimited(Request $request): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey($request), 5)) {
            return;
        }

        event(new Lockout($request));

        $seconds = RateLimiter::availableIn($this->throttleKey($request));

        throw ValidationException::withMessages([
            'username' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    protected function throttleKey(Request $request): string
    {
        return Str::transliterate(Str::lower((string) $request->input('username')).'|'.$request->ip());
    }
}
