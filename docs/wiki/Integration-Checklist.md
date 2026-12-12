# Integration and production checklist

Start with the read-only directory. This is a staged integration guide, not a recommendation to enable every module. The bundle is unreleased; all production gates remain explicit.

## 1. Select the integration surface

The [candidate Flex recipe](Flex-Installation.md) starts inactive and imports no routes. Configure the real directory and set enabled: true before activating the core route import. Inactive mode rejects existing directory mappings and enabled modules; it is not a runtime switch for an operational security system. The core routes use the host's chosen administration prefix. Optional routes must be imported only after their feature is configured and tested. The table refers to configuration sections below the novora_user_center root, and to route resources under @NovoraUserCenterBundle/config/.

| Feature | Enable/configure | Route resource | Host obligations |
| --- | --- | --- | --- |
| [Directory](Installation.md) | user_class or adapter; explicit columns | routes.php (admin prefix) | Existing firewall, dedicated directory role, correct scope; no new user table |
| [Editing](Account-Actions.md) | editing.handler | Already in routes.php | Named validated form, object policy, fresh authorization/transaction |
| [Impersonation](Account-Actions.md) | impersonation.adapter, landing_route | Already in routes.php | Symfony 8.2+ native POST/CSRF switch_user, target policy, visible exit banner |
| [Activity](Activity-and-Presence.md) | activity.identity_resolver, source, connection, firewalls | No new routes | Independent storage, dedicated view role, retention |
| [Password change](Password-Management.md) | password.change_handler, rate_limiter, login_route | password_routes.php | Stateful firewall, CSRF, existing hasher, serialized credential writes |
| [Recovery](Password-Recovery.md) | recovery.handler and documented dependencies/settings | recovery_routes.php | Public security-enabled stateful firewall, verified address, token/outbox shared transaction, async issuance, synchronous delivery |
| [Avatar](Avatar-Management.md) | avatar.name_column; local storage/provider settings as needed | avatar_routes.php for self-service; admin image is in routes.php | Private persistent storage for uploads, GD, stateful firewall, CSRF, privacy |
| [Lifecycle](User-Lifecycle.md) | lifecycle.handler, form, operations | Already in routes.php | Explicit delegated roles, fresh actor/target policy and serialized business invariants |
| [Sessions](Session-Management.md) | sessions.identity_resolver and registry settings | session_routes.php; session_admin_routes.php (admin prefix) only for admin policy | One stateful interactive firewall, committed registry, secure shared session handler, force fresh login |
| [Risk](Risk-Detection.md) | risk.identity_resolver, connection, source, secret, firewalls | No new routes | Independent storage, alert-only, privacy, dedicated secret, retention |
| [Security Center](Security-Center.md) | security_center.enabled | security_center_routes.php (admin prefix) | Explicit source-wide operator grant and independent section roles, not tenant-local |

Do not add self-service or public recovery routes to an incompatible admin-only firewall. Preserve any existing routes and route names; use a dedicated unused prefix and test route matching. The core import includes guarded action paths; a route appearing in debug:router does not imply the corresponding action is enabled.

## 2. Verify authorization before data or writes

- Record who is allowed to see every configured field and account; use the default global adapter only for an authorized global directory. Define exact-ID scope in custom adapters, not just list filtering. Keep credential material out of all display values, templates, logs and errors.
- Test anonymous, authenticated ordinary, directory-only and separately authorized operators. Include direct URLs, modified target IDs, disabled modules, invalid CSRF and impersonation. For scoped integrations test both list/count and exact lookup across boundaries. The Security Center is source-wide and does not become tenant-aware by selecting a custom directory.
- For write operations, review the host adapter's current authorization and invariants inside the actual write transaction. Test concurrent updates, protected accounts and the last usable administrator. Preflight permissions and valid forms are not a substitute for transactional authorization.

## 3. Storage and operational readiness

The directory itself needs no new schema. Review migrations for enabled modules; maintenance installers are create-only and are not an upgrade/migration mechanism. The separate activity, session and risk DBAL connection must not join an ambient application write transaction. Keep those tables safe from automatic ORM schema-diff/drop tooling. Recovery's token, outbox and credential writes instead use exactly the same connection and serialization boundary. Back up according to the host's data policy.

Run only commands for enabled modules in the reviewed environment:

| Module | Create missing tables | Ongoing work |
| --- | --- | --- |
| Activity | novora:activity:maintenance install | novora:activity:maintenance purge, daily according to retention |
| Sessions | novora:sessions:maintenance install | novora:sessions:maintenance purge, regularly |
| Risk | novora:risk:maintenance install | novora:risk:maintenance purge, according to retention |
| Recovery | novora:recovery:outbox install; host reset-request migration; transport setup | messenger:consume novora_recovery under supervision, bounded novora:recovery:outbox deliver runs (e.g. every minute), outbox purge and upstream expired-token cleanup |

Commands are Symfony console arguments (prefix with php bin/console). Review actual table definitions, connection and source before executing them. Monitor failures, retry exhaustion, queue backlog, database capacity and retention. Use dedicated secrets stored outside Git, shared consistent stores and locks for distributed workers, and host-approved erasure workflows; do not reuse stable IDs. Never copy demo credentials, secrets, queue or mailbox files. Risk and activity are best-effort observations; managed-session registry verification fails closed. Recovery transport acceptance is not inbox delivery or exactly-once mail.

### Scheduled cleanup

All four purge commands accept `--batch-size` (1–500, default 250) and `--time-limit` (0–3600 seconds, default 30, zero disables the budget). For example:

```bash
php bin/console novora:activity:maintenance purge --batch-size=250 --time-limit=30
```

Each write commits independently. The commands report deleted rows, total affected rows including payload clearing, batch count and elapsed time. The shared budget is checked between batches and cannot interrupt a running SQL statement. A timeout returns a nonzero exit code. Rerun the command to continue from committed progress and monitor repeated timeouts. Review database execution plans and lock timeouts on your own workload. Rows that become eligible behind a running cursor are picked up by a later run.

## 4. Host and deployment acceptance

- Test real HTTPS, cookie and trusted proxy settings, CSRF, session locking, cache controls (including errors before routing), privacy-safe logs/APM, filesystem isolation and dependency audit.
- Measure directory queries using the actual engine, schema and collation. Validate indexes and capacity against the real workload. [Synthetic database and concurrency checks](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/concurrency-performance.md) do not replace host-specific testing.
- Verify host layouts and custom fields in real browsers, including keyboard navigation and screen readers. [Automated browser checks](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/ui-accessibility.md) are not a WCAG certification.
- Plan failure and rollback: disable access and remove optional routes before removing handlers. Stop new recovery requests, drain or explicitly discard queued work under a reviewed token-invalidation policy, then stop workers. Session module activation/deactivation requires coordinated invalidation and fresh sign-in; removing the registry alone is not safe rollback. Retain or erase separately stored records only under the host's reviewed retention policy.
- Confirm the original application still works and test rollback in staging. Remove registration, routes, configuration and the Composer dependency together when uninstalling. Back up recipe-owned configuration before Flex removal; Flex may remove those files even when edited. See [Flex Installation](Flex-Installation.md) for the read-only removal procedure and limitations. Do not automatically delete host entities or data, or invoke destructive schema commands.

## 5. Release and extension contracts

Public integration surfaces are the documented configuration, route names, explicit adapter/handler interfaces and DTOs, maintenance commands, and documented Twig blocks/design tokens. See the [architecture guide](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/index.md) and individual module guides. DependencyInjection implementation, concrete private service wiring and listener ordering are not promised extension points. The intended stable-version policy is Semantic Versioning after 1.0; this development snapshot has no stable compatibility guarantee. Read the [changelog](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/CHANGELOG.md) before upgrading, especially pre-release lifecycle and recovery contract changes.

Release still requires maintainer acceptance, independent review and verification in real host applications. See [release gates](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/maintainers.md).

[Back to home](Home.md)
