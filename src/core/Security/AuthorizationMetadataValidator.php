<?php

declare(strict_types=1);

namespace Spatial\Core\Security;

use RuntimeException;

/**
 * Verifies that every permission declared on a route exists in its module catalogue.
 */
final class AuthorizationMetadataValidator
{
    /**
     * @param list<array<string, mixed>> $routes
     * @param array<string, class-string<PermissionCatalogInterface>> $catalogsByModule
     */
    public function validate(array $routes, array $catalogsByModule): void
    {
        $catalogs = [];

        foreach ($routes as $route) {
            $permissions = $this->routePermissions($route);
            if ($permissions === []) {
                continue;
            }

            $module = (string) ($route['module'] ?? 'root');
            $description = $this->describeRoute($route);
            $catalogClass = $catalogsByModule[$module] ?? null;

            if ($catalogClass === null) {
                throw new RuntimeException(
                    "{$description} declares permissions, but module '{$module}' has no permission catalogue."
                );
            }

            $catalogs[$catalogClass] ??= $this->loadCatalog($catalogClass);

            foreach ($permissions as $permission) {
                if (!isset($catalogs[$catalogClass][$permission])) {
                    throw new RuntimeException(
                        "{$description} requires unknown permission '{$permission}' from {$catalogClass}."
                    );
                }
            }
        }
    }

    /** @return array<string, true> */
    private function loadCatalog(string $catalogClass): array
    {
        if (!is_a($catalogClass, PermissionCatalogInterface::class, true)) {
            throw new RuntimeException(
                "Permission catalogue '{$catalogClass}' must implement " . PermissionCatalogInterface::class . '.'
            );
        }

        $permissions = [];
        foreach ($catalogClass::permissions() as $permission) {
            if (!is_string($permission) || trim($permission) === '') {
                throw new RuntimeException("Permission catalogue '{$catalogClass}' contains an invalid identifier.");
            }

            $permission = trim($permission);
            if (isset($permissions[$permission])) {
                throw new RuntimeException(
                    "Permission catalogue '{$catalogClass}' contains duplicate permission '{$permission}'."
                );
            }

            $permissions[$permission] = true;
        }

        return $permissions;
    }

    /** @return list<string> */
    private function routePermissions(array $route): array
    {
        $authorization = $route['authorization'] ?? [];
        $permissions = $authorization['requiredPermissions'] ?? [];

        foreach ($authorization['anyPermissionGroups'] ?? [] as $group) {
            array_push($permissions, ...$group);
        }

        return array_values(array_unique($permissions));
    }

    private function describeRoute(array $route): string
    {
        $method = strtoupper((string) ($route['httpMethod'] ?? 'ALL'));
        $path = (string) ($route['route'] ?? '/');
        $controller = (string) ($route['controller'] ?? 'unknown controller');
        $action = (string) ($route['action'] ?? 'unknown action');

        return "Route {$method} {$path} ({$controller}::{$action})";
    }
}
