# Activity and presence

The module is disabled unless an identity resolver is configured. It does not modify the host user entity or its table.

## Configuration

Implement `ActivityIdentityResolverInterface`. Return the exact stable directory record ID for a known authenticated user. For failed login events, return an ID only after reliably resolving the attempted identity to a real account in the configured source. Return null for unknown or ambiguous identities. Do not copy submitted email addresses, usernames, credentials or arbitrary request fields into the activity database. For multi-tenant applications the directory and resolver must use the same unique source scope, and the directory adapter must apply the current viewer's scope to every lookup. Never reuse IDs for different accounts.

```yaml
novora_user_center:
    activity:
        identity_resolver: App\Security\ActivityIdentityResolver
        source: customer-portal
        connection: doctrine.dbal.activity_connection
        firewalls: [main]
        online_window: 300
        write_interval: 60
        retention_days: 30
        history_limit: 25
```

Use a dedicated DBAL connection, preferably with its own database or schema, to isolate telemetry from application transactions and ORM migration diffs. The module refuses writes inside an active transaction. The connection service is explicit: no database is silently chosen. Do not let host schema-diff or schema-update tooling delete the two activity tables. Provision permissions and inspect the generated table definitions before production use.

Run the create-only installation command after configuration:

```bash
php bin/console novora:activity:maintenance install
```

This creates missing tables only, never alters existing tables. For a managed production schema, review the DBAL table definitions and use your organization's migration process. The host owns future schema upgrades.

## Presence

Online means observed authenticated activity within the configured window. Offline means an observation exists but is older than that window. Not observed means no retained observation exists. Unavailable means the activity data could not be read. This is not a heartbeat, live connection detector or exact session count. Logout does not immediately mark a user offline: another session may remain active. Presence is updated only after an accepted interactive login (the authenticated token must still be current and the login response must not be an error) and successful main HTTP responses in configured stateful session firewalls. Impersonated responses do not update the target's presence. The session throttle and conditional database update limit writes; one batch query loads presence for the visible directory page. The view reflects the last page load, not a live stream.

## Security activity

Interactive login success, failures mapped to known accounts, logout, and native impersonation start/end are recorded from Symfony events. Stateless/API authentication is not a login-history source unless a host explicitly implements a compatible interactive flow. Impersonation uses the native event semantics (before the switch is applied). These are best-effort observational records, not an immutable or compliance-grade audit trail. Failed attempts for unknown accounts are intentionally omitted. No passwords, hashes, reset tokens, session IDs, IP addresses, user agents or URLs are collected. Subject identifiers are hashed; actor IDs are stored as stable directory IDs. The UI discloses an actor ID only when that exact actor can be looked up through the current scoped directory adapter. Deleted, out-of-scope and unavailable actors are omitted from display without changing stored history. The Doctrine adapter loads only visible IDs in one scoped query per history with actors. Custom adapters can implement BatchUserDirectoryInterface::visibleIds() for up to 100 distinct IDs under the same visibility rules as find(). A failed batch hides all actor IDs for that read. Other adapters keep one find() per distinct actor. History and presence exclude timestamps later than the read time. Hashes of enumerable IDs can be guessed; these data are pseudonymous personal data, not anonymous.

Viewing requires the configured directory role and ROLE_USER_CENTER_ACTIVITY, full authentication and no active impersonation. History is limited to the configured count and retention window. Use scoped adapters where required. Dates are rendered in UTC.

## Retention and deletion

Schedule `php bin/console novora:activity:maintenance purge` daily through the host's scheduler or cron. The configured retention window is applied to reads even before physical deletion. Time-based retention does not impose a hard storage-size limit; monitor volume and apply host login throttling. Deleting a user from the host does not automatically delete telemetry. Integrate the store's forget operation into the host deletion workflow after verifying retention obligations:

```bash
php bin/console novora:activity:maintenance forget 'opaque-user-id'
```

This deletes the selected identity's presence and event rows, including events referring to it as an actor, only in the configured source. It does not delete or disable a host account. Restrict command access.

Telemetry failures are isolated from authentication and business responses, and logged without exception messages or request data when a logger is available. The feature can miss events during storage failure; monitor warning logs.

See the [local demo](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/examples/demo) for a complete integration. Password and lifecycle observations are documented in their respective modules. Risk monitoring and managed sessions have separate permissions, configuration and retention policies.

[Back to home](Home.md)
