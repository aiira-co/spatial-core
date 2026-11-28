<?php

declare(strict_types=1);

/**
 * ScopedContainer under OpenSwoole coroutines: two coroutines resolving the same class while
 * a dependency yields must both succeed (plain PHP-DI throws a false "Circular dependency"
 * error), nested resolution must not deadlock, and a failed resolution must release the lock.
 *
 * Needs the OpenSwoole extension. Run inside an API image, for example:
 *   docker run --rm --entrypoint php -v "$PWD":/sc:ro -v /path/to/api/vendor:/vendor:ro \
 *     -e SPATIAL_TEST_AUTOLOAD=/vendor/autoload.php aiira/nx_suite_hub_api:local /sc/test/container-coroutine-test.php
 */

$autoloaders = array_filter([
    getenv('SPATIAL_TEST_AUTOLOAD') ?: null,
    __DIR__ . '/../../../nx_api/vendor/autoload.php',
    __DIR__ . '/../vendor/autoload.php',
]);
foreach ($autoloaders as $autoloader) {
    if (is_file($autoloader)) {
        require $autoloader;
        break;
    }
}
// Test this checkout's container, not the copy installed in the API's vendor directory.
require_once __DIR__ . '/../src/core/DI/ScopedContainer.php';

use OpenSwoole\Coroutine;
use OpenSwoole\Coroutine\Channel;
use Spatial\Core\DI\ScopedContainer;

if (!class_exists(Coroutine::class)) {
    fwrite(STDERR, "Skipped: the OpenSwoole extension is not loaded.\n");
    exit(0);
}

$pass = 0;
$fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : " — $detail") . PHP_EOL;
}

final class SlowDependency
{
    public function __construct()
    {
        Coroutine::usleep(20_000); // stands in for hooked file or network I/O
    }
}
final class SomeController
{
    public function __construct(public SlowDependency $dependency)
    {
    }
}
final class FailingDependency
{
    public function __construct()
    {
        Coroutine::usleep(5_000);
        throw new RuntimeException('Construction failed');
    }
}
final class FailingController
{
    public function __construct(public FailingDependency $dependency)
    {
    }
}
final class ScopedThing
{
}

/** Runs each callable in its own coroutine and returns 'ok' or the error, by index. */
function concurrently(callable ...$tasks): array
{
    $results = [];
    Coroutine::run(function () use ($tasks, &$results): void {
        $done = new Channel(count($tasks));
        foreach ($tasks as $index => $task) {
            go(function () use ($task, $index, $done, &$results): void {
                try {
                    $task();
                    $results[$index] = 'ok';
                } catch (Throwable $error) {
                    $results[$index] = $error::class . ': ' . $error->getMessage();
                }
                $done->push(true);
            });
        }
        foreach ($tasks as $_) {
            $done->pop();
        }
    });
    ksort($results);
    return $results;
}

$container = new ScopedContainer();
$results = concurrently(
    fn () => $container->make(SomeController::class),
    fn () => $container->make(SomeController::class),
    fn () => $container->get(SlowDependency::class),
);
check('Concurrent resolution of the same class succeeds while a dependency yields', $results === ['ok', 'ok', 'ok'], json_encode($results));

$container = new ScopedContainer();
$results = concurrently(fn () => $container->make(FailingController::class), fn () => $container->make(SomeController::class));
check('A failed resolution releases the lock for the next coroutine',
    str_contains($results[0] ?? '', 'Construction failed') && ($results[1] ?? '') === 'ok', json_encode($results));

$container = new ScopedContainer();
$container->markRequestScoped(ScopedThing::class);
$container->beginRequest();
$results = concurrently(function () use ($container): void {
    if ($container->get(ScopedThing::class) !== $container->get(ScopedThing::class)) {
        throw new LogicException('Request scope returned two instances');
    }
});
$container->endRequest();
check('Request-scoped entries still resolve inside a coroutine', $results === ['ok'], json_encode($results));

$plain = new ScopedContainer();
check('Resolution outside a coroutine works without the lock', $plain->make(ScopedThing::class) instanceof ScopedThing
    && $plain->get(ScopedThing::class) === $plain->get(ScopedThing::class));

echo PHP_EOL . "$pass passed, $fail failed" . PHP_EOL;
exit($fail === 0 ? 0 : 1);
