# Roadmap and non-goals

The project must remain maintainable by a small team. Each milestone should be independently useful, small enough to test, and reviewable in a separate PR. No new release or feature is complete merely because its source was generated.

| Stage | Deliverable | Acceptance gate |
| --- | --- | --- |
| 0.1 | Read-only directory, configurable layout and fields | Real installation on two independent applications, correct pagination and search, role and impersonation denial tests, mobile/desktop QA |
| 0.2 | Account actions and safe impersonation | Host-owned mutation handlers; CSRF, explicit permissions, role assignment allowlist, protected users; native POST/CSRF Symfony 8.2 switch_user integration where available; safe exit control |
| 0.3 | Security activity and presence | Separate storage keyed by source + stable identity, login and impersonation audit, bounded last-seen updates, retention/purge, no raw credentials |
| 0.4 | Password & avatar integrations (incremental) | Existing Symfony hashers, constraints, reset tokens; explicit success/request events, pluggable avatar sources, no duplicate password logic |
| 0.5 | Managed sessions, risk rules and Security Center | Alert-only mode by default, configurable failed-login/reset thresholds, optional local GeoIP, explicit uncertainty; false-positive and privacy tests; source-wide and section authorization for the dashboard; browser QA |

## Release readiness toward 1.0

The original functional milestones above are implemented in the development snapshot, not published stable versions. The current focus is on verification and developer experience rather than new features.

| Phase | Deliverable | Evidence / remaining gate |
| --- | --- | --- |
| 17 | Architecture and SOLID | [Review](architecture-audit.md), lifecycle command and access refactoring |
| 18 | Security and privacy | [Implementation-side review](security-audit.md); independent human review remains required |
| 19 | Database compatibility | [Server engine and DBAL matrix](database-compatibility.md) |
| 20 | Concurrency and performance | [Bounded races and synthetic directory measurements](concurrency-performance.md); production-specific load and lifecycle races remain |
| 21 | UI/UX and accessibility | [Browser workflow](ui-accessibility.md); manual assistive technology and device review remain |
| 22 | Documentation and developer experience | [Installation and integration checklist](wiki/Integration-Checklist.md), separate [existing-host fixture](../examples/minimal-host/README.md), documentation CI |
| 23 | Symfony Flex and installation | [Candidate recipe and tested lifecycle](wiki/Flex-Installation.md); public contrib submission remains separate |
| 23a | Internationalization and global presentation | [English-first catalogue, locale checks and showcase](wiki/Internationalization.md) |
| 24 | Release 1.0 and Packagist | [Distribution rehearsal and release gates](release-readiness.md); independent real-host validation, human security review, maintainer approval and publication remain separate |

See [verification](verification.md) for recorded results and [maintainer gates](maintainers.md) before publishing. Synthetic CI integrations do not count as external production acceptance.

## Architectural principles for later features

- Authentication and user persistence remain with the host. A read port does not imply a write port. Enable each mutation only when its handler and authorization policy are configured; use host form types and explicit writable fields.
- The current `UserRecord.id` is a stable reference inside one directory. Future storage must add a source/namespace and reject unstable keys; not a hardcoded FK or email. Define deletion/retention behavior with the host.
- Prefer Symfony login/logout/switch events and explicit password-flow integration. Distinguish attempted resets, tokens issued, successful resets, voluntary changes and administrative resets. Existing custom flows must emit the relevant events. A missing event means unknown, not never.
- Presence means recent authenticated activity, not proof someone is at a computer. Multiple sessions and impersonation must be handled correctly; update at a bounded interval and avoid a write per request.
- Risk alerts are signals, not proof of compromise. Only trust forwarded headers according to the host's trusted-proxy settings. IP geolocation is approximate; VPNs and mobile networks cause false positives. Do not send IPs to external services by default. Do not persist raw IP addresses in the bundled risk registry; use keyed correlation and bounded retention. Do not try to build a WAF.
- Prefer established libraries, with license/provenance checks, over copied code. No planned feature requires adding all competing bundles as hard dependencies.

## Explicit non-goals

An independent authentication server, SSO platform, identity provider, WAF, SIEM, full CRUD framework, arbitrary ORM compatibility in the default adapter, or mandatory Redis/JavaScript stack. No automatic account blocking by heuristic alerts until the consequences and opt-in policy have been evaluated.
