# Authentication and authorization

Spatial separates authentication (who or what is calling) from authorization
(what that principal may do).

## Declare a permission catalogue

Permission identifiers belong to the application. Keep them in constants and
expose the complete set through `PermissionCatalogInterface`:

```php
<?php

use Spatial\Core\Security\PermissionCatalogInterface;

final class Permissions implements PermissionCatalogInterface
{
    public const INVOICE_READ = 'suite.invoice.read';
    public const INVOICE_APPROVE = 'suite.invoice.approve';
    public const INVOICE_OVERRIDE = 'suite.invoice.override';

    public static function permissions(): array
    {
        return [
            self::INVOICE_READ,
            self::INVOICE_APPROVE,
            self::INVOICE_OVERRIDE,
        ];
    }
}
```

Register it on the module:

```php
#[ApiModule(
    imports: [],
    declarations: [InvoiceController::class],
    providers: [AuthenticationService::class],
    permissionCatalog: Permissions::class,
)]
final class AppModule
{
}
```

Spatial validates permission attributes against this catalogue at application
startup. A missing catalogue, unknown permission, or duplicate catalogue entry
stops startup instead of leaving an endpoint silently unreachable.

## Return a principal from authentication

New authentication guards implement `AuthenticationGuardInterface`:

```php
<?php

use Psr\Http\Message\ServerRequestInterface;
use Spatial\Core\Security\AuthenticationGuardInterface;
use Spatial\Core\Security\AuthenticationResult;
use Spatial\Core\Security\Principal;

final class AuthenticationService implements AuthenticationGuardInterface
{
    public function authenticate(ServerRequestInterface $request): AuthenticationResult
    {
        // Parse and validate the JWT or session once here.
        $claims = $this->validateCredential($request);
        if ($claims === null) {
            return AuthenticationResult::failure('invalid_credential');
        }

        return AuthenticationResult::success(new Principal(
            subject: (string) $claims['userId'],
            credentialType: (string) ($claims['credentialType'] ?? 'user'),
            application: is_string($claims['application'] ?? null)
                ? $claims['application']
                : null,
            roles: $claims['roles'] ?? [],
            permissions: $claims['permissions'] ?? [],
            claims: $claims,
        ));
    }
}
```

The router stores the principal under the `spatial.principal` PSR-7 request
attribute and passes the updated request to later guards, policies, and the
controller. `Principal::fromRequest($request)` retrieves it.

Existing `IsAuthorizeInterface` guards remain supported. During migration,
validated `claims` or `user` request attributes are converted to a principal
when they contain an identity. OAuth `scopes` are deliberately not converted
to application permissions.

Use one normalized token/session contract across applications:

```json
{
  "sub": "42",
  "credential_type": "suite_employee",
  "roles": ["suite.member", "suite.owner"],
  "permissions": ["suite.roles.read", "suite.roles.manage"],
  "scopes": ["profile:read"]
}
```

- `sub` is the stable subject identifier.
- `credential_type` distinguishes users, employees, clients, bots, and narrow
  service assertions. A service assertion must not pass a user guard merely
  because it has a valid signature.
- `roles` and `permissions` are application grants. The application that owns
  the authorization data should mint them; an identity service should not
  invent another application's grants.
- `scopes` describe delegated/OAuth capability and stay separate from roles
  and permissions.
- Tenant, branch, and resource ownership still belong in a policy or live
  authorization lookup. Do not rely only on a long-lived global role claim.

## Protect controllers and actions

```php
#[Authorize(AuthenticationService::class)]
#[RequirePermission(Permissions::INVOICE_READ)]
final class InvoiceController
{
    #[HttpPost('{id}/approve')]
    #[RequireAnyPermission(
        Permissions::INVOICE_APPROVE,
        Permissions::INVOICE_OVERRIDE,
    )]
    #[RequireAnyRole(Roles::FINANCE_ADMIN, Roles::OWNER)]
    #[RequirePolicy(CanApproveInvoice::class)]
    public function approve(int $id): ResponseInterface
    {
        // ...
    }

    #[HttpGet('health')]
    #[AllowAnonymous]
    public function health(): ResponseInterface
    {
        // ...
    }
}
```

The evaluation rules are explicit:

- Controller and action requirements are cumulative.
- Repeated `RequirePermission` and `RequireRole` attributes use AND semantics.
- Each `RequireAnyPermission` or `RequireAnyRole` attribute is one OR group.
- Multiple OR groups, policies, and other requirements are cumulative (AND).
- `AllowAnonymous` bypasses controller and action security for that route.
- Existing guards listed in one `Authorize` attribute retain their historical
  sequential AND behavior.
- `Authorize` without a guard, a missing guard class, and a guard implementing
  neither supported contract all fail during route compilation.

Routes without security metadata remain public for backward compatibility.
Use `AllowAnonymous` on intentional public endpoints so applications can later
move to a secure-by-default mode without ambiguity.

## Contextual policies

Use a policy for ownership, tenant, branch, document state, or another decision
that cannot be represented by a global role or permission:

```php
<?php

use Spatial\Core\Security\AuthorizationContext;
use Spatial\Core\Security\AuthorizationPolicyInterface;

final class CanApproveInvoice implements AuthorizationPolicyInterface
{
    public function isAuthorized(AuthorizationContext $context): bool
    {
        $invoiceId = $context->routeParameters['id'] ?? null;

        return $invoiceId !== null
            && $this->accessStore->canApprove($context->principal->subject, $invoiceId);
    }
}
```

Policies are resolved through the DI container for each request, preserving
Spatial request scope.

## HTTP behavior

- Missing, invalid, expired, or rejected credentials return `401 Unauthorized`.
- A valid principal that fails a role, permission, or policy returns
  `403 Forbidden`.
- Client responses stay opaque. Authentication implementations must never log
  raw authorization headers or tokens.
- `APP_ENV` must never disable authentication or authorization. It may only
  control non-security behavior such as developer diagnostics.

## Migration order

1. Make each JWT/session validator implement `AuthenticationGuardInterface`.
2. Add the application permission catalogue to `ApiModule`.
3. Replace literal permission strings with constants and annotate endpoints.
4. Use policies for tenant- and resource-specific access.
5. Mark intentional public endpoints with `AllowAnonymous`.
6. Remove duplicate JWT/session parsing from claims middleware and controllers
   after all consumers read `Principal` from the request.
