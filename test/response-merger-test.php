<?php

declare(strict_types=1);

/**
 * OpenSwoole response bridge — host-only cookies must not drop CORS/body.
 *
 * Run: php test/response-merger-test.php
 */

$autoloaders = [
    __DIR__ . '/../vendor/autoload.php',
    dirname(__DIR__, 3) . '/nx_identity_api/vendor/autoload.php',
    dirname(__DIR__, 3) . '/nx_api/vendor/autoload.php',
    dirname(__DIR__, 3) . '/nx_suite_api/vendor/autoload.php',
];

$loaded = false;
foreach ($autoloaders as $autoloader) {
    if (is_file($autoloader)) {
        require $autoloader;
        $loaded = true;
        break;
    }
}

if (!$loaded) {
    fwrite(STDERR, "No autoloader found; run `composer install` in spatial-core.\n");
    exit(2);
}

require_once __DIR__ . '/../src/swoole/Bridge/ResponseMerger.php';

use Dflydev\FigCookies\Modifier\SameSite;
use Dflydev\FigCookies\SetCookie;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Spatial\Swoole\Bridge\ResponseMerger;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL  {$msg}\n");
        exit(1);
    }
    echo "ok    {$msg}\n";
}

final class FakeSwooleResponse
{
    /** @var list<array{0: string, 1: mixed}> */
    public array $calls = [];
    public bool $throwOnCookie = false;

    public function status(int $statusCode, string $reason = ''): bool
    {
        $this->calls[] = ['status', $statusCode];
        return true;
    }

    public function header(string $key, string $value, bool $format = true): bool
    {
        $this->calls[] = ['header', [$key, $value]];
        return true;
    }

    public function cookie(
        string $key,
        string $value = '',
        int $expire = 0,
        string $path = '',
        string $domain = '',
        bool $secure = false,
        bool $httpOnly = false,
        string $sameSite = '',
        string $priority = ''
    ): bool {
        if ($this->throwOnCookie) {
            throw new TypeError('cookie(): Argument #5 ($domain) must be of type string, null given');
        }

        $this->calls[] = ['cookie', [$key, $value, $expire, $path, $domain, $secure, $httpOnly, $sameSite]];
        return true;
    }

    public function write(string $data): bool
    {
        $this->calls[] = ['write', $data];
        return true;
    }
}

function mergeInto(ResponseMerger $merger, PsrResponse $psr, FakeSwooleResponse $swoole): void
{
    $method = new ReflectionMethod($merger, 'mergeInto');
    $method->invoke($merger, $psr, $swoole);
}

function callNames(FakeSwooleResponse $swoole): array
{
    return array_column($swoole->calls, 0);
}

echo "== cookieArguments ==\n";

$hostOnly = SetCookie::create('aiira_refresh_connect', 'token-value')
    ->withPath('/identity-api/account/token')
    ->withHttpOnly(true)
    ->withSameSite(SameSite::strict());

$hostArgs = ResponseMerger::cookieArguments($hostOnly);
assertTrue($hostArgs[0] === 'aiira_refresh_connect', 'name is forwarded');
assertTrue($hostArgs[1] === 'token-value', 'value is forwarded');
assertTrue($hostArgs[3] === '/identity-api/account/token', 'explicit path is forwarded');
assertTrue($hostArgs[4] === '', 'null domain becomes empty string (host-only)');
assertTrue($hostArgs[5] === false, 'secure defaults false');
assertTrue($hostArgs[6] === true, 'httponly is forwarded');
assertTrue($hostArgs[7] === 'Strict', 'SameSite=Strict is stripped to Strict');

$nullPath = SetCookie::create('session', 'abc');
$nullArgs = ResponseMerger::cookieArguments($nullPath);
assertTrue($nullArgs[1] === 'abc', 'value present');
assertTrue($nullArgs[3] === '/', 'null path becomes /');
assertTrue($nullArgs[4] === '', 'null domain becomes empty string');
assertTrue($nullArgs[7] === '', 'missing SameSite becomes empty string');

$nullValue = SetCookie::create('cleared');
$clearedArgs = ResponseMerger::cookieArguments($nullValue);
assertTrue($clearedArgs[1] === '', 'null value becomes empty string');

$none = SetCookie::create('cross', 'v')
    ->withPath('/')
    ->withDomain('example.com')
    ->withSecure(true)
    ->withSameSite(SameSite::none());
$noneArgs = ResponseMerger::cookieArguments($none);
assertTrue($noneArgs[4] === 'example.com', 'explicit domain is forwarded');
assertTrue($noneArgs[5] === true, 'secure is forwarded');
assertTrue($noneArgs[7] === 'None', 'SameSite=None is stripped to None');

$lax = SetCookie::create('lax', 'v')->withSameSite(SameSite::lax());
assertTrue(ResponseMerger::cookieArguments($lax)[7] === 'Lax', 'SameSite=Lax is stripped to Lax');

echo "\n== merge order: status → CORS headers → cookies → body ==\n";

$psr = new PsrResponse(
    200,
    [
        'Access-Control-Allow-Origin' => 'http://localhost:3200',
        'Content-Type' => 'application/json',
        'Set-Cookie' => (string) $hostOnly,
    ],
    '{"ok":true}'
);

$swoole = new FakeSwooleResponse();
mergeInto(new ResponseMerger(), $psr, $swoole);

$names = callNames($swoole);
assertTrue($names[0] === 'status', 'status is copied first');
assertTrue($swoole->calls[0][1] === 200, 'status code is 200');

$headerIndex = array_search('header', $names, true);
$cookieIndex = array_search('cookie', $names, true);
$writeIndex = array_search('write', $names, true);
assertTrue($headerIndex !== false && $cookieIndex !== false && $writeIndex !== false, 'header, cookie, and body are all copied');
assertTrue($headerIndex < $cookieIndex, 'CORS headers are copied before cookies');
assertTrue($cookieIndex < $writeIndex, 'cookies are copied before body');

$headerNames = [];
foreach ($swoole->calls as $call) {
    if ($call[0] === 'header') {
        $headerNames[] = strtolower($call[1][0]);
    }
}
assertTrue(in_array('access-control-allow-origin', $headerNames, true), 'Access-Control-Allow-Origin is copied');
assertTrue(!in_array('set-cookie', $headerNames, true), 'Set-Cookie is not copied as a raw header');

$cookieCall = null;
foreach ($swoole->calls as $call) {
    if ($call[0] === 'cookie') {
        $cookieCall = $call[1];
        break;
    }
}
assertTrue(is_array($cookieCall), 'cookie() was invoked');
assertTrue($cookieCall[4] === '', 'cookie domain is empty string, not null');
assertTrue($cookieCall[7] === 'Strict', 'cookie SameSite is forwarded');
assertTrue($swoole->calls[$writeIndex][1] === '{"ok":true}', 'JSON body is copied');

echo "\n== cookie() TypeError cannot swallow CORS or body ==\n";

$failing = new FakeSwooleResponse();
$failing->throwOnCookie = true;
mergeInto(new ResponseMerger(), $psr, $failing);

$failNames = callNames($failing);
assertTrue($failNames[0] === 'status', 'status still copied when cookie() throws');
assertTrue(in_array('header', $failNames, true), 'CORS headers still copied when cookie() throws');
assertTrue(!in_array('cookie', $failNames, true), 'failed cookie() is not recorded');
assertTrue(in_array('write', $failNames, true), 'JSON body still copied when cookie() throws');
assertTrue(end($failing->calls)[0] === 'write', 'body is copied after the cookie failure');
assertTrue(end($failing->calls)[1] === '{"ok":true}', 'JSON body is intact after cookie failure');

echo "\nAll response merger checks passed.\n";
