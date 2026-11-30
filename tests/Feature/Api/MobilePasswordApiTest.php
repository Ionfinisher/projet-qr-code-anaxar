<?php

namespace Tests\Feature\Api;

use App\Http\Controllers\Api\AuthController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MobilePasswordApiTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_PASSWORD = 'Provisoire123!';
    private const NEW_PASSWORD = 'NouveauMotDePasse123!';

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear(AuthController::throttleKey('admin@example.com', '127.0.0.1'));
    }

    private function admin(array $attributes = []): User
    {
        $admin = User::factory()->create(array_merge([
            'email' => 'admin@example.com',
            'password' => Hash::make(self::OLD_PASSWORD),
            'email_verified_at' => now(),
            'name' => 'Admin Mobile',
            'statut' => User::STATUS_ACTIVE,
            'must_change_password' => true,
        ], $attributes));

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin->assignRole($role);

        return $admin;
    }

    public function test_provisional_password_change_returns_token_and_clears_flag(): void
    {
        $admin = $this->admin();
        $oldToken = $admin->createToken('mobile-old', ['mobile.access'])->plainTextToken;

        $response = $this->postJson(route('api.v1.password.provisional'), [
            'email' => 'admin@example.com',
            'current_password' => self::OLD_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);

        $response->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $admin->id)
            ->assertJsonPath('user.email', 'admin@example.com')
            ->assertJsonStructure(['access_token', 'expires_at', 'user' => ['id', 'name', 'email', 'roles']]);

        $admin->refresh();
        $this->assertFalse($admin->must_change_password);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, (string) $admin->password));
        $this->assertNull(PersonalAccessToken::findToken($oldToken));
        $this->assertNotNull(PersonalAccessToken::findToken((string) $response->json('access_token')));
    }

    public function test_provisional_password_change_rejects_invalid_credentials_with_generic_message(): void
    {
        $this->admin();

        $this->postJson(route('api.v1.password.provisional'), [
            'email' => 'admin@example.com',
            'current_password' => 'mauvais',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertStatus(401)
            ->assertJsonPath('message', 'Identifiants invalides.');
    }

    public function test_provisional_password_change_rejects_when_not_required(): void
    {
        $this->admin(['must_change_password' => false]);

        $this->postJson(route('api.v1.password.provisional'), [
            'email' => 'admin@example.com',
            'current_password' => self::OLD_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertStatus(409);
    }

    public function test_provisional_password_change_rejects_same_password(): void
    {
        $this->admin();

        $this->postJson(route('api.v1.password.provisional'), [
            'email' => 'admin@example.com',
            'current_password' => self::OLD_PASSWORD,
            'password' => self::OLD_PASSWORD,
            'password_confirmation' => self::OLD_PASSWORD,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_authenticated_password_change_rotates_tokens_and_returns_new_token(): void
    {
        $admin = $this->admin(['must_change_password' => false]);
        $currentToken = $admin->createToken('mobile-current', ['mobile.access'])->plainTextToken;
        $otherToken = $admin->createToken('mobile-other', ['mobile.access'])->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$currentToken)
            ->postJson('/api/v1/password', [
                'current_password' => self::OLD_PASSWORD,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Mot de passe mis à jour.')
            ->assertJsonStructure(['access_token', 'expires_at', 'user' => ['id', 'name', 'email', 'roles']]);

        $admin->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, (string) $admin->password));
        $this->assertNull(PersonalAccessToken::findToken($currentToken));
        $this->assertNull(PersonalAccessToken::findToken($otherToken));
        $this->assertNotNull(PersonalAccessToken::findToken((string) $response->json('access_token')));
    }

    public function test_authenticated_password_change_requires_mobile_auth(): void
    {
        $this->postJson('/api/v1/password', [
            'current_password' => self::OLD_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertStatus(401);
    }

    public function test_authenticated_password_change_rejects_wrong_current_password(): void
    {
        $admin = $this->admin(['must_change_password' => false]);
        $token = $admin->createToken('mobile-current', ['mobile.access'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/password', [
                'current_password' => 'mauvais',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])->assertStatus(422)
            ->assertJsonValidationErrors('current_password');
    }

    public function test_provisional_password_change_is_rate_limited(): void
    {
        $this->admin();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(route('api.v1.password.provisional'), [
                'email' => 'admin@example.com',
                'current_password' => 'mauvais',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])->assertStatus(401);
        }

        $this->postJson(route('api.v1.password.provisional'), [
            'email' => 'admin@example.com',
            'current_password' => self::OLD_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertStatus(429);
    }
}
