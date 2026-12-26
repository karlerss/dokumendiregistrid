<?php

namespace Tests\Feature;

use App\Support\PortalAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PortalAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_closure_precedes_document_lookup_and_never_echoes_a_search_or_slug(): void
    {
        app(PortalAccess::class)->setOpen(false);
        $this->get('/?query=confidential')->assertOk()->assertSee('Portaal on suletud')
            ->assertDontSee('confidential')->assertDontSee('alpinejs')
            ->assertSee('<!--email_off--><a href="mailto:karl.erss@gmail.com"', false);
        foreach (['/dokumendid/999/confidential', '/toimikud/confidential', '/arhiiv', '/sitemap.xml',
            '/sitemaps/test/2024.xml', '/eemaldamistaotlus/999', '/storage/test', '/out.tsv', '/unknown'] as $path) {
            $this->get($path)->assertStatus(451)->assertDontSee('confidential')
                ->assertSee('https://dokumendiregistrid.karlerss.com/', false)
                ->assertHeader('X-Robots-Tag', 'noindex')->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->post('/documents/999/summarize')->assertStatus(451);
        $this->get('/api/documents/999')->assertStatus(451)
            ->assertJsonPath('notice', 'https://dokumendiregistrid.karlerss.com/');
        $this->get('/api/documents?query=confidential')->assertStatus(451)->assertDontSee('confidential');
        $this->call('HEAD', '/dokumendid/999')->assertStatus(451)->assertContent('');
        $this->postJson('/mcp')->assertUnauthorized();
    }

    public function test_only_an_admin_can_change_state_and_reopening_requires_confirmation(): void
    {
        $path = '/haldus/juurdepaas';
        $this->get($path)->assertForbidden();
        $this->post($path, ['state' => 'closed'])->assertForbidden();
        $this->actingAsRole('admin')->post($path, ['state' => 'closed'])->assertRedirect($path);
        $this->get($path)->assertOk()->assertSee('AVA');
        $this->get('/arhiiv')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->post($path, ['state' => 'open'])->assertSessionHasErrors('confirmation');
        $this->post('/logout')->assertRedirect('/');
        $this->post($path, ['state' => 'open', 'confirmation' => 'AVA'])->assertStatus(451);
        $this->get('/')->assertSee('Portaal on suletud');
        $this->get('/login')->assertOk();
        $admin = \App\Models\User::factory()->create()->assignRole('admin');
        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect('/');
        $this->assertAuthenticatedAs($admin);
        $this->post($path, ['state' => 'open', 'confirmation' => 'AVA'])->assertRedirect($path);
        $this->post('/logout');
        $this->get('/arhiiv')->assertOk();
    }
}
