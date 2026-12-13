# Security policy

Novora User Center 1.0 is a Symfony bundle with a read-only directory by default and explicitly enabled account mutation, password recovery, avatar, session and telemetry modules. It is not a standalone identity provider. A passing test matrix is not a production security certification.

Report suspected vulnerabilities privately through the maintainer or GitHub private vulnerability reporting, where enabled. Do not post exploit details, credentials, reset links, session IDs, private records or production logs in public issues. Include the affected commit or version, module, expected behavior, and a minimal reproduction using synthetic accounts.

## Supported versions

Report security issues against the latest 1.x patch. Include the exact version from composer.lock. Development branches and pre-release builds are outside the stable support scope.

## Authorization boundary

- Grant the directory role only to administrators entitled to see every configured field and account within the adapter's scope. The default Doctrine adapter is source-wide; tenant-local access requires a host adapter that scopes list, count and exact lookup to the current viewer.
- Optional writes require the relevant operation permission and explicit host policy. The handler must enforce current authorization, tenant scope, protected accounts, validation and last-usable-administrator invariants within its serialized write transaction. Form validation and preflight voters do not replace this contract.
- The Security Center is source-wide, not a tenant dashboard. Section permissions are independent. Never grant the global role to tenant-local administrators as a substitute for a scoped read model.
- Use the existing Symfony firewall and secure server-side sessions. Managed sessions cover a single configured stateful interactive firewall; do not share its security context with an unguarded firewall. Revocation does not cancel already-running requests or established streams. Test the actual firewall, identity provider and session handler.
- Preserve the reserved novora_user_center_ route names and keep routes behind the correct security boundaries. The bundle sets private, no-store, no-referrer and noindex headers on matched bundle responses, including firewall/exception responses. The host/proxy must also protect errors that occur before routing, custom error pages and direct access paths.

## Secrets, recovery and personal data

- Never configure credential material as a directory column. Field-name checks are defense in depth, not a secret-classification system.
- Keep production profiling disabled, redact sensitive query strings, headers and request bodies from application, CDN, proxy, APM and error logs. Use HTTPS, secure HttpOnly cookies and appropriate CSRF/session configuration. Do not expose recovery links or password forms to third-party assets.
- Recovery uses SymfonyCasts token generation/validation, a connection-checked transactional outbox with libsodium authenticated encryption, and an explicit synchronous delivery transport. Use real shared transactions, a dedicated protected encryption key, verified addresses, a real mail provider and token invalidation on password/identity changes. No-op, asynchronous or queue-only mail transports are unsupported. Transport acceptance is not inbox delivery.
- Keep the private avatar directory outside the web root and inaccessible to untrusted writers. Uploads are size/dimension bounded, decoded and re-encoded as PNG. External avatar services and geolocation providers are opt-in and may disclose data to their operators. Review them under your privacy policy.
- Treat activity, session, risk and rate-limiter keys as personal or security-related data. Unkeyed hashes of enumerable IDs are pseudonyms, not anonymization. Activity is best-effort observational history, not an immutable compliance audit trail. The displayed actor identity must be visible to the current scoped directory adapter. Restrict store access, configure retention and erasure, and protect backups.
- Keep dependencies patched. Compatibility CI and both installed demo jobs run Composer audit. Validate your own resolved dependency set and deployment continuously.

See the individual module guides and [security audit record](docs/security-audit.md) for verified scope, host obligations and remaining release gates. Independent human review and production-specific security testing, including host authorization, lifecycle/credential concurrency and distributed operations, remain necessary for each deployment. See the [database and concurrency evidence](docs/concurrency-performance.md) for the bounded synthetic scenarios already covered, and the [integration checklist](docs/wiki/Integration-Checklist.md) for host responsibilities.
