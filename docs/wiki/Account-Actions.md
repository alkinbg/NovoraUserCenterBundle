# Account actions

Both editing and impersonation are disabled by default. The directory can be used without either integration. Do not enable them until the host's authorization and target policies have been tested.

## Editing

Implement `Novora\UserCenterBundle\Account\UserEditHandlerInterface` as a host service:

- `canEdit(actor, target)`: enforce target-level permission, tenant scope and protected-account rules.
- `createForm(target)`: create a named Symfony form for POST with an explicit field allowlist, `allow_extra_fields: false`, DTO-backed values, and appropriate validation constraints. Enable the Symfony form, validator and CSRF components in the host.
- `save(actor, target, form)`: recheck the host's authorization and business invariants in the write transaction, then persist only approved fields. Handle concurrent updates according to the host's requirements.

```yaml
novora_user_center:
    editing:
        handler: App\Account\UserProfileEditor
```

The actor must be fully authenticated, hold the configured directory role and `ROLE_USER_CENTER_EDITOR`, and pass the bundle's object-level voter. Editing is denied during impersonation. The bundle validates a separate, per-target CSRF token before form submission. It accepts a write only from a named valid POST form. The host form retains its own validation and CSRF protection.

The bundle does not provide generic property mutation, role assignment, deletion, password changes or an automatically writable Doctrine adapter.

## Native impersonation (Symfony 8.2+ only)

Implement `Novora\UserCenterBundle\Account\ImpersonationAdapterInterface`. Resolve the directory record to a real Symfony `UserInterface`. The authentication provider must resolve that user's identifier to the same account. Implement `canImpersonate(actor, target)` to check scope, target state and protected accounts against the actual firewall-loaded user. Never grant this policy unconditionally.

```yaml
novora_user_center:
    impersonation:
        adapter: App\Account\ImpersonationPolicy
        landing_route: app_dashboard
```

Configure the **same stateful firewall** that covers both the administrative routes and the landing page:

```yaml
security:
    firewalls:
        main:
            # Keep your existing provider and authenticators.
            switch_user:
                path: novora_user_center_switch
                role: NOVORA_USER_CENTER_IMPERSONATE
                parameter: _novora_switch_user
                enable_csrf: true
                csrf_parameter: _csrf_token
                csrf_token_id: novora_user_center_switch
```

The configured directory role, full authentication, `ROLE_USER_CENTER_IMPERSONATOR` and the adapter policy are required. Self-impersonation and the reserved identifier `_exit` are rejected by the voter. The native firewall performs the actual token switch, invokes the configured user checker and emits Symfony switch events. Existing Symfony nested-switch semantics remain in effect; the normal interface does not expose a nested switch. The bundle never creates an authentication token itself.

The dedicated route accepts POST only. The request guard rejects query parameters, extra body fields, incompatible firewall configuration and user-supplied redirect targets. The configured local landing route is used on entry; exit returns to the directory. No GET-based fallback is provided for older Symfony versions. Enabling this feature on Symfony 7.4 or 8.1 is a configuration error.

Include the banner in the host's authenticated base layout, including the landing page, after loading the bundle stylesheet:

```twig
{% include '@NovoraUserCenter/account/impersonation_banner.html.twig' %}
```

The banner provides an explicit POST/CSRF exit control. Override the edit page, profile actions, switch form or banner using the bundle's standard Twig override mechanism. Scope any custom CSS and preserve keyboard accessibility.

Do not configure a second independent switch-user entry point that bypasses these restrictions. The application remains responsible for authorization of its business operations during impersonation. The separate [activity module](Activity-and-Presence.md) can retain observed native impersonation events, not an immutable security audit. The [managed sessions module](Session-Management.md) can guard the original registered session when configured for the same supported firewall. Neither feature covers arbitrary external impersonation flows. Use a scoped directory adapter for multi-tenant applications.

## Examples

The [local demo](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/examples/demo) contains a concrete host implementation with a DTO, Symfony form and Doctrine persistence. It protects the administrator and denies impersonation of disabled accounts. It uses synthetic data only.

[Back to home](Home.md)
