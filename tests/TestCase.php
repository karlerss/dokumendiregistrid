<?php

namespace Tests;

use App\Support\PortalAccess;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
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
