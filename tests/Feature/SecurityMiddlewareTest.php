<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class SecurityMiddlewareTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'auth', \App\Http\Middleware\CheckUserIsActive::class, \App\Http\Middleware\SingleSession::class])->group(function () {
            Route::get('/dummy-protected', function () {
                return 'Success';
            });
        });
    }

    public function test_it_blocks_inactive_staff_users(): void
    {
        $user = clone User::first(); // Assuming first is Super Admin, we create a Staff user
        $staff = User::create([
            'name' => 'Staff',
            'email' => 'staff@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'is_active' => 0
        ]);

        $response = $this->actingAs($staff)->get('/dummy-protected');

        $response->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_it_blocks_an_existing_api_token_after_staff_deactivation(): void
    {
        $staff = User::create([
            'name' => 'API Staff',
            'email' => 'api-staff@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'is_active' => 1,
        ]);
        $token = $staff->createToken('pos-token')->plainTextToken;
        $staff->update(['is_active' => 0]);

        $this->withToken($token)
            ->getJson('/api/pos/init')
            ->assertForbidden()
            ->assertJson(['message' => 'Account is deactivated.']);
    }

    public function test_revoking_staff_access_removes_tokens_and_sessions_without_deactivating_other_staff(): void
    {
        $staff = User::create([
            'name' => 'Revoked Staff',
            'email' => 'revoked-staff@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'is_active' => 0,
            'current_session_id' => 'revoked-current-session',
        ]);
        $otherStaff = User::create([
            'name' => 'Other Staff',
            'email' => 'other-staff@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'is_active' => 1,
            'current_session_id' => 'other-current-session',
        ]);
        $staff->createToken('revoked-token');
        $otherStaff->createToken('other-token');
        $this->insertSession('revoked-session', $staff->id);
        $this->insertSession('other-session', $otherStaff->id);

        $staff->revokeAccessArtifacts();

        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $staff->id]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $staff->id]);
        $this->assertNull($staff->fresh()->current_session_id);
        $this->assertTrue((bool) $otherStaff->fresh()->is_active);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $otherStaff->id]);
        $this->assertDatabaseHas('sessions', ['user_id' => $otherStaff->id]);
    }

    public function test_revoking_access_artifacts_does_not_affect_a_super_admin(): void
    {
        $admin = User::create([
            'name' => 'Protected Admin',
            'email' => 'protected-admin@example.com',
            'password' => bcrypt('password'),
            'user_type' => 1,
            'is_active' => 0,
            'current_session_id' => 'admin-current-session',
        ]);
        $admin->createToken('admin-token');
        $this->insertSession('admin-session', $admin->id);

        $admin->revokeAccessArtifacts();

        $this->assertSame('admin-current-session', $admin->fresh()->current_session_id);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $admin->id]);
        $this->assertDatabaseHas('sessions', ['user_id' => $admin->id]);
    }

    public function test_logout_revokes_only_the_current_users_pos_tokens(): void
    {
        $user = User::create([
            'name' => 'Logout Staff',
            'email' => 'logout-staff@example.com',
            'password' => bcrypt('password'),
            'user_type' => 1,
            'is_active' => 1,
            'current_session_id' => 'logout-session',
        ]);
        $otherUser = User::create([
            'name' => 'Other Token Owner',
            'email' => 'other-token-owner@example.com',
            'password' => bcrypt('password'),
            'user_type' => 1,
            'is_active' => 1,
        ]);
        $posToken = $user->createToken('pos-pwa', ['pos:access'])->plainTextToken;
        $user->createToken('unrelated-token');
        $otherUser->createToken('pos-pwa', ['pos:access']);

        $this->actingAs($user)->get('/logout')->assertRedirect('/');

        $this->assertGuest();
        $this->assertNull($user->fresh()->current_session_id);
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'pos-pwa',
        ]);
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'unrelated-token',
        ]);
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $otherUser->id,
            'name' => 'pos-pwa',
        ]);
        $this->withToken($posToken)->getJson('/api/pos/init')->assertUnauthorized();
    }

    public function test_it_blocks_pos_api_access_without_order_create_permission(): void
    {
        $staff = User::create([
            'name' => 'Non POS Staff',
            'email' => 'non-pos@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'is_active' => 1,
        ]);
        $token = $staff->createToken('staff-token')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/pos/init')
            ->assertForbidden();
    }

    public function test_it_throttles_repeated_api_login_failures(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/login', [
                'email' => 'missing@example.com',
                'password' => 'incorrect',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/login', [
            'email' => 'missing@example.com',
            'password' => 'incorrect',
        ])->assertTooManyRequests();
    }

    public function test_pos_reauthentication_requires_an_authenticated_session(): void
    {
        $this->postJson('/admin/pos/ajax-login', [
            'email' => 'missing-reauth@example.com',
            'password' => 'incorrect',
        ])->assertUnauthorized();
    }

    public function test_pos_reauthentication_cannot_switch_the_session_to_another_account(): void
    {
        $currentUser = User::create([
            'name' => 'Current POS User',
            'email' => 'current-pos@example.com',
            'password' => bcrypt('current-password'),
            'user_type' => 1,
            'is_active' => 1,
        ]);
        $otherUser = User::create([
            'name' => 'Other POS User',
            'email' => 'other-pos@example.com',
            'password' => bcrypt('other-password'),
            'user_type' => 1,
            'is_active' => 1,
        ]);

        $this->actingAs($currentUser)
            ->postJson('/admin/pos/ajax-login', [
                'email' => $otherUser->email,
                'password' => 'other-password',
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Reauthentication identity does not match the active POS session.');

        $this->assertAuthenticatedAs($currentUser);
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $otherUser->id,
            'name' => 'pos-pwa',
        ]);
    }

    public function test_pos_reauthentication_refreshes_only_the_current_users_token(): void
    {
        $user = User::create([
            'name' => 'Reauth POS User',
            'email' => 'reauth-pos@example.com',
            'password' => bcrypt('correct-password'),
            'user_type' => 1,
            'is_active' => 1,
        ]);
        $user->createToken('pos-pwa', ['pos:access']);

        $response = $this->actingAs($user)
            ->postJson('/admin/pos/ajax-login', [
                'email' => strtoupper($user->email),
                'password' => 'correct-password',
            ])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);

        $this->assertAuthenticatedAs($user);
        $this->assertNotEmpty($response->json('data.token'));
        $this->assertSame(1, $user->tokens()->where('name', 'pos-pwa')->count());
    }

    public function test_pos_reauthentication_reevaluates_revoked_order_create_permission(): void
    {
        $role = UserRole::forceCreate(['name' => 'Revoked POS Creator']);
        $permission = Permission::where('name', 'order_create')->firstOrFail();
        UserRolePermission::forceCreate([
            'name' => $permission->name,
            'permission_name' => $permission->name,
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);
        $user = User::create([
            'name' => 'Revoked POS User',
            'email' => 'revoked-pos@example.com',
            'password' => bcrypt('correct-password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
        $existingToken = $user->createToken('pos-pwa', ['pos:access'])->accessToken;

        UserRolePermission::where('role_id', $role->id)
            ->where('permission_name', 'order_create')
            ->delete();

        $this->actingAs($user)
            ->postJson('/admin/pos/ajax-login', [
                'email' => $user->email,
                'password' => 'correct-password',
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'You are not authorized to access the POS.');

        $this->assertAuthenticatedAs($user);
        $this->assertSame([$existingToken->id], $user->tokens()->where('name', 'pos-pwa')->pluck('id')->all());
    }

    public function test_it_throttles_repeated_pos_reauthentication_failures(): void
    {
        $user = User::create([
            'name' => 'Throttled POS User',
            'email' => 'throttled-reauth@example.com',
            'password' => bcrypt('correct-password'),
            'user_type' => 1,
            'is_active' => 1,
        ]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->actingAs($user)->postJson('/admin/pos/ajax-login', [
                'email' => $user->email,
                'password' => 'incorrect',
            ])->assertUnauthorized();
        }

        $this->actingAs($user)->postJson('/admin/pos/ajax-login', [
            'email' => $user->email,
            'password' => 'incorrect',
        ])->assertTooManyRequests();
    }

    public function test_it_allows_inactive_super_admins(): void
    {
        $admin = User::first(); // Super admin user_type = 1
        $admin->update(['is_active' => 0]);

        $request = \Illuminate\Http\Request::create('/dummy-protected', 'GET');
        $request->setUserResolver(function () use ($admin) {
            return $admin;
        });

        $middleware = new \App\Http\Middleware\CheckUserIsActive();
        $response = $middleware->handle($request, function () {
            return response('Next');
        });

        $this->assertEquals('Next', $response->getContent());
    }

    public function test_it_blocks_sessions_that_do_not_match_current_session_id(): void
    {
        $role = \App\Models\UserRole::forceCreate([
            'name' => 'Test Role'
        ]);

        $user = User::create([
            'name' => 'Dummy',
            'email' => 'dummy2@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
        $user->update(['current_session_id' => 'different-session-id']);

        $response = $this->withSession(['_token' => 'invalid-session-id'])
                         ->actingAs($user)
                         ->get('/dummy-protected');

        $response->assertRedirect('/');
    }

    private function insertSession(string $id, int $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '192.0.2.1',
            'user_agent' => 'Test Agent',
            'payload' => 'test-payload',
            'last_activity' => now()->timestamp,
        ]);
    }
}
