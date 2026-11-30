<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MobileSessionApiTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'MotDePasse123!';

    private function admin(array $attributes = []): User
    {
        $admin = User::factory()->create(array_merge([
            'email' => 'admin@example.com',
            'password' => Hash::make(self::PASSWORD),
            'email_verified_at' => now(),
            'name' => 'Admin Mobile',
            'statut' => User::STATUS_ACTIVE,
        ], $attributes));

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin->assignRole($role);

        return $admin;
    }

    /**
     * @param  array<int, string>  $abilities
     */
    private function authenticate(User $user, array $abilities = ['mobile.access']): string
    {
        $token = $user->createToken('mobile-test', $abilities)->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token);

        return $token;
    }

    public function test_session_returns_current_user_and_token_expiry(): void
    {
        $admin = $this->admin();
        $expiresAt = now()->addHours(12);
        $plainTextToken = $admin->createToken('mobile', ['mobile.access'], $expiresAt)->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$plainTextToken)
            ->getJson(route('api.v1.session'));

        $response->assertOk()
            ->assertJsonPath('user.id', $admin->id)
            ->assertJsonPath('user.name', 'Admin Mobile')
            ->assertJsonPath('user.email', 'admin@example.com')
            ->assertJsonPath('user.roles.0', 'admin')
            ->assertJsonStructure(['user' => ['id', 'name', 'email', 'roles'], 'token' => ['expires_at']]);

        $this->assertNotNull($response->json('token.expires_at'));
    }

    public function test_session_requires_authentication(): void
    {
        $this->getJson(route('api.v1.session'))->assertStatus(401);
    }

    public function test_session_rejects_token_without_mobile_ability(): void
    {
        $this->authenticate($this->admin(), ['other.ability']);

        $this->getJson(route('api.v1.session'))
            ->assertStatus(403)
            ->assertJsonPath('message', 'Accès non autorisé.');
    }

    public function test_session_rejects_inactive_user(): void
    {
        $admin = $this->admin();
        $this->authenticate($admin);
        $admin->forceFill(['statut' => User::STATUS_INACTIVE])->save();

        $this->getJson(route('api.v1.session'))
            ->assertStatus(403)
            ->assertJsonPath('message', 'Accès non autorisé.');
    }

    public function test_session_rejects_user_who_must_change_password(): void
    {
        $admin = $this->admin();
        $this->authenticate($admin);
        $admin->forceFill(['must_change_password' => true])->save();

        $this->getJson(route('api.v1.session'))
            ->assertStatus(403)
            ->assertJsonPath('message', 'Accès non autorisé.');
    }

    public function test_session_rejects_expired_token(): void
    {
        $admin = $this->admin();
        $plainTextToken = $admin->createToken('mobile-test', ['mobile.access'], now()->subMinute())->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$plainTextToken)
            ->getJson(route('api.v1.session'))
            ->assertStatus(401);

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_session_does_not_update_last_login_at(): void
    {
        $admin = $this->admin(['last_login_at' => null]);
        $this->authenticate($admin);

        $this->getJson(route('api.v1.session'))->assertOk();

        $this->assertNull($admin->fresh()->last_login_at);
    }
}
