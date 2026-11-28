<?php

declare(strict_types=1);

namespace Spatial\Core\DI;

use ArrayObject;
use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use OpenSwoole\Coroutine;
use OpenSwoole\Coroutine\Channel;

/**
 * PHP-DI container that honours #[Injectable('request')] (and 'any').
 *
 * Root/platform providers stay worker singletons via parent::get().
 * Request-scoped providers are created with make() and cached only for the
 * current request (beginRequest / endRequest), which is required under Swoole.
 *
 * Each request keeps its own scope. Under OpenSwoole, concurrent requests in a worker are
 * separate coroutines, so the scope lives in the context of the coroutine that called
 * beginRequest(). A coroutine started inside a request (go()) uses the scope of the nearest
 * ancestor that has one, found through Coroutine::getPcid(). The chain stops at an ancestor
 * that has already exited, so a coroutine that outlives its request, or whose parent has
 * exited, gets fresh instances, never another request's. Outside coroutines (CLI, boot,
 * non-coroutine servers) there is a single process-wide scope, which coroutines that have no
 * request of their own also use.
 *
 * Resolution is serialised per worker. PHP-DI tracks the entries it is resolving in one
 * container-wide list, so when a constructor or factory yields (any hooked file or network
 * call under OpenSwoole's HOOK_ALL), a second coroutine resolving the same class would hit
 * that list and fail with a false "Circular dependency detected" error. Already-resolved
 * singletons skip the lock, and nested resolution in the owning coroutine passes through.
 * A constructor must not wait on a child coroutine that resolves from this container.
 */
final class ScopedContainer extends Container
{
    /** Prefix of the coroutine-context key holding this container's request scope. */
    private const SCOPE_KEY = 'spatial.di.request-scope.';

    /** A one-slot channel used as the worker's resolution lock (created on first use in a coroutine). */
    private ?Channel $resolving = null;

    /** The coroutine holding the resolution lock, or -1. */
    private int $resolvingCoroutine = -1;

    /** @var array<string, true> */
    private array $requestScoped = [];

    /**
     * The request scope used outside coroutines, or null when no request is open there.
     * @var ArrayObject<string, mixed>|null
     */
    private ?ArrayObject $processScope = null;

    public function markRequestScoped(string $id): void
    {
        $this->requestScoped[$id] = true;
    }

    public function isRequestScoped(string $id): bool
    {
        return isset($this->requestScoped[$id]);
    }

    /** Opens a fresh request scope for the current coroutine (or the process, outside coroutines). */
    public function beginRequest(): void
    {
        $context = self::currentCoroutineContext();
        if ($context === null) {
            $this->processScope = new ArrayObject();
            return;
        }
        $context[$this->scopeKey()] = new ArrayObject();
    }

    /** Closes the current coroutine's request scope (or the process scope, outside coroutines). */
    public function endRequest(): void
    {
        $context = self::currentCoroutineContext();
        if ($context === null) {
            $this->processScope = null;
            return;
        }
        unset($context[$this->scopeKey()]);
    }

    public function get(string $id): mixed
    {
        if (! isset($this->requestScoped[$id])) {
            if (array_key_exists($id, $this->resolvedEntries)) {
                return $this->resolvedEntries[$id];
            }
            return $this->exclusive(fn (): mixed => parent::get($id));
        }

        $scope = $this->requestScope();
        if ($scope === null) {
            // Boot / CLI, or a coroutine outside any request: do not cache.
            return $this->make($id);
        }
        if (isset($scope[$id])) {
            return $scope[$id];
        }

        // Check again under the lock so a request and its child coroutines share one instance.
        return $this->exclusive(fn (): mixed => $scope[$id] ??= parent::make($id));
    }

    /**
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function make(string $name, array $parameters = []): mixed
    {
        return $this->exclusive(fn (): mixed => parent::make($name, $parameters));
    }

    /**
     * The request scope for the current coroutine: its own, else the nearest live ancestor's,
     * else the process scope.
     *
     * @return ArrayObject<string, mixed>|null
     */
    private function requestScope(): ?ArrayObject
    {
        if (class_exists(Coroutine::class, false)) {
            $key = $this->scopeKey();
            // getPcid() is -1 for a top-level coroutine and false once that coroutine has exited.
            for ($cid = Coroutine::getCid(); is_int($cid) && $cid > 0; $cid = Coroutine::getPcid($cid)) {
                $scope = Coroutine::getContext($cid)[$key] ?? null;
                if ($scope instanceof ArrayObject) {
                    return $scope;
                }
            }
        }

        return $this->processScope;
    }

    private function scopeKey(): string
    {
        return self::SCOPE_KEY . spl_object_id($this);
    }

    /** The current coroutine's context, or null outside a coroutine. */
    private static function currentCoroutineContext(): ?ArrayObject
    {
        if (! class_exists(Coroutine::class, false) || Coroutine::getCid() < 0) {
            return null;
        }

        return Coroutine::getContext();
    }

    /**
     * Runs one resolution at a time per worker. Outside a coroutine (boot, CLI) and for nested
     * resolution inside the coroutine that holds the lock, it runs directly.
     */
    private function exclusive(callable $resolve): mixed
    {
        $coroutine = class_exists(Coroutine::class, false) ? Coroutine::getCid() : -1;
        if ($coroutine < 0 || $this->resolvingCoroutine === $coroutine) {
            return $resolve();
        }

        $this->resolving ??= new Channel(1);
        $this->resolving->push(true);
        $this->resolvingCoroutine = $coroutine;
        try {
            return $resolve();
        } finally {
            $this->resolvingCoroutine = -1;
            $this->resolving->pop();
        }
    }
}
