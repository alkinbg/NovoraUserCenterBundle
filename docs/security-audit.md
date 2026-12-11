# Security & privacy audit — phase 18

Baseline: [000dd9f](https://github.com/alkinbg/NovoraUserCenterBundle/commit/000dd9f0e054b2785f5c4c2e5c377d46adeb9bdc). This is an implementation-side source review, not an independent penetration test or human security sign-off.

## Findings and changes

| Priority | Finding | Correction and regression |
| --- | --- | --- |
| P1 (recovery integration) | A direct Symfony NullTransport can return a SentMessage without attempting delivery. | Reject NullTransport during RecoveryMailer construction; exercise the real null DSN. Custom/composite transports remain subject to the synchronous acceptance contract. |
| P1 (privacy, scoped installations) | Activity history can expose an actor ID outside the current viewer's directory scope. | Resolve the exact actor through the scoped directory adapter; omit actor ID on missing/mismatched/failed lookup. Cache per distinct actor within a bounded history read; do not change retained events. |
| P2 | Errors and firewall-generated responses on matched routes bypass controller-local response headers. | Apply private/no-store/no-referrer/noindex/nosniff to matched reserved bundle routes in a late response listener. Unit tests cover redirects, 401/403/404/429/500 and public host responses; kernel and installed demo tests cover real firewall responses. |
| P2 | Activity success and presence can be recorded before the managed-session guard rejects a login. | Observe LoginSuccessEvent after the guard, require the current token and a non-error response. Test replaced/rejected tokens and a real fixture registry outage during login. |
| P2 | Recovery verify ignored session migration failure. | Reject unsuccessful migration before storing the bearer token; assert no session token write. |
| Documentation | SECURITY.md described the old read-only prototype. | Update security policy, report path, actual mutation/recovery/session/telemetry contracts and remaining host obligations. |

## Reviewed boundaries

- Directory, account actions, lifecycle and Security Center: common privileged full-authentication gate, impersonation denial, allowlisted mapped fields, parameterized filters, exact directory lookup and operation/target policies. Review confirmed the default directory is global; tenant scope is a host adapter contract. The Security Center is intentionally source-wide.
- Password change/recovery: POST mutation, CSRF, rate limits, generic recovery request outcome, explicit HTTPS origin and local redirect paths, token storage/consumption, synchronous transport, encryption and committed outbox retry. Existing PRs #20 and #21 test actual token/outbox rollback and loopback SMTP temporary rejection. Host invalidation, transaction integrity and mail-provider configuration remain required.
- Managed sessions: committed registry verification before firewall, ownership after authentication, denied registry outage, POST/CSRF scoped revocation. No promise of coverage outside the selected firewall or cancellation of already-running requests.
- Avatars: bounded JPEG/PNG decode and re-encode, private file location and scoped read access, CSRF for self-service, safe URL scheme validation. Directory ownership and filesystem integrity are trusted host boundaries; external providers are opt-in.
- Telemetry and risk: bounded retention/read models, source-specific queries, keyed client/target risk correlation, no raw correlation keys in Security Center output, sanitized exception-type logs. Stored actor IDs and enumerable subject hashes remain personal data. Source-wide aggregates are not tenant-scoped. No raw-data access guarantee against a database administrator.
- Dependencies: the baseline compatibility and installed demo Composer audit checks passed. CI continues to audit resolved dependencies; results are point-in-time, not a guarantee of absence of vulnerabilities.

## Verification and release gates

The changes in this audit require fresh compatibility CI, Quality (including actual HTTP demos and SMTP), PostgreSQL directory tests and the added privacy regressions before merge. No tests have been disabled or weakened. The full independent security review has not been performed. Test real host authorization, tenant isolation, concurrent credential/session/lifecycle writes, proxy/cache/log behavior, filesystem isolation, provider configuration, MariaDB/MySQL/PostgreSQL and deployment security before production. Visual/accessibility review and release preparation are separate phases.
