<?php

namespace Tests;

use App\Models\User;
use App\Support\PortalAccess;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function actingAsRole(string $role): static
    {
        return $this->actingAs(User::factory()->create()->assignRole($role));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('r2');
        Storage::fake('r2_private');
        // Keep the open-portal fixtures independent of the actual deployment.
        $marker = tempnam(sys_get_temp_dir(), 'portal-test-');
        $this->app->instance(PortalAccess::class, new PortalAccess($marker));
        $this->beforeApplicationDestroyed(static function () use ($marker) {
            if (is_file($marker)) {
                unlink($marker);
            }
        });
    }
}
