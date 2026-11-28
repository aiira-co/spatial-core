<?php

declare(strict_types=1);

/**
 * Request scope under OpenSwoole coroutines: overlapping requests in one worker must keep
 * separate #[Injectable('request')] instances, each request must keep its own instance for its
 * whole lifetime (even after another request ends), coroutines started inside a request must
 * share it, and a coroutine outside any request must never pick up a request's instance.
 *
 * Each request is driven the way App::process() drives it: beginRequest() in the request's
 * coroutine, endRequest() in a finally block.
 *
 * Needs the OpenSwoole extension. Run inside an API image, for example (from the Interverse folder):
 *   docker run --rm --entrypoint php -v $PWD/Spatial_Framework:/w/Spatial_Framework:ro \
 *     -v $PWD/nx_api:/w/nx_api:ro aiira/nx_suite_hub_api:local \
 *     /w/Spatial_Framework/spatial-core/test/request-scope-coroutine-test.php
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

/** Stands in for a request-scoped database wrapper such as SuiteDB; opening it yields. */
final class RequestDb
{
    public function __construct()
    {
        Coroutine::usleep(5_000); // stands in for opening a connection (hooked network I/O)
    }
}

function ms(int $milliseconds): void
{
    Coroutine::usleep($milliseconds * 1_000);
}

/** Opens and closes a request scope around $handler, the way App::process() does. */
function handleRequest(ScopedContainer $container, callable $handler): void
{
    $container->beginRequest();
    try {
        $handler();
    } finally {
        $container->endRequest();
    }
}

/** Runs each callable in its own top-level coroutine (like the HTTP server does per request). */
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

/** Starts $task in a child coroutine and waits for its return value. */
function inChild(callable $task): mixed
{
    $result = new Channel(1);
    go(function () use ($task, $result): void {
        $result->push([$task()]);
    });
    return $result->pop()[0];
}

/** @param list<object> $instances */
function allSame(array $instances): bool
{
    return count(array_unique(array_map('spl_object_id', $instances))) === 1;
}

// 1. Two overlapping requests. Timeline (ms):
//    A: begin 0 · get · get at ~20 (B is running) · get at ~60 (B has ended) · end
//    B:           begin 10 · get · get at ~30 · end
$container = new ScopedContainer();
$container->markRequestScoped(RequestDb::class);
$seen = ['A' => [], 'B' => []];
$results = concurrently(
    function () use ($container, &$seen): void {
        handleRequest($container, function () use ($container, &$seen): void {
            $seen['A'][] = $container->get(RequestDb::class);
            ms(15);
            $seen['A'][] = $container->get(RequestDb::class); // B has begun its request by now
            ms(40);
            $seen['A'][] = $container->get(RequestDb::class); // B has ended its request by now
        });
    },
    function () use ($container, &$seen): void {
        ms(10);
        handleRequest($container, function () use ($container, &$seen): void {
            $seen['B'][] = $container->get(RequestDb::class);
            ms(15);
            $seen['B'][] = $container->get(RequestDb::class);
        });
    },
);
check('Both overlapping requests complete', $results === ['ok', 'ok'], json_encode($results));
check('Request A keeps one instance for its whole lifetime, across B beginning and ending',
    count($seen['A']) === 3 && allSame($seen['A']));
check('Request B keeps one instance for its whole lifetime', count($seen['B']) === 2 && allSame($seen['B']));
check('Overlapping requests get separate instances',
    isset($seen['A'][0], $seen['B'][0]) && $seen['A'][0] !== $seen['B'][0]);

// 2. Many interleaved requests: each keeps one instance, and no two share one.
$container = new ScopedContainer();
$container->markRequestScoped(RequestDb::class);
$perRequest = [];
$tasks = [];
for ($request = 0; $request < 12; $request++) {
    $tasks[] = function () use ($container, $request, &$perRequest): void {
        ms(1 + $request % 4);
        handleRequest($container, function () use ($container, $request, &$perRequest): void {
            for ($step = 0; $step < 4; $step++) {
                $perRequest[$request][] = $container->get(RequestDb::class);
                ms(1 + ($request * 7 + $step * 3) % 6);
            }
        });
    };
}
$results = concurrently(...$tasks);
$firsts = array_map(static fn (array $instances): int => spl_object_id($instances[0]), $perRequest);
check('Twelve interleaved requests all complete', count(array_filter($results, static fn ($r) => $r === 'ok')) === 12,
    json_encode($results));
check('Each interleaved request keeps one instance throughout',
    count($perRequest) === 12 && array_filter($perRequest, static fn (array $instances) => !allSame($instances)) === []);
check('No two interleaved requests share an instance', count(array_unique($firsts)) === 12);

// 3. Coroutines started inside a request share the request's instance, including a grandchild,
//    and a child racing its parent for the first resolution gets the same instance.
$container = new ScopedContainer();
$container->markRequestScoped(RequestDb::class);
$found = ['A' => [], 'B' => []];
$results = concurrently(
    function () use ($container, &$found): void {
        handleRequest($container, function () use ($container, &$found): void {
            $raced = new Channel(1);
            go(function () use ($container, $raced): void {
                $raced->push($container->get(RequestDb::class)); // resolves while the parent does
            });
            $found['A']['parent'] = $container->get(RequestDb::class);
            $found['A']['racing child'] = $raced->pop();
            ms(5);
            $found['A']['child'] = inChild(fn () => $container->get(RequestDb::class));
            $found['A']['grandchild'] = inChild(fn () => inChild(fn () => $container->get(RequestDb::class)));
        });
    },
    function () use ($container, &$found): void {
        handleRequest($container, function () use ($container, &$found): void {
            $found['B']['parent'] = $container->get(RequestDb::class);
            ms(5);
            $found['B']['child'] = inChild(fn () => $container->get(RequestDb::class));
        });
    },
);
check('Requests with child coroutines complete', $results === ['ok', 'ok'], json_encode($results));
check('A child coroutine racing its request for the first resolution shares one instance',
    count($found['A']) === 4 && allSame([$found['A']['parent'], $found['A']['racing child']]));
check("Child and grandchild coroutines use their request's instance", count($found['A']) === 4 && allSame($found['A']));
check("Another request's child coroutine uses that request's instance",
    count($found['B']) === 2 && allSame($found['B']) && $found['B']['parent'] !== $found['A']['parent']);

// 4. A coroutine that outlives its request, and one started outside any request, never see an
//    active request's instance; they get fresh instances that are not cached.
$container = new ScopedContainer();
$container->markRequestScoped(RequestDb::class);
$late = [];
$results = concurrently(
    function () use ($container, &$late): void {
        handleRequest($container, function () use ($container, &$late): void {
            $late['ended request'] = $container->get(RequestDb::class);
            go(function () use ($container, &$late): void {
                ms(20); // its request has ended by now, and request C is running
                $late['outlived its request'] = $container->get(RequestDb::class);
            });
        });
    },
    function () use ($container, &$late): void {
        ms(10);
        handleRequest($container, function () use ($container, &$late): void {
            $late['request C'] = $container->get(RequestDb::class);
            ms(30);
            $late['request C again'] = $container->get(RequestDb::class);
        });
    },
    function () use ($container, &$late): void {
        ms(20); // outside any request (a timer, worker start), while request C is running
        $late['no request'] = $container->get(RequestDb::class);
        $late['no request again'] = $container->get(RequestDb::class);
    },
);
check('Late and request-less coroutines complete', $results === ['ok', 'ok', 'ok'], json_encode($results));
check('A coroutine that outlives its request gets a fresh instance, not another request\'s',
    isset($late['outlived its request'], $late['request C'])
    && $late['outlived its request'] !== $late['request C']
    && $late['outlived its request'] !== $late['ended request']);
check('A coroutine outside any request does not get the active request\'s instance',
    isset($late['no request'], $late['request C']) && $late['no request'] !== $late['request C']);
check('A coroutine outside any request does not cache request-scoped entries',
    isset($late['no request'], $late['no request again']) && $late['no request'] !== $late['no request again']);
check('The running request keeps its instance meanwhile',
    isset($late['request C'], $late['request C again']) && $late['request C'] === $late['request C again']);

// 5. Ending a request releases its instances at once, while its coroutine is still running.
$container = new ScopedContainer();
$container->markRequestScoped(RequestDb::class);
$released = null;
concurrently(function () use ($container, &$released): void {
    $weak = null;
    handleRequest($container, function () use ($container, &$weak): void {
        $weak = WeakReference::create($container->get(RequestDb::class));
    });
    $released = $weak instanceof WeakReference && $weak->get() === null;
});
check('Ending a request releases its request-scoped instances', $released === true);

echo PHP_EOL . "$pass passed, $fail failed" . PHP_EOL;
exit($fail === 0 ? 0 : 1);
