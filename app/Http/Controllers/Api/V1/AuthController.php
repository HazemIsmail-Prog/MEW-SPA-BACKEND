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
use Laravel\Sanctum\PersonalAccessToken;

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

        // Also issue a bearer token: when the SPA origin and the API
        // origin are on different registrable domains (e.g. a custom
        // frontend domain against a *.hostingersite.com API), browsers
        // will not send/read the SameSite=Lax session cookies cross-site,
        // so cookie auth cannot work there and the SPA authenticates
        // with this token instead. Cookie auth keeps working unchanged
        // for same-site/stateful origins.
        $token = $this->issueToken(
            $user,
            'spa',
            ['*'],
            $request->boolean('remember') ? now()->addDays(30) : now()->addDay(),
        );

        return response()->json([
            'data' => $this->userPayload($request, $user),
            'token' => $token,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        // Revoke the bearer token when this request authenticated with
        // one (Sanctum::actingAs in tests uses a TransientToken, which
        // has no database row to delete).
        $currentToken = $request->user()?->currentAccessToken();
        if ($this->isDatabaseToken($currentToken)) {
            $currentToken->delete();
        }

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

        $currentToken = $request->user()->currentAccessToken();
        $isImpersonatingWithToken = $this->isDatabaseToken($currentToken)
            && collect($currentToken->abilities)->contains(
                fn (string $ability): bool => str_starts_with($ability, 'impersonator:')
            );
        abort_if($isImpersonatingWithToken, 403);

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

        // Bearer-token mode: hand back a token for the target carrying
        // the original user's id as an ability, so stopping the
        // impersonation can verify the presented original token. The
        // SPA stashes its own token and swaps to this one.
        if ($this->isDatabaseToken($currentToken)) {
            $plainTextToken = $this->issueToken(
                $target,
                'impersonate',
                ["impersonator:{$originalId}"],
                $currentToken->expires_at ?? now()->addDay(),
            );

            return response()->json([
                'data' => $this->userPayload($request, $target, ['id' => $originalId, 'name' => $originalName], false),
                'token' => $plainTextToken,
            ]);
        }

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
        // Bearer-token mode: the SPA presents its stashed original token
        // in X-Impersonator-Token. It is accepted only when it belongs
        // to the user recorded in this impersonation token's ability.
        // Both tokens are then revoked and a fresh token is issued.
        $currentToken = $request->user()?->currentAccessToken();
        if ($this->isDatabaseToken($currentToken)) {
            $impersonatorAbility = collect($currentToken->abilities)->first(
                fn (string $ability): bool => str_starts_with($ability, 'impersonator:')
            );
            $presentedToken = $request->header('X-Impersonator-Token');
            $originalToken = filled($presentedToken) ? PersonalAccessToken::findToken($presentedToken) : null;

            abort_unless(
                $impersonatorAbility !== null
                && $originalToken !== null
                && $originalToken->tokenable_type === User::class
                && (int) $originalToken->tokenable_id === (int) Str::after($impersonatorAbility, 'impersonator:'),
                403,
            );

            $original = User::query()->findOrFail($originalToken->tokenable_id);
            $expiresAt = $originalToken->expires_at ?? now()->addDay();
            $currentToken->delete();
            $originalToken->delete();

            return response()->json([
                'data' => $this->userPayload($request, $original, null, false),
                'token' => $this->issueToken($original, 'spa', ['*'], $expiresAt),
            ]);
        }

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
     * Whether the request authenticated with a real bearer token row.
     * Sanctum::actingAs() substitutes a Mockery mock of the token model
     * in tests, which passes instanceof but has no database row — those
     * requests must keep using the cookie flow.
     */
    private function isDatabaseToken(mixed $token): bool
    {
        return $token instanceof PersonalAccessToken && $token->exists;
    }

    /**
     * @param  list<string>  $abilities
     */
    private function issueToken(User $user, string $name, array $abilities = ['*'], ?\DateTimeInterface $expiresAt = null): string
    {
        return $user->createToken($name, $abilities, $expiresAt)->plainTextToken;
    }

    /**
     * @param  array{id: int, name: string}|null  $impersonator
     * @return array<string, mixed>
     */
    private function userPayload(Request $request, User $user, ?array $impersonator = null, bool $resolveImpersonatorFromCookie = true): array
    {
        $data = (new UserResource($user->load(['projects', 'permissions', 'parties'])))->resolve($request);
        $data['impersonator'] = $resolveImpersonatorFromCookie ? $this->impersonatorPayload($request) : $impersonator;

        return $data;
    }

    /**
     * @param  array{id: int, name: string}|null  $impersonator
     */
    private function userResponse(Request $request, User $user, ?array $impersonator = null, bool $resolveImpersonatorFromCookie = true): JsonResponse
    {
        return response()->json(['data' => $this->userPayload($request, $user, $impersonator, $resolveImpersonatorFromCookie)]);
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
