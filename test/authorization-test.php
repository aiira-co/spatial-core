<?php

declare(strict_types=1);

/**
 * Regression coverage for Spatial's authentication and authorization pipeline.
 *
 * Run: php test/authorization-test.php
 */

$autoloaders = [
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../../nx_api/vendor/autoload.php',
    __DIR__ . '/../../../nx_suite_api/vendor/autoload.php',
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

// Prefer this checkout over any installed spatial/core version.
spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'Spatial\\Core\\' => __DIR__ . '/../src/core/',
        'Spatial\\Router\\' => __DIR__ . '/../src/router/',
        'Spatial\\Common\\' => __DIR__ . '/../src/common/',
    ];

    foreach ($prefixes as $prefix => $directory) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }

        $path = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
}, true, true);

use DI\Container;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Spatial\Common\HttpAttributes\HttpGet;
use Spatial\Core\Attributes\AllowAnonymous;
use Spatial\Core\Attributes\ApiController;
use Spatial\Core\Attributes\ApiModule;
use Spatial\Core\Attributes\Authorize;
use Spatial\Core\Attributes\RequireAnyPermission;
use Spatial\Core\Attributes\RequireAnyRole;
use Spatial\Core\Attributes\RequirePermission;
use Spatial\Core\Attributes\RequirePolicy;
use Spatial\Core\Attributes\RequireRole;
use Spatial\Core\Attributes\Route;
use Spatial\Core\RouteCache;
use Spatial\Core\RouteTableBuilder;
use Spatial\Core\RouteTableRenderer;
use Spatial\Core\ModuleRegistrar;
use Spatial\Core\Security\AuthenticationGuardInterface;
use Spatial\Core\Security\AuthenticationResult;
use Spatial\Core\Security\AuthorizationContext;
use Spatial\Core\Security\AuthorizationMetadataValidator;
use Spatial\Core\Security\AuthorizationPolicyInterface;
use Spatial\Core\Security\PermissionCatalogInterface;
use Spatial\Core\Security\Principal;
use Spatial\Router\Interfaces\IsAuthorizeInterface;
use Spatial\Router\RouterModule;

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL  {$message}\n");
        exit(1);
    }

    echo "ok    {$message}\n";
}

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    assertTrue(
        $expected === $actual,
        $message . ($expected === $actual ? '' : ' (expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true) . ')')
    );
}

final class AuthorizationTestPermissions implements PermissionCatalogInterface
{
    public const READ = 'suite.record.read';
    public const EXPORT = 'suite.record.export';
    public const APPROVE = 'suite.record.approve';
    public const OVERRIDE = 'suite.record.override';

    public static function permissions(): array
    {
        return [self::READ, self::EXPORT, self::APPROVE, self::OVERRIDE];
    }
}

final class AuthorizationTestAuthenticator implements AuthenticationGuardInterface
{
    public function authenticate(ServerRequestInterface $request): AuthenticationResult
    {
        return AuthenticationResult::success(new Principal(
            subject: 'user-123',
            credentialType: 'user',
            application: 'suite',
            roles: ['staff', 'admin'],
            permissions: [
                AuthorizationTestPermissions::READ,
                AuthorizationTestPermissions::EXPORT,
                AuthorizationTestPermissions::OVERRIDE,
            ]
        ));
    }
}

final class AuthorizationTestInsufficientAuthenticator implements AuthenticationGuardInterface
{
    public function authenticate(ServerRequestInterface $request): AuthenticationResult
    {
        return AuthenticationResult::success(new Principal('user-456'));
    }
}

final class AuthorizationTestConflictingAuthenticator implements AuthenticationGuardInterface
{
    public function authenticate(ServerRequestInterface $request): AuthenticationResult
    {
        return AuthenticationResult::success(new Principal('different-user'));
    }
}

final class AuthorizationTestRejectingAuthenticator implements AuthenticationGuardInterface
{
    public function authenticate(ServerRequestInterface $request): AuthenticationResult
    {
        return AuthenticationResult::failure('invalid_credential');
    }
}

final class AuthorizationTestRejectingLegacyGuard implements IsAuthorizeInterface
{
    public function isAuthorized(ServerRequestInterface $request): bool
    {
        return false;
    }
}

final class AuthorizationTestPolicy implements AuthorizationPolicyInterface
{
    public function isAuthorized(AuthorizationContext $context): bool
    {
        return $context->principal->subject === 'user-123';
    }
}

final class AuthorizationTestDenyPolicy implements AuthorizationPolicyInterface
{
    public function isAuthorized(AuthorizationContext $context): bool
    {
        return false;
    }
}

#[ApiController]
#[Route('records')]
#[Authorize(AuthorizationTestAuthenticator::class)]
#[RequirePermission(AuthorizationTestPermissions::READ)]
final class AuthorizationTestController
{
    public static ?Principal $seenPrincipal = null;

    public function __invoke(ServerRequestInterface $request): void
    {
        self::$seenPrincipal = Principal::fromRequest($request);
    }

    #[HttpGet]
    #[RequirePermission(AuthorizationTestPermissions::EXPORT)]
    #[RequireAnyPermission(
        AuthorizationTestPermissions::APPROVE,
        AuthorizationTestPermissions::OVERRIDE
    )]
    #[RequireRole('staff')]
    #[RequireAnyRole('owner', 'admin')]
    #[RequirePolicy(AuthorizationTestPolicy::class)]
    public function index(): ResponseInterface
    {
        return new Response(200);
    }

    #[HttpGet('public')]
    #[AllowAnonymous]
    public function publicEndpoint(): ResponseInterface
    {
        return new Response(200);
    }
}

if (!defined('AppConfig')) {
    define('AppConfig', [
        'header' => [
            'allowed_domains' => ['*'],
            'allowed_headers' => ['Content-Type', 'Authorization'],
            'allowed_methods' => ['GET'],
            'allow_credentials' => 'true',
            'max_cache_age' => '600',
        ],
    ]);
}

echo "== authorization metadata ==\n";

$emptyAuthorizeRejected = false;
try {
    new Authorize();
} catch (InvalidArgumentException) {
    $emptyAuthorizeRejected = true;
}
assertTrue($emptyAuthorizeRejected, 'Authorize without a guard fails closed');

$commaPermissionRejected = false;
try {
    new RequirePermission('suite.record.read,suite.record.export');
} catch (InvalidArgumentException) {
    $commaPermissionRejected = true;
}
assertTrue($commaPermissionRejected, 'comma-separated permission strings are rejected');

$builder = new RouteTableBuilder();
$routes = $builder->build([
    'root' => [
        AuthorizationTestController::class => new ReflectionClass(AuthorizationTestController::class),
    ],
]);

$indexRoute = array_values(array_filter(
    $routes,
    static fn(array $route): bool => $route['action'] === 'index'
))[0];
$publicRoute = array_values(array_filter(
    $routes,
    static fn(array $route): bool => $route['action'] === 'publicEndpoint'
))[0];

$metadata = $indexRoute['authorization'];
assertSameValue(
    [AuthorizationTestPermissions::READ, AuthorizationTestPermissions::EXPORT],
    $metadata['requiredPermissions'],
    'controller and action permissions are cumulative (AND)'
);
assertSameValue(
    [[AuthorizationTestPermissions::APPROVE, AuthorizationTestPermissions::OVERRIDE]],
    $metadata['anyPermissionGroups'],
    'permission alternatives remain an explicit OR group'
);
assertSameValue(['staff'], $metadata['requiredRoles'], 'required roles are compiled');
assertSameValue([['owner', 'admin']], $metadata['anyRoleGroups'], 'role alternatives are compiled');
assertSameValue([AuthorizationTestPolicy::class], $metadata['policies'], 'policies are compiled');
assertTrue($publicRoute['authorization']['allowAnonymous'], 'AllowAnonymous overrides class security');

$renderedRoutes = (new RouteTableRenderer())->render($routes);
assertTrue(
    str_contains($renderedRoutes, AuthorizationTestPermissions::READ)
        && str_contains($renderedRoutes, '&quot;access&quot;:&quot;anonymous&quot;'),
    'API documentation exposes permission and anonymous route metadata'
);

$validator = new AuthorizationMetadataValidator();
$validator->validate($routes, ['root' => AuthorizationTestPermissions::class]);
assertTrue(true, 'declared permissions exist in the module catalogue');

$registrar = new ModuleRegistrar(new Container());
$registrar->registerModule('root', new ApiModule(
    imports: [],
    declarations: [],
    permissionCatalog: AuthorizationTestPermissions::class
));
assertSameValue(
    ['root' => AuthorizationTestPermissions::class],
    $registrar->getPermissionCatalogs(),
    'ApiModule registers its permission catalogue'
);

$unknownPermissionRoutes = $routes;
$unknownPermissionRoutes[0]['authorization']['requiredPermissions'][] = 'suite.record.missing';
$unknownRejected = false;
try {
    $validator->validate($unknownPermissionRoutes, ['root' => AuthorizationTestPermissions::class]);
} catch (RuntimeException $exception) {
    $unknownRejected = str_contains($exception->getMessage(), 'suite.record.missing');
}
assertTrue($unknownRejected, 'unknown route permissions fail startup validation');

$missingCatalogRejected = false;
try {
    $validator->validate($routes, []);
} catch (RuntimeException $exception) {
    $missingCatalogRejected = str_contains($exception->getMessage(), 'no permission catalogue');
}
assertTrue($missingCatalogRejected, 'permission attributes require a module catalogue');

$cacheDirectory = sys_get_temp_dir() . '/spatial-authorization-cache-' . getmypid();
if (!is_dir($cacheDirectory)) {
    mkdir($cacheDirectory, 0700, true);
}
$cacheFile = $cacheDirectory . '/routes.cache.php';
file_put_contents($cacheFile, "<?php return ['timestamp' => 1, 'routes' => []];\n");
$routeCache = new RouteCache($cacheDirectory, true);
assertSameValue(null, $routeCache->getCached(), 'legacy route cache is invalidated after metadata change');
assertTrue($routeCache->cache($routes), 'authorization metadata can be cached');
assertSameValue(
    $metadata,
    array_values(array_filter(
        $routeCache->getCached() ?? [],
        static fn(array $route): bool => $route['action'] === 'index'
    ))[0]['authorization'] ?? null,
    'authorization metadata survives route cache serialization'
);
$routeCache->clear();
rmdir($cacheDirectory);

echo "\n== request authorization ==\n";

$container = new Container();

$invoke = static function (
    array $route,
    ?ServerRequestInterface $request = null
) use ($container): ResponseInterface {
    $router = new RouterModule();
    $router->setContainer($container);

    return $router->getControllerMethod(
        $route,
        new stdClass(),
        $request ?? new ServerRequest('GET', $route['route'])
    );
};

$allowed = $invoke($indexRoute);
assertSameValue(200, $allowed->getStatusCode(), 'valid principal passes all requirements');
assertSameValue('user-123', AuthorizationTestController::$seenPrincipal?->subject, 'principal reaches controller');

$noPrincipalRoute = $indexRoute;
$noPrincipalRoute['authGuard'] = [];
$noPrincipal = $invoke($noPrincipalRoute);
assertSameValue(401, $noPrincipal->getStatusCode(), 'requirements without a principal return 401');

$claimsRoute = $indexRoute;
$claimsRoute['authGuard'] = [];
$claimsRoute['authorization']['requiredPermissions'] = [AuthorizationTestPermissions::READ];
$claimsRoute['authorization']['anyPermissionGroups'] = [];
$claimsRoute['authorization']['requiredRoles'] = ['staff'];
$claimsRoute['authorization']['anyRoleGroups'] = [];
$claimsRoute['authorization']['policies'] = [];
$claimsRequest = (new ServerRequest('GET', $claimsRoute['route']))->withAttribute('claims', (object) [
    'userId' => 'legacy-user',
    'appClaim' => 'suite',
    'roles' => ['staff'],
    'permissions' => [AuthorizationTestPermissions::READ],
]);
$claimsAllowed = $invoke($claimsRoute, $claimsRequest);
assertSameValue(200, $claimsAllowed->getStatusCode(), 'validated legacy claims are normalized once');

$scopeOnlyRequest = (new ServerRequest('GET', $claimsRoute['route']))->withAttribute('claims', (object) [
    'userId' => 'legacy-user',
    'roles' => ['staff'],
    'scopes' => [AuthorizationTestPermissions::READ],
]);
$scopeOnlyDenied = $invoke($claimsRoute, $scopeOnlyRequest);
assertSameValue(403, $scopeOnlyDenied->getStatusCode(), 'OAuth scopes are not treated as permissions');

$forbiddenRoute = $indexRoute;
$forbiddenRoute['authGuard'] = [AuthorizationTestInsufficientAuthenticator::class];
$forbidden = $invoke($forbiddenRoute);
assertSameValue(403, $forbidden->getStatusCode(), 'authenticated principal lacking access returns 403');

$authenticationFailedRoute = $indexRoute;
$authenticationFailedRoute['authGuard'] = [AuthorizationTestRejectingAuthenticator::class];
$authenticationFailed = $invoke($authenticationFailedRoute);
assertSameValue(401, $authenticationFailed->getStatusCode(), 'modern authenticator rejection returns 401');

$conflictingAuthenticatorsRoute = $indexRoute;
$conflictingAuthenticatorsRoute['authGuard'] = [
    AuthorizationTestAuthenticator::class,
    AuthorizationTestConflictingAuthenticator::class,
];
$conflictingAuthenticatorsRoute['authorization'] = [];
$conflictingAuthenticators = $invoke($conflictingAuthenticatorsRoute);
assertSameValue(401, $conflictingAuthenticators->getStatusCode(), 'multiple authenticators must agree on the principal');

$policyDeniedRoute = $indexRoute;
$policyDeniedRoute['authorization']['requiredPermissions'] = [];
$policyDeniedRoute['authorization']['anyPermissionGroups'] = [];
$policyDeniedRoute['authorization']['requiredRoles'] = [];
$policyDeniedRoute['authorization']['anyRoleGroups'] = [];
$policyDeniedRoute['authorization']['policies'] = [AuthorizationTestDenyPolicy::class];
$policyDenied = $invoke($policyDeniedRoute);
assertSameValue(403, $policyDenied->getStatusCode(), 'contextual policy denial returns 403');

$legacyDeniedRoute = $indexRoute;
$legacyDeniedRoute['authGuard'] = [AuthorizationTestRejectingLegacyGuard::class];
$legacyDeniedRoute['authorization'] = [];
$legacyDenied = $invoke($legacyDeniedRoute);
assertSameValue(401, $legacyDenied->getStatusCode(), 'legacy boolean guards remain supported');

$anonymous = $invoke($publicRoute);
assertSameValue(200, $anonymous->getStatusCode(), 'AllowAnonymous bypasses inherited guard and requirements');

echo "\nAll authorization checks passed.\n";
