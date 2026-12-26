<?php

namespace Tests\Feature;

use App\Support\PortalAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class FileSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PortalAccess::class)->setOpen(false);
    }

    private function loginAndGrant(): string
    {
        $admin = \App\Models\User::factory()->create()->assignRole('admin');
        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect('/');
        $this->assertAuthenticatedAs($admin);
        $this->withCookie(config('session.cookie'), session()->getId());

        return $this->post('/_file-grant')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();
    }

    public function test_gateway_checks_live_session_without_refreshing_it_or_issuing_portal_cookies(): void
    {
        $grant = $this->loginAndGrant();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $grant);
        $response = $this->withToken($grant)->post('/_file-session')->assertNoContent()
            ->assertHeader('X-Portal-Access', 'admin')->assertHeaderMissing('Set-Cookie');
        $token = $response->headers->get('X-File-Session');
        $this->assertStringNotContainsString(session()->getId(), $token);
        $this->post('/_file-session')->assertStatus(451);
        $this->get('/_file-session')->assertStatus(451);

        $this->withToken($token)->get('/_file-session')->assertNoContent()
            ->assertHeader('X-Portal-Access', 'admin')->assertHeaderMissing('X-File-Session')
            ->assertHeaderMissing('Set-Cookie')->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/logout')->assertRedirect('/');
        $this->get('/_file-session')->assertStatus(451)->assertHeaderMissing('X-Portal-Access');
        $this->assertFalse(app(PortalAccess::class)->isOpen());
    }

    public function test_guest_invalid_expired_and_unrelated_tokens_fail_closed(): void
    {
        $this->post('/_file-grant')->assertStatus(451);
        $this->get('/_file-session')->assertStatus(451);
        $grant = $this->loginAndGrant();
        $this->travel(61)->seconds();
        $this->withToken($grant)->post('/_file-session')->assertStatus(451);
        foreach (['bad', Crypt::encryptString(session()->getId()), Crypt::encryptString('file-session:'.str_repeat('x', 40))] as $token) {
            $this->withToken($token)->get('/_file-session')->assertStatus(451)->assertHeaderMissing('X-Portal-Access');
        }
    }

    public function test_file_reads_do_not_extend_portal_lifetime(): void
    {
        config(['session.lifetime' => 2]);
        $grant = $this->loginAndGrant();
        $token = $this->withToken($grant)->post('/_file-session')->assertNoContent()->headers->get('X-File-Session');
        $this->travel(90)->seconds();
        $this->withToken($token)->get('/_file-session')->assertNoContent();
        $this->travel(40)->seconds();
        $this->get('/_file-session')->assertStatus(451);
    }
}
