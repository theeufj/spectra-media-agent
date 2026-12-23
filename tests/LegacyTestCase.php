<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Tighten\Ziggy\Ziggy;

/**
 * Exercise the archived product only for regressions in reused services.
 * The live application has no setting that enables this route collection.
 */
abstract class LegacyTestCase extends TestCase
{
    public function createApplication(): Application
    {
        Ziggy::clearRoutes();
        $app = require __DIR__.'/Fixtures/Legacy/bootstrap.php';
        $this->traitsUsedByTest = array_flip(array_values(class_uses_recursive(static::class)));
        $app->make(Kernel::class)->bootstrap();

        $app['view']->addNamespace('legacy', __DIR__.'/Fixtures/Legacy');

        return $app;
    }

    protected function tearDown(): void
    {
        Ziggy::clearRoutes();
        parent::tearDown();
    }
}
