# Security policy

This is an experimental, unreleased, read-only snapshot. Do not expose it on a production system until the host-specific authorization and integration tests pass. Report suspected security issues privately to the repository maintainer; never post credentials, session tokens or personal records in a public issue.

The bundle never grants its administrative role, registers new authentication mechanisms, or changes the host's users. The configured access role grants global read access to the selected directory by default. Do not use a role assigned to ordinary users. For scoped access, the host must supply a directory adapter that restricts both lookup and list/count results. Field configuration is an allowlist; do not include sensitive fields even if a field's name passes validation. A credential-name check is only an extra safeguard.

The current routes are read-only and use private, no-store responses. Verify the app, CDN, reverse proxy, logging and profiling settings. Use HTTPS and secure host sessions. Query strings may contain search terms or internal identifiers; restrict and redact logs according to the application's policies. Keep the existing Symfony firewall in place. Do not turn on the Symfony web profiler on a production host.

Future mutation endpoints must use POST or an appropriate non-GET method, CSRF, independent action/target authorization, audit records without secrets, and regression tests for privilege escalation, tenant isolation and last-admin protection. No custom cryptography.
