<?php

declare(strict_types=1);

namespace Spatial\Core\Security;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Authentication-scheme-neutral identity available for the lifetime of one request.
 */
final readonly class Principal
{
    public const REQUEST_ATTRIBUTE = 'spatial.principal';

    /** @var list<string> */
    public array $roles;

    /** @var list<string> */
    public array $permissions;

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     * @param array<string, mixed> $claims
     */
    public function __construct(
        public string $subject,
        public string $credentialType = 'user',
        public ?string $application = null,
        array $roles = [],
        array $permissions = [],
        public array $claims = []
    ) {
        if (trim($this->subject) === '') {
            throw new InvalidArgumentException('A principal subject is required.');
        }

        if (trim($this->credentialType) === '') {
            throw new InvalidArgumentException('A principal credential type is required.');
        }

        $this->roles = self::normalizeIdentifiers($roles, 'role');
        $this->permissions = self::normalizeIdentifiers($permissions, 'permission');
    }

    public static function fromRequest(ServerRequestInterface $request): ?self
    {
        $principal = $request->getAttribute(self::REQUEST_ATTRIBUTE);

        return $principal instanceof self ? $principal : null;
    }

    /**
     * Migration helper for existing validated `claims` or `user` request data.
     * OAuth scopes are intentionally not promoted to application permissions.
     */
    public static function fromClaims(array|object $claims): ?self
    {
        $claims = (array) $claims;
        $subject = self::firstString($claims, ['sub', 'actorId', 'userId', 'user_id', 'id', 'username']);

        if ($subject === null) {
            return null;
        }

        return new self(
            subject: $subject,
            credentialType: self::firstString(
                $claims,
                ['credentialType', 'credential_type', 'tokenType', 'token_type', 'type']
            ) ?? 'user',
            application: self::firstString($claims, ['application', 'app', 'appClaim']),
            roles: self::claimIdentifiers($claims['roles'] ?? $claims['role'] ?? []),
            permissions: self::claimIdentifiers($claims['permissions'] ?? $claims['permission'] ?? []),
            claims: $claims
        );
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    public function hasAnyPermission(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    public function hasAnyRole(array $roles): bool
    {
        foreach ($roles as $role) {
            if ($this->hasRole($role)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function normalizeIdentifiers(array $identifiers, string $kind): array
    {
        $normalized = [];

        foreach ($identifiers as $identifier) {
            if (!is_string($identifier) || trim($identifier) === '') {
                throw new InvalidArgumentException("Every principal {$kind} must be a non-empty string.");
            }

            $normalized[trim($identifier)] = true;
        }

        return array_keys($normalized);
    }

    private static function firstString(array $claims, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $claims[$key] ?? null;
            if ((is_string($value) || is_int($value)) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function claimIdentifiers(mixed $value): array
    {
        if (is_string($value)) {
            return trim($value) === '' ? [] : [trim($value)];
        }

        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            $value,
            static fn(mixed $identifier): bool => is_string($identifier) && trim($identifier) !== ''
        ));
    }
}
