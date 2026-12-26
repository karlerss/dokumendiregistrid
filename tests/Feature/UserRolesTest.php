<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PortalAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_defaults_to_reader_and_role_changes_replace_old_access(): void
    {
        $email = 'reader@example.test';
        $password = 'a test password';
        $this->artisan('users:create', ['email' => strtoupper($email)])
            ->expectsQuestion('Password', $password)
            ->expectsQuestion('Confirm password', $password)
            ->assertSuccessful();

        $user = User::sole();
        $this->assertSame($email, $user->email);
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertTrue($user->hasExactRoles(['user']));
        $this->artisan('users:create', ['email' => $email, '--role' => 'admin'])->assertFailed();
        $this->artisan('users:role', ['email' => $email, 'role' => 'invalid'])->assertFailed();
        $this->assertTrue($user->fresh()->hasExactRoles(['user']));

        foreach (['admin', 'regulator', 'user', 'none'] as $role) {
            $this->artisan('users:role', compact('email', 'role'))->assertSuccessful();
            $account = $user->fresh();
            $this->assertSame($role !== 'none', $account->can('access-portal'));
            $this->assertSame(in_array($role, ['regulator', 'admin']), $account->can('view-compliance'));
            $this->assertSame($role === 'admin', $account->can('manage-portal'));
        }
    }

    public function test_only_an_account_with_a_role_can_log_in_and_logout_ends_access(): void
    {
        app(PortalAccess::class)->setOpen(false);
        config(['compliance.admin_token' => 'mcp-only']);
        $user = User::factory()->create();
        $credentials = ['email' => $user->email, 'password' => 'password'];

        $this->withSession(['is_admin' => true])->get('/arhiiv')->assertStatus(451);
        $this->post('/login', ['token' => 'mcp-only'])->assertSessionHasErrors();
        $this->post('/login', $credentials)->assertSessionHasErrors('email');
        $this->assertGuest();

        $user->assignRole('user');
        $this->post('/login', ['password' => 'wrong'] + $credentials)->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/login', $credentials)->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->get('/arhiiv')->assertOk()->assertSee('Logi välja');
        $this->get('/api/documents')->assertStatus(451);
        $this->postJson('/mcp')->assertUnauthorized();
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
        $this->get('/arhiiv')->assertStatus(451);
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'unknown@example.test', 'password' => 'wrong'])->assertSessionHasErrors();
        }
        $this->post('/login')->assertTooManyRequests();
    }
}
