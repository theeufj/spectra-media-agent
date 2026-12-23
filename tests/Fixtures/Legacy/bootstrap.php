<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->usePublicPath($app->basePath('docs/legacy-site'));
$app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) {
    $app['config']->set([
        'agent_work.legacy' => true,
        'agent_work.enabled' => false,
        'auth.admin_require_2fa' => false,
    ]);
});

return $app;
