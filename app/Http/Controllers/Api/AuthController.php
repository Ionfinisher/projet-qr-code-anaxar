<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ChangePasswordRequest;
use App\Http\Requests\Api\LoginRequest;
use App\Http\Requests\Api\ProvisionalPasswordRequest;
use App\Models\User;
use App\Support\MobileAccessToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const TOKEN_NAME = 'mobile';

    private const TOKEN_ABILITY = MobileAccessToken::ABILITY;

    private const TOKEN_HOURS = 12;

    private const LOGIN_MAX_ATTEMPTS = 5;

    private const LOGIN_DECAY_SECONDS = 60;

    private const INVALID_CREDENTIALS = 'Identifiants invalides.';

    private const DUMMY_HASH = '$2y$12$ol.YSKB47EfMI7oEfdzh/eSmi.0HTRtMLGSCBJ6PDVXPdXXolZaIq';

    private const FORBIDDEN = 'Accès non autorisé.';

    private const PASSWORD_CHANGE_REQUIRED = 'Vous devez changer votre mot de passe via l’interface web avant d’utiliser l’application mobile.';

    private const TOO_MANY_ATTEMPTS = 'Trop de tentatives de connexion. Réessayez plus tard.';

    public function login(LoginRequest $request): JsonResponse
    {
        $key = self::throttleKey((string) $request->input('email'), $request->ip());

        if (RateLimiter::tooManyAttempts($key, self::LOGIN_MAX_ATTEMPTS)) {
            return response()->json(['message' => self::TOO_MANY_ATTEMPTS], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($key));
        }

        $email = mb_strtolower(trim((string) $request->input('email')));
        $user = User::query()->where('email', $email)->first();

        // Hash::check() est toujours exécuté, y compris pour un email inconnu.
        $password = (string) $request->input('password');
        $hash = $user?->password ?: self::DUMMY_HASH;
        $passwordMatches = Hash::check($password, (string) $hash);

        if ($user === null || ! $passwordMatches) {
            RateLimiter::hit($key, self::LOGIN_DECAY_SECONDS);

            return response()->json(['message' => self::INVALID_CREDENTIALS], 401);
        }

        if (! $user->isAdmin() || ! $user->isActive() || ! $user->isApproved()) {
            return response()->json(['message' => self::FORBIDDEN], 403);
        }

        if ($user->must_change_password) {
            return response()->json(['message' => self::PASSWORD_CHANGE_REQUIRED], 403);
        }

        RateLimiter::clear($key);

        $expiresAt = now()->addHours(self::TOKEN_HOURS);
        $token = $user->createToken(self::TOKEN_NAME, [self::TOKEN_ABILITY], $expiresAt)->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601String(),
            'user' => $this->userPayload($user),
        ]);
    }

    public function session(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        return response()->json([
            'user' => $this->userPayload($user),
            'token' => [
                'expires_at' => $token?->expires_at?->toIso8601String(),
            ],
        ]);
    }

    public function changeProvisionalPassword(ProvisionalPasswordRequest $request): JsonResponse
    {
        $email = mb_strtolower(trim((string) $request->input('email')));
        $key = self::throttleKey($email, $request->ip());

        if (RateLimiter::tooManyAttempts($key, self::LOGIN_MAX_ATTEMPTS)) {
            return response()->json(['message' => self::TOO_MANY_ATTEMPTS], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($key));
        }

        $user = User::query()->where('email', $email)->first();
        $currentPassword = (string) $request->input('current_password');
        $hash = $user?->password ?: self::DUMMY_HASH;
        $passwordMatches = Hash::check($currentPassword, (string) $hash);

        if ($user === null || ! $passwordMatches) {
            RateLimiter::hit($key, self::LOGIN_DECAY_SECONDS);

            return response()->json(['message' => self::INVALID_CREDENTIALS], 401);
        }

        if (! $user->isAdmin() || ! $user->isActive() || ! $user->isApproved()) {
            return response()->json(['message' => self::FORBIDDEN], 403);
        }

        if (! $user->must_change_password) {
            return response()->json(['message' => 'Le changement de mot de passe provisoire n’est pas requis.'], 409);
        }

        $newPassword = (string) $request->input('password');
        if (Hash::check($newPassword, (string) $user->password)) {
            return response()->json([
                'message' => 'Le nouveau mot de passe doit être différent du mot de passe provisoire.',
                'errors' => [
                    'password' => ['Le nouveau mot de passe doit être différent du mot de passe provisoire.'],
                ],
            ], 422);
        }

        $user->forceFill([
            'password' => Hash::make($newPassword),
            'must_change_password' => false,
        ])->save();

        $user->tokens()->delete();

        RateLimiter::clear($key);

        $expiresAt = now()->addHours(self::TOKEN_HOURS);
        $token = $user->createToken(self::TOKEN_NAME, [self::TOKEN_ABILITY], $expiresAt)->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601String(),
            'user' => $this->userPayload($user),
        ]);
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $newPassword = (string) $request->input('password');

        if (Hash::check($newPassword, (string) $user->password)) {
            return response()->json([
                'message' => 'Le nouveau mot de passe doit être différent du mot de passe actuel.',
                'errors' => [
                    'password' => ['Le nouveau mot de passe doit être différent du mot de passe actuel.'],
                ],
            ], 422);
        }

        $currentToken = $user->currentAccessToken();

        $user->forceFill([
            'password' => Hash::make($newPassword),
            'must_change_password' => false,
        ])->save();

        $user->tokens()
            ->when($currentToken instanceof PersonalAccessToken, fn ($query) => $query->whereKeyNot($currentToken->getKey()))
            ->delete();

        $expiresAt = now()->addHours(self::TOKEN_HOURS);
        $accessToken = $user->createToken(self::TOKEN_NAME, [self::TOKEN_ABILITY], $expiresAt)->plainTextToken;

        if ($currentToken instanceof PersonalAccessToken) {
            $currentToken->delete();
        }

        return response()->json([
            'message' => 'Mot de passe mis à jour.',
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601String(),
            'user' => $this->userPayload($user->fresh()),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['message' => 'Déconnecté.']);
    }

    /**
     * @return array{id: int, name: string|null, email: string, roles: array<int, string>}
     */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->getRoleNames()->values()->all(),
        ];
    }

    /**
     * Clé de limitation par email et IP, sans donnée personnelle en clair.
     */
    public static function throttleKey(string $email, ?string $ip): string
    {
        return 'mobile-login:'.sha1(mb_strtolower(trim($email)).'|'.($ip ?? ''));
    }
}
