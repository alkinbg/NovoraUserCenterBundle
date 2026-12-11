# Managed sessions

The session module is independently opt-in. Unlike presence, it controls whether a registered browser sign-in may continue using a selected Symfony security firewall. It uses a dedicated DBAL registry and the host's server-side session mechanism. It does not replace Symfony authentication or session storage.

## Configuration and installation

```yaml
novora_user_center:
    sessions:
        identity_resolver: App\Security\SessionIdentityResolver
        connection: doctrine.dbal.security_connection
        source: accounts-web
        firewall: main
        login_route: app_login
        idle_timeout: 3600
        maximum_lifetime: 604800
        write_interval: 60
        list_limit: 50
        # admin_policy: App\Security\SessionAccessPolicy
```

The identity resolver implements SessionIdentityResolverInterface and returns the exact stable directory ID of every eligible authenticated user on the selected firewall. Return null for an unsupported identity; those sign-ins are denied. Use a unique source per application and managed firewall; never reuse IDs or a source for unrelated identity domains.

Configure a dedicated, consistently readable and writable DBAL connection with no enclosing application transaction. The activity connection may be reused if independent of host writes. Review a migration generated from SessionSchema::table(), or install the missing registry table before enabling the listeners:

```bash
php bin/console novora:sessions:maintenance install
```

The installer is create-only and never alters existing schemas. Import the own-session route under the selected firewall. If administrative policy is enabled, import its separate route with the same prefix as the directory:

```yaml
novora_sessions:
    resource: '@NovoraUserCenterBundle/config/session_routes.php'

novora_admin_sessions:
    resource: '@NovoraUserCenterBundle/config/session_admin_routes.php'
    prefix: /admin/user-center
```

Link to novora_user_center_own_sessions from the authenticated account layout. Use Symfony's usual logout route for the current browser. No JavaScript or extra session-handler package is required.

## Supported authentication boundary

The current implementation supports one explicitly configured security-enabled stateful firewall with interactive authentication (for example form_login), server-side sessions and ordinary Symfony request handling. It also supports the bundle's native impersonation integration on Symfony 8.2+. The marker remains associated with the **original** authenticated user during impersonation. Session-management screens and writes themselves are forbidden during impersonation.

Do not share this security context with any unguarded firewall. Disable automatic remember-me authentication for the selected firewall: non-interactive LoginSuccessEvent authentications are denied, not enrolled. API tokens, stateless firewalls, external identity-provider sessions, persistent remember-me credentials, WebSocket/SSE connections already established, custom authentication mechanisms and direct token manipulation are not covered. Review custom listeners, reverse-proxy authentication, response short circuits and worker resets. The host must not execute protected business actions before the guard/firewall or use other routes to bypass the selected firewall.

When enabling or disabling this module, coordinate invalidation of the old session store/credentials and force a fresh interactive sign-in. Existing authenticated sessions without a Novora marker are denied before ordinary controllers; do not rely on that check alone to secure arbitrary custom firewall handlers. Do not enable a shared security context, or bypass the configured firewall. A marker is created on successful interactive LoginSuccessEvent after session migration; it is not automatically recreated if a registry row is missing. Require a host session handler that protects session data and serializes competing requests for the same session. Use secure, HttpOnly cookies and HTTPS, normal Symfony session fixation protection, and independent integration tests.

## How revocation works

A random 128-bit registry reference is stored as a server-side session attribute. It is not the PHP session ID, a cookie, a token, or an authentication credential. The database stores this reference, a SHA-256 pseudonym of the stable subject ID, a source, coarse browser/platform/device labels and timestamps. It never needs the PHP session ID, raw user-agent, IP address or serialized Symfony token.

Before the selected firewall handles a request, the guard checks any existing marker against the committed registry. A revoked, idle-expired, absolutely expired, malformed or missing referenced row results in local authentication/session invalidation and a redirect to the trusted local login route. After the firewall, it verifies the restored token belongs to the registered subject, using the original token for impersonation. Native switch-user events are also guarded. Ordinary native logout and observed deauthentication close the registry row; if a closure write fails, local logout still proceeds and the error is logged.

Revocation updates the registry, not a remote PHP session file. A successful revocation blocks the next covered request whose verification occurs after the committed revocation. It cannot cancel requests already in flight or an already established stream. A fresh interactive login creates a new record. The registry is a security dependency: verification errors deny protected execution with HTTP 503 rather than silently accepting the session. Use primary/strongly consistent reads, synchronized server clocks, normal request/session locking and capacity monitoring across all nodes. No positive authorization result is cached across requests.

Idle expiry is based on the last recorded activity. Writes are throttled, so the effective idle window can be shorter by the write interval. Absolute expiry is set at issuance. Closing a tab or clearing cookies does not notify the server; a still-active record is a potentially usable sign-in, not proof of a currently connected person. A client can spoof its User-Agent; labels are display hints, not a security signal or device fingerprint.

## Access and management

Self-service requires full authentication, a verified managed session, the current stable identity, and no impersonation. Each user can list their own active records and revoke one other record or all other records, excluding their current one.

Administrative access requires directory access, scoped directory lookup, ROLE_USER_CENTER_SESSIONS_VIEW and an explicit host SessionAccessPolicyInterface. Revocation additionally requires ROLE_USER_CENTER_SESSIONS_REVOKE and canRevoke(actor, target). The host policy must apply tenant boundaries, protected accounts and fresh authorization according to the host's consistency requirements. Without a policy, administrative reads and writes are denied. The demo protects all privileged accounts against administrative revocation while allowing their own self-service.

All writes are POST-only, require a CSRF token bound to the current session, source, subject, operation and reference, and scope the database update to the selected subject and source. Supplying another account's reference cannot revoke that account. The current session is excluded server-side even if a request is modified. Bulk revocation affects all matching active records, including records beyond the list limit. The bounded list is not a total-session count.

## Maintenance and privacy

```bash
php bin/console novora:sessions:maintenance purge
php bin/console novora:sessions:maintenance forget USER_ID
```

Schedule purge regularly. It removes revoked, idle-expired and absolutely expired rows; a missing row never restores access. Forget revokes and removes all registered sessions for one stable ID, including client labels. Invoke SessionStore::forget() from host-owned account removal or credential-revocation workflows **after** their commit when appropriate. Password, role and status changes still depend on the host's security refresh/credential invalidation policy; the module does not automatically intercept every host write or revoke unrelated credentials. A cross-store hook is not atomic with the host's account transaction. The demo's existing equality check invalidates refreshed sessions when the account changes.

With activity enabled, successful manual revocations record session_revoked or session_others_revoked with the subject and actor, without storing the reference, device labels or credential. Activity is best-effort observational history, not an atomic compliance log.

Treat subject hashes, client hints and session records as personal/security-related data. Protect database access, redact sensitive logs, do not export cookies or tokens, and define an appropriate retention/erasure process. For design customization, override session/index.html.twig using the normal Symfony bundle override mechanism and the scoped uc-* CSS styles.

The demo exercises SQLite and standard Symfony form login. Production deployment requires verification with the actual database, session handler, authentication flows, parallel requests and infrastructure; it is not a production security certification.

[Back to home](Home.md)
