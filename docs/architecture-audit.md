# Release readiness: architecture review (initial pass)

Baseline: `117cb99e2d7f7e56f4ee5016acc798c57574cb0d`. This is a focused architecture pass, not an independent security audit or production readiness sign-off.

## Findings and decisions

| Area | Finding | Decision |
| --- | --- | --- |
| Bundle bootstrap | The 585-line bundle mixes configuration definition, service registration and module coordination in one class. | Extract an internal configuration definition and service-registration class, with named registration methods per feature. Preserve configuration keys/defaults, service definitions, aliases, tags, event priorities and explicit optional references. |
| Host integration | The directory read port and host-owned editing/lifecycle/recovery write contracts separate account persistence from the bundle. | Preserve those interfaces and their authorization and transactional obligations; do not introduce a mandatory user entity or generic write layer. |
| Optional modules | Activity, sessions, risk, recovery, local avatars and Security Center depend on explicit configuration. | Add a minimal-kernel regression check that the core directory remains available without exposing optional controllers; retain the existing full-demo regression jobs. |
| Controller coupling | DirectoryController, RecoveryController and SessionController have 10, 15 and 13 constructor arguments respectively. | Review their workflow boundaries with characterization tests before extracting orchestration. Do not hide dependencies in a service locator or introduce a generic manager just to reduce parameter counts. |
| DBAL stores | ActivityStore and RiskStore combine writes, history, aggregate reads and maintenance. | Review actual queries and transaction behavior in the database/concurrency phases. Avoid speculative repository abstractions or schema changes. |
| Security Center | The reader deliberately separates section grants and partial read failures; global access is source-wide, not tenant-local. | Keep authorization, bounded reads, and pseudonymization behavior intact. Defer independent security and privacy verification to the next phase. |

## Lifecycle follow-up

The initial bootstrap extraction improved organization without claiming full module independence. The subsequent lifecycle refactor separates the HTTP form adapter from the typed command handler, centralizes common request-context directory access in DirectoryAccess, and keeps token-specific action voters independent. The demo validates commands and refreshes actor/target state inside the serialized transaction; its policy protects all privileged accounts. Host integrations remain responsible for their own last-administrator invariant under concurrency. Do not split ServiceRegistration solely because of its line count.

## Compatibility and verification gates

No runtime feature, route, host interface, database schema, dependency requirement or intended security policy changes in this PR. New dependency-injection implementation classes are internal, not extension contracts.

- Review the existing public configuration, adapter and handler contracts for the 1.0 compatibility policy before release.
- Run the full compatibility CI, PHPStan, coding-style checks, PHPUnit coverage, and both installed demo HTTP jobs.
- Verify disabled and enabled module configurations. Treat a failing check as a release blocker, not a reason to weaken the checks.
- Independent host installation, real MariaDB/MySQL/PostgreSQL, concurrent requests, visual/accessibility testing, independent security review and the remaining comprehensive source review are still outstanding.

The baseline CI and Quality workflows passed. Direct repository checkout was unavailable in the execution environment; the changed source and test are to be verified by GitHub Actions. No release or merge is implied by this review.
