<?php

declare(strict_types=1);

/**
 * /api-docs must follow enableProdMode: visible in development, absent in production.
 *
 * Run: php test/api-docs-gate-test.php
 */

require dirname(__DIR__) . '/src/core/ConfigurationLoader.php';

use Spatial\Core\ConfigurationLoader;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL  {$msg}\n");
        exit(1);
    }
    echo "ok    {$msg}\n";
}

echo "== api-docs follows enableProdMode ==\n";

putenv('APP_ENV=development');
assertTrue(
    ConfigurationLoader::resolveEnableProdMode(true) === false,
    'APP_ENV=development keeps prod mode off (api-docs enabled)'
);

putenv('APP_ENV=production');
assertTrue(
    ConfigurationLoader::resolveEnableProdMode(false) === true,
    'APP_ENV=production forces prod mode (api-docs disabled)'
);

putenv('APP_ENV=staging');
assertTrue(
    ConfigurationLoader::resolveEnableProdMode(true) === false,
    'only APP_ENV=production disables api-docs'
);

$bridge = file_get_contents(dirname(__DIR__) . '/src/swoole/BridgeManager.php');
assertTrue(is_string($bridge), 'BridgeManager source is readable');
assertTrue(
    str_contains($bridge, "/api-docs") && str_contains($bridge, 'isProdMode()'),
    'BridgeManager gates /api-docs on App::isProdMode()'
);
assertTrue(
    str_contains($bridge, '/api-docs\' && !$this->app->isProdMode()'),
    '/api-docs reserved route is skipped in production'
);

$app = file_get_contents(dirname(__DIR__) . '/src/core/App.php');
assertTrue(is_string($app), 'App source is readable');
assertTrue(
    str_contains($app, 'public function isProdMode(): bool'),
    'App exposes isProdMode() for the Swoole bridge'
);

echo "\nAll api-docs gate checks passed.\n";
