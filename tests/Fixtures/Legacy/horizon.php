<?php

// Preserve worker policy tests for old queues without registering them in Horizon.
$plan = require config_path('horizon.php');
$plan['defaults']['supervisor-1']['queue'] = ['default'];
$plan['defaults']['spend-safety'] = [
    'connection' => 'redis',
    'queue' => ['spend-safety'],
    'balance' => 'simple',
    'maxProcesses' => 1,
    'maxTime' => 3600,
    'maxJobs' => 1,
    'memory' => 128,
    'tries' => 3,
    'timeout' => 150,
    'nice' => 0,
];
$plan['defaults']['supervisor-2'] = [
    'connection' => 'redis',
    'queue' => ['notifications'],
    'balance' => 'simple',
    'maxProcesses' => 1,
    'maxTime' => 0,
    'maxJobs' => 0,
    'memory' => 128,
    'tries' => 3,
    'timeout' => 60,
    'nice' => 0,
];
$plan['environments']['production']['supervisor-2'] = ['minProcesses' => 1, 'maxProcesses' => 1];
$plan['environments']['local']['supervisor-2'] = ['maxProcesses' => 1];

return $plan;
