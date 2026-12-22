<?php

// Run with: php tests/hangar-compatibility.php
require_once __DIR__.'/../src/Services/HangarService.php';

use FateFighter\MinecraftPlugins\Services\HangarService;

$service = new HangarService();
$nextPage = new ReflectionMethod($service, 'hasNextVersionPage');
$match = new ReflectionMethod($service, 'matchPlatformVersions');

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$check($nextPage->invoke($service, ['pagination' => ['count' => 51]], 0, 25), 'Second page expected');
$check($nextPage->invoke($service, ['pagination' => ['count' => 51]], 25, 25), 'Third page expected');
$check(!$nextPage->invoke($service, ['pagination' => ['count' => 51]], 50, 1), 'Last page expected');
$check(!$nextPage->invoke($service, ['pagination' => ['count' => 25]], 0, 25), 'Exact last page expected');

$row = static fn (array $versions): array => ['platformDependencies' => ['VELOCITY' => $versions]];
$check($match->invoke($service, [$row(['3.1.1'])], 'VELOCITY', '3.1.1', true) === true, 'Exact match');
$check($match->invoke($service, [$row(['3.2.0'])], 'VELOCITY', '3.1.1', true) === false, 'Known mismatch');
$check($match->invoke($service, [$row([])], 'VELOCITY', '3.1.1', true) === null, 'Missing metadata');
$check($match->invoke($service, [$row(['3.0.0-3.2.0'])], 'VELOCITY', '3.1.1', true) === true, 'Range match');

echo "Hangar compatibility checks passed.\n";
