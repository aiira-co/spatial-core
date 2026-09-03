<?php

declare(strict_types=1);

namespace Spatial\Router;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionException;
use ReflectionParameter;
use Spatial\Common\Helper\Caster;
use Spatial\Core\Attributes\Injectable;
use Spatial\Core\Interfaces\RouteModuleInterface;
use Spatial\Core\Security\AuthenticationGuardInterface;
use Spatial\Core\Security\AuthorizationContext;
use Spatial\Core\Security\AuthorizationPolicyInterface;
use Spatial\Core\Security\Principal;
use Spatial\Router\Interfaces\IsAuthorizeInterface;
use Spatial\Router\Trait\SecurityTrait;
class RouterModule implements RouteModuleInterface
{
    use SecurityTrait;

    private ActiveRouteBuilder $_routes;
    private RouteBuilder $_routeMap;
    private string $_contentType = 'application/json';
    private object $defaults;

    private array $diServices = [];

    private ServerRequestInterface $request;
    private Container $container;



    public function setContainer(Container $diContainer): void
    {
        $this->container = $diContainer;
    }

    /**
     * @param string $body
     * @param int $statusCode
     * @return ResponseInterface
     * @throws JsonException
     */
    public function quickResponse(
        string $body,
        int $statusCode,
        ServerRequestInterface $request
    ): ResponseInterface {
        $this->request = $request;


        //        handling options
        if (strtolower($request->getMethod()) === 'options') {
            $statusCode = 200;
            $body = 'Accept Request';
        }

        $payload = json_encode(['status' => $statusCode, 'success' => $statusCode === 200, 'message' => $body], JSON_THROW_ON_ERROR);

        $response = new \GuzzleHttp\Psr7\Response($statusCode);
        $response->getBody()->write($payload);
        $response = $this->setCors($response);

        return $response->withHeader('Content-Type', $this->_contentType);
    }

    /**
     * @param array $route
     * @param object $defaults
     * @return ResponseInterface
     * @throws ReflectionException
     * @throws \Exception
     */
    public function getControllerMethod(
        array $route,
        object $defaults,
        ServerRequestInterface $request
    ): ResponseInterface {
        $this->defaults = $defaults;
        $this->request = $request;

        //        set activated route
//        $_REQUEST = $request->get;
//        print_r($request->getUri()->getQuery());
//        ActivatedRoute::setParams($request->getQueryParams());

        $authorization = $route['authorization'] ?? [];
        $allowAnonymous = (bool) ($authorization['allowAnonymous'] ?? false);

        if (!$allowAnonymous) {
            $authenticatedRequest = $this->authenticateRequest($route['authGuard'] ?? [], $request);
            if ($authenticatedRequest === null) {
                return $this->quickResponse('Unauthorized', 401, $request);
            }

            $request = $authenticatedRequest;
            $this->request = $request;

            if ($this->hasAuthorizationRequirements($authorization)) {
                $principal = Principal::fromRequest($request);
                if ($principal === null) {
                    return $this->quickResponse('Unauthorized', 401, $request);
                }

                if (!$this->meetsAuthorizationRequirements($authorization, $principal, $request, $route)) {
                    return $this->quickResponse('Forbidden', 403, $request);
                }
            }
        }
        //     check constructor for DI later
        try {
            $reflectionMethod = new \ReflectionMethod($route['controller'], $route['action']);
            $reflectionParams = $reflectionMethod->getParameters();
            $routeParamsMap = [];

            foreach ($route['params'] as $p) {
                $name = is_array($p['param']) ? $p['param']['name'] : $p['param']->getName();
                $routeParamsMap[$name] = $p['bindingSource'];
            }

            $args = [];

            foreach ($reflectionParams as $param) {
                $bindingSource = $routeParamsMap[$param->getName()] ?? 'FromRoute';
                $value = $this->getBindSourceValue($bindingSource, $param);

                if ($value === null && !$param->isOptional()) {
                    throw new \Exception(
                        'Argument $' . $param->getName(
                        ) . ' in ' . $route['controller'] . '->' . $route['action'] . '() is required'
                    );
                }
                $args[] = $value;
            }


            // Fresh controller per request so #[Injectable('request')] deps are not
            // captured on a worker-long singleton controller instance.
            $controller = $this->container->make($route['controller']);
            $controller($request); // __invoke
            $controllerResponse = $controller->{$route['action']}(...$args);
            $response = $this->setCors($controllerResponse);

            return $response->hasHeader('Content-Type') ? $response :
                $response->withHeader(
                    'Content-Type',
                    $this->_contentType
                );

        } catch (DependencyException $e) {
            throw new DependencyException('Controller DI Error ' . $e->getMessage());
        } catch (NotFoundException $e) {
            throw new NotFoundException('Controller ' . $route['controller'] . 'Not Found ' . $e->getMessage());
        } catch (\TypeError $e) {
            throw new \Exception('Response Type Error ' . json_encode($controllerResponse ?? []) . ' ' . $e->getMessage());
        } catch (\Exception $e) {
            return $this->quickResponse($e->getMessage(), 500, $this->request);
        }


    }

    /**
     * @param \Psr\Http\Message\ResponseInterface $response
     * @return \Psr\Http\Message\ResponseInterface
     */
    private function setCors(ResponseInterface $response): ResponseInterface
    {
        if ($this->request->hasHeader('origin')) {
            $origin = $this->request->getHeader('origin')[0];
        } elseif ($this->request->hasHeader('referer')) {
            $origin = $this->request->getHeader('referer')[0];
        } else {
            $origin = $_SERVER['REMOTE_ADDR'] ?? '*';
        }
        $parsedOrigin = [];

        if ($origin !== '*') {
            $parsedOrigin = parse_url($origin);
            $origin = $parsedOrigin['scheme'] . '://' . $parsedOrigin['host'];
        }


        if (isset($parsedOrigin['port']) && $parsedOrigin['port'] !== null) {
            $origin .= ':' . $parsedOrigin['port'];
        }

        $res = $response;
        //        print_r('origin is ' . $origin);
//
//        print_r('request method is ' . $this->request->getMethod());
//        Check If Origin is Allowed
        if (in_array($origin, AppConfig['header']['allowed_domains'], true)) {
            //            print_r('allow origin');
//            header('Access-Control-Allow-Origin: ' . $origin);
            $res = $response->withHeader('Access-Control-Allow-Origin', $origin);
        }

        return $res
            ->withAddedHeader('Access-Control-Allow-Headers', AppConfig['header']['allowed_headers'])
            ->withHeader('Access-Control-Allow-Methods', AppConfig['header']['allowed_methods'])
            ->withHeader(
                'Access-Control-Allow-Credentials',
                AppConfig['header']['allow_credentials']
            ) // link to framework settings
            ->withHeader(
                'Access-Control-Max-Age',
                AppConfig['header']['max_cache_age']
            ); // link to framework settings;
    }

    /**
     * Retrieves the value for a parameter based on its binding source.
     *
     * @param string $bindingSource
     * @param ReflectionParameter $paramName
     * @return mixed
     */
    private function getBindSourceValue(
        string $bindingSource,
        ReflectionParameter $paramName
    ): mixed {
        return match ($bindingSource) {
            'FromBody' => $this->getFromBody($paramName),
            'FromForm' => $this->getFromForm($paramName),
            'FromHeader' => $this->getFromHeader($paramName),
            'FromQuery' => $this->getFromQuery($paramName),
            'FromRoute' => $this->getFromRoute($paramName),
            'FromServices' => $this->getFromServices($paramName),
            default => $this->getDefault($paramName)
        };
    }

    /**
     * Handles 'FromBody' binding.
     */
    private function getFromBody(ReflectionParameter $paramName): mixed
    {
        $body = (string) $this->request->getBody();
        return class_exists($paramName->getType()?->getName())
            ? Caster::castToObject($paramName->getType()->getName(), $body)
            : $body;
    }

    /**
     * Handles 'FromForm' binding.
     */
    private function getFromForm(ReflectionParameter $paramName): mixed
    {
        return $this->request->getUploadedFiles()[$paramName->getName()] ?? null;
    }

    /**
     * Handles 'FromHeader' binding.
     */
    private function getFromHeader(ReflectionParameter $paramName): mixed
    {
        return $this->request->hasHeader($paramName->getName())
            ? $this->request->getHeaderLine($paramName->getName())
            : null;
    }

    /**
     * Handles 'FromQuery' binding.
     */
    private function getFromQuery(ReflectionParameter $paramName): mixed
    {
        return $this->request->getQueryParams()[$paramName->getName()] ?? null;
    }

    /**
     * Handles 'FromRoute' binding.
     */
    private function getFromRoute(ReflectionParameter $paramName): mixed
    {
        return $this->defaults->{strtolower($paramName->getName())} ?? null;
    }

    /**
     * Handles 'FromServices' binding.
     */
    private function getFromServices(ReflectionParameter $paramName): mixed
    {
        return $this->getServiceFromProvider($paramName);
    }

    /**
     * Handles default case.
     */
    private function getDefault(ReflectionParameter $paramName): mixed
    {
        return $this->defaults->{strtolower($paramName->getName())}
            ?? ($paramName->isDefaultValueAvailable() ? $paramName->getDefaultValue() : null);
    }


    /**
     * @param ReflectionParameter $parameter
     * @return object|null
     */
    private
        function getServiceFromProvider(
        ReflectionParameter $parameter
    ): ?object {
        $serviceName = $parameter->getType();


        if (isset($this->diServices['$serviceName'])) {
            return $this->diServices['$serviceName'];
        }

        if (!class_exists($this->diServices['$serviceName'])) {
            return null;
        }

        $this->diServices['$serviceName'] = new $serviceName;

        return $this->diServices['$serviceName'];
    }

    /**
     * @param $serviceName
     * @return object|null
     */
    private
        function instantiateService(
        $serviceName
    ): ?object {
        //        make sure it has injectable attribute
        $serviceReflection = new \ReflectionClass($serviceName);
        $serviceInjectableAttribute = $serviceReflection->getAttributes(Injectable::class);

        if (count($serviceInjectableAttribute) === 0) {
            return null;
        }

        //        check  for dependencies too
        $constructorParams = $serviceReflection->getConstructor()?->getParameters();
        foreach ($constructorParams as $param) {
            if (!$param->isPromoted()) {
                continue;
            }
            if ($param->getType()->allowsNull()) {
                continue;
            }
            ;
        }

        return null;
    }

    /**
     * @param array $headers
     */
    private
        function setHeaders(
        array $headers
    ): void {
        if (!isset($headers['Content-Type'])) {
            $headers['Content-Type'] = [$this->_contentType];
        }

        foreach ($headers as $header => $values) {
            foreach ($values as $v) {
                header($header . ':' . $v);
            }
        }
    }

    /**
     * Run modern authenticators and legacy boolean guards in their declared order.
     *
     * A modern authenticator contributes the Principal used by role, permission,
     * and policy requirements. Returning null means authentication failed.
     */
    private function authenticateRequest(
        array $guards,
        ServerRequestInterface $request
    ): ?ServerRequestInterface
    {
        $request = $this->attachPrincipalFromValidatedAttributes($request);

        foreach ($guards as $guardReference) {
            $guard = $this->resolveSecurityService($guardReference, 'authentication guard');

            if ($guard instanceof AuthenticationGuardInterface) {
                $result = $guard->authenticate($request);
                if (!$result->authenticated || $result->principal === null) {
                    return null;
                }

                $currentPrincipal = Principal::fromRequest($request);
                if ($currentPrincipal !== null
                    && ($currentPrincipal->subject !== $result->principal->subject
                        || $currentPrincipal->credentialType !== $result->principal->credentialType)) {
                    // Multiple authenticators are cumulative (AND). They must
                    // agree on who/what is calling rather than silently letting
                    // the last guard replace the first guard's identity.
                    return null;
                }

                $request = $request->withAttribute(Principal::REQUEST_ATTRIBUTE, $result->principal);
                continue;
            }

            if ($guard instanceof IsAuthorizeInterface) {
                if (!$guard->isAuthorized($request)) {
                    return null;
                }
                continue;
            }

            throw new \LogicException(
                'Authentication guard ' . $guard::class . ' must implement '
                . AuthenticationGuardInterface::class . ' or ' . IsAuthorizeInterface::class
            );
        }

        return $request;
    }

    /**
     * Compatibility bridge for authentication middleware that already validated
     * a token/session and attached `claims` or `user` to the request.
     */
    private function attachPrincipalFromValidatedAttributes(
        ServerRequestInterface $request
    ): ServerRequestInterface {
        if (Principal::fromRequest($request) !== null) {
            return $request;
        }

        foreach (['claims', 'user'] as $attribute) {
            $claims = $request->getAttribute($attribute);
            if (!is_array($claims) && !is_object($claims)) {
                continue;
            }

            $principal = Principal::fromClaims($claims);
            if ($principal !== null) {
                return $request->withAttribute(Principal::REQUEST_ATTRIBUTE, $principal);
            }
        }

        return $request;
    }

    private function hasAuthorizationRequirements(array $authorization): bool
    {
        return ($authorization['requiredPermissions'] ?? []) !== []
            || ($authorization['anyPermissionGroups'] ?? []) !== []
            || ($authorization['requiredRoles'] ?? []) !== []
            || ($authorization['anyRoleGroups'] ?? []) !== []
            || ($authorization['policies'] ?? []) !== [];
    }

    private function meetsAuthorizationRequirements(
        array $authorization,
        Principal $principal,
        ServerRequestInterface $request,
        array $route
    ): bool {
        foreach ($authorization['requiredPermissions'] ?? [] as $permission) {
            if (!$principal->hasPermission($permission)) {
                return false;
            }
        }

        foreach ($authorization['anyPermissionGroups'] ?? [] as $permissions) {
            if (!$principal->hasAnyPermission($permissions)) {
                return false;
            }
        }

        foreach ($authorization['requiredRoles'] ?? [] as $role) {
            if (!$principal->hasRole($role)) {
                return false;
            }
        }

        foreach ($authorization['anyRoleGroups'] ?? [] as $roles) {
            if (!$principal->hasAnyRole($roles)) {
                return false;
            }
        }

        $context = new AuthorizationContext(
            principal: $principal,
            request: $request,
            route: $route,
            routeParameters: get_object_vars($this->defaults)
        );

        foreach ($authorization['policies'] ?? [] as $policyReference) {
            $policy = $this->resolveSecurityService($policyReference, 'authorization policy');
            if (!$policy instanceof AuthorizationPolicyInterface) {
                throw new \LogicException(
                    'Authorization policy ' . $policy::class . ' must implement '
                    . AuthorizationPolicyInterface::class
                );
            }

            if (!$policy->isAuthorized($context)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Security services are resolved for each request. The container preserves
     * worker singletons and Spatial's ScopedContainer preserves request scope.
     */
    private function resolveSecurityService(object|string $reference, string $kind): object
    {
        if (is_object($reference)) {
            return $reference;
        }

        try {
            return $this->container->get($reference);
        } catch (DependencyException $e) {
            throw new DependencyException(ucfirst($kind) . ' DI error: ' . $e->getMessage());
        } catch (NotFoundException $e) {
            throw new NotFoundException(ucfirst($kind) . " '{$reference}' was not found: " . $e->getMessage());
        }
    }
}
