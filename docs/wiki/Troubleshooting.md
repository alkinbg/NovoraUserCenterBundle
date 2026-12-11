# Troubleshooting

Start with the exact installed version, enabled module and a synthetic reproduction. Do not turn off security controls to make a symptom disappear.

| Symptom | Check |
| --- | --- |
| Composer cannot install the local package | Verify the absolute path repository, package name, PHP/extensions and Symfony/Doctrine constraints; use composer why-not to inspect conflicts. Symfony 8.0 is outside the declared range. |
| Unknown configuration key or missing required setting | Verify bundle registration and use novora_user_center. Use config:dump-reference for this version. |
| Missing routes or wrong controller | Import the correct resource, inspect all host routes and use router:match with the HTTP method. Choose an unused prefix. |
| 401 or login redirect | Ensure the URL is inside the intended security firewall and the account is fully authenticated. Recovery routes instead need a public security-enabled stateful firewall. |
| 403 | Check the dedicated role, module-specific role, object-level host policy, active impersonation and CSRF. Do not grant unrelated roles or disable checks. |
| 404 on an account | Verify the exact canonical directory ID (including case), viewer scope and whether the action/module is enabled. |
| Missing stylesheet | Run assets:install for the actual document root and ensure the host layout loads bundles/novorausercenter/user-center.css. |
| Unknown mapped field or failed search | Use the Doctrine mapped PHP property, not the database column. Check its type and SQLite mbstring support or the host's server collation. |
| Unsupported identifier or association | Use a custom directory adapter. |
| Unexpected tenant-wide access | Remove access until a correctly scoped adapter is installed. Do not grant the source-wide Security Center role to tenant-local operators. |
| Activity/risk data unavailable | Verify the explicit DBAL connection, source, firewall, installed tables, permissions, retention and sanitized warnings. Unavailable is not zero. |
| Existing users redirected after enabling sessions | Existing sessions lack registry enrollment. Plan a fresh interactive sign-in, ensure the registry is available and the selected firewall/session handler meets the documented contract. |
| Recovery request accepted but no email arrives | The response is intentionally generic. Verify request consumer, durable transport, exact shared token/outbox connection, delivery scheduler, dedicated synchronous mail transport, retry/expiry and monitored failures. Never expose a raw reset token or force a second token to debug delivery. |
| Avatar upload rejected | Check GD JPEG/PNG support, configured private storage and filesystem permissions, upload body limits, size/dimensions, CSRF and rate limit. |
| Native impersonation configuration fails | It requires Symfony 8.2+ and the dedicated native POST/CSRF switch configuration; no GET fallback exists. |

Useful commands (in a controlled development or staging environment):

```bash
composer show alkinbg/novora-user-center-bundle
php bin/console lint:container
php bin/console config:dump-reference novora_user_center
php bin/console debug:router novora_user_center_index
php bin/console router:match /admin/user-center/users --method=GET
```

Use the [Integration Checklist](Integration-Checklist.md) and the relevant module guide for deployment, maintenance and failure handling. Do not publish production debug/config output, cookies, tokens, identifiers, private logs, password hashes, mail payloads or database dumps. File a minimal reproducible example with synthetic data; report security issues privately.

[Back to home](Home.md)
