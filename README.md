# Novora UserCenter for Symfony

[![CI](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/ci.yml) [![Quality](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/quality.yml/badge.svg)](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/quality.yml) [![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.4%2B-777bb4.svg)](composer.json)

**Your user model. Your rules. Your interface.**

UserCenter is an experimental, standalone Symfony bundle for account administration and security visibility. It does not own your users, replace Symfony Security, or require EasyAdmin/Sonata.

Designed and implemented with ChatGPT (OpenAI), for the `alkinbg` project. This is a development snapshot, not a released package or an audited security product.

## Current milestone: directory, account actions, activity, passwords, recovery, avatars, lifecycle, sessions, risk monitoring and Security Center

- A configurable grid with database-side pagination, literal search, allowlisted sorting, and optional boolean status filtering.
- User profiles displaying explicitly approved fields, never a serialized entity.
- Optional host-owned editing with named Symfony forms, object-level policy and CSRF protection.
- Optional native Symfony 8.2+ impersonation, POST-only entry and exit, with an explicit target policy and banner.
- Optional presence and authentication history with stable identity mapping, retention and a dedicated viewing role.
- Reusable password policy, opt-in self-service password changes, observed password history and explicit host recovery integration.
- Optional complete password recovery using SymfonyCasts reset tokens, asynchronous requests, Symfony Mailer and the shared password policy.
- Optional managed stateful browser sessions, client labels, idle/absolute expiry and enforceable per-session or bulk revocation.
- Optional read-only Security Center combining account counts, recent presence, managed sessions and retained risk/activity, with source-wide and section-specific authorization.
- Optional alert-only authentication risk monitoring: repeated failures, multi-account failure bursts, recovery abuse, unfamiliar client profiles, and optional IP-derived country/travel signals. Configurable scores, retention and custom detectors.
- Optional avatar display with initials, private local image uploads, custom providers and opt-in Gravatar.
- Opt-in user creation, role assignment, activation, deactivation and confirmed deletion through explicit host lifecycle policies.
- Default Doctrine ORM adapter, plus a small `UserDirectoryInterface` for nonstandard data sources.
- No changes to the host's user entity or user table. The optional activity, managed-session and risk modules use separate tables on explicitly configured DBAL connections.
- Dedicated access role, full authentication required, access denied during impersonation, private/non-cacheable responses.
- Twig templates, a scoped CSS theme, optional host layout, per-column templates, English/Bulgarian translations.

**Not implemented yet:** administrative password changes, general HTTP traffic anomaly detection, notification delivery and incident resolution. The directory is read-only by default. Editing and impersonation are separately enabled by the host; see [account actions](docs/wiki/Account-Actions.md) and [activity and presence](docs/wiki/Activity-and-Presence.md). See [password management](docs/wiki/Password-Management.md) for shared policy and existing-flow hooks. See [password recovery](docs/wiki/Password-Recovery.md) for the complete optional recovery workflow. See [avatar management](docs/wiki/Avatar-Management.md) for provider and upload options. See [user lifecycle](docs/wiki/User-Lifecycle.md) for role delegation, transactional policies and separate operation permissions. See [session management](docs/wiki/Session-Management.md) for enforcement scope and deployment requirements. See [risk detection](docs/wiki/Risk-Detection.md) for rule configuration, the bounded alert read model and limitations. See [Security Center](docs/wiki/Security-Center.md) for dashboard permissions, scope and customization.

## Requirements (targeted, pending full integration CI)

PHP 8.4+, Symfony 7.4 or 8.1+, Doctrine ORM 3, DBAL 3.10+ or 4.x, DoctrineBundle 2.14+ or 3.x, Twig. The CI matrix targets the maintained Symfony 7.4, 8.1 and 8.2 branches, including a lowest-dependency job. The directory does not require Redis, Node.js, a CDN or another service. SQLite Unicode directory search requires the native PHP mbstring extension; other databases use their own case and collation rules. The database compatibility workflow exercises MySQL 8.4, MariaDB 11.4 and PostgreSQL 18 with DBAL 3.10 and 4.x. Directory lookups require the exact canonical ID returned by the adapter, including case; search terms remain case-insensitive under the configured collation. See [database compatibility](docs/database-compatibility.md). Complete recovery additionally requires SymfonyCasts ResetPasswordBundle, Symfony Mailer, an asynchronous Messenger request transport, ext-sodium and the encrypted outbox on the host token connection. Local avatar uploads require ext-gd; external avatar providers are opt-in. Doctrine is currently a Composer dependency even when using a custom adapter. The default adapter supports single integer/string/guid mapped identifiers (including UUID/ULID stored as strings); use a custom adapter for composite keys, native custom UUID/ULID DBAL types, associations, LDAP, external APIs, or tenant-scoped directories.

## Installation from this source checkout

There is no published Packagist release yet. In your existing Symfony application, after extracting/cloning this bundle:

```bash
composer config repositories.novora-user-center path /absolute/path/to/NovoraUserCenterBundle
composer require alkinbg/novora-user-center-bundle:@dev
```

Register the bundle in `config/bundles.php` if Flex did not register it:

```php
Novora\UserCenterBundle\NovoraUserCenterBundle::class => ['all' => true],
```

Copy `examples/novora_user_center.yaml` into `config/packages/novora_user_center.yaml`. Explicitly configure the class and the columns for your existing model. All configured fields are visible to authorized administrators; never configure credentials or confidential fields.

Import routes only where the existing application has a suitable authenticated firewall:

```yaml
# config/routes/novora_user_center.yaml
novora_user_center:
    resource: '@NovoraUserCenterBundle/config/routes.php'
    prefix: /admin/user-center
```

Grant the dedicated `ROLE_USER_CENTER_ADMIN` only to authorized administrators. The host remains responsible for authentication, role assignment, and firewall configuration. Ensure Twig and the Symfony translator are enabled in the host application. Then install static assets and check configuration:

```bash
php bin/console assets:install public
php bin/console lint:container
php bin/console debug:router novora_user_center_index
```

Use a dedicated prefix that is not already reserved by your application. Symfony route import order does not resolve competing paths safely. Keep all optional administration route imports under the same prefix; inspect `php bin/console debug:router` and `php bin/console router:match /admin/user-center/users --method=GET` in your host. Existing installations can retain their own non-conflicting prefix.

Open `/admin/user-center/users`. Do not deploy to production until the integration and access-control tests pass in your actual application. Existing reverse-proxy and application logs may record search query strings; apply your privacy and retention policy.

## Customization

```yaml
novora_user_center:
    user_class: App\Entity\Employee
    access_role: ROLE_USER_CENTER_ADMIN
    status_column: enabled
    columns:
        number:
            field: personnelNumber
            label: Employee number
            searchable: true
            sortable: true
        name:
            field: displayName
            label: Name
            sortable: true
        enabled:
            field: active
            label: Account status
            type: boolean
    design:
        theme: auto
```

Choose a theme, provide your own layout, add or remove columns, or override Twig templates. See [documentation](docs/index.md), [design guide](docs/design.md), [wiki handbook](docs/wiki/Home.md) and [roadmap](docs/roadmap.md). Open `examples/preview.html` for a standalone, interactive mock-data UI preview; it is not a running Symfony application.

## Run the demo application

The [local Symfony demo](examples/demo/README.md) installs this bundle from the checkout into a separate application. It has a real form-login firewall, disposable SQLite data, an example host layout, a custom name column, and administrator and regular-user accounts. It is not a public demo service and must not be used in production.

## Development and testing

```bash
composer install
composer smoke
composer test
phpstan analyse --no-progress
php-cs-fixer fix --dry-run --diff
```

`tests/smoke.php` runs without Composer and tests the pure PHP contracts. The PHPUnit suite includes real SQLite ORM integration fixtures for two differently named entities, controller authorization checks, Twig rendering tests, and a real Symfony Kernel/firewall integration test. These integration tests require installed dependencies and `pdo_sqlite`. The compatibility and quality workflows verify supported dependency targets, run static analysis and style checks, and generate coverage reports. See the linked workflow results and verification notes before using this development snapshot. See [verification](docs/verification.md) and [concurrency and performance](docs/concurrency-performance.md).

## Security

See [SECURITY.md](SECURITY.md) and the [security audit record](docs/security-audit.md). Prefer existing Symfony components over new authentication or cryptographic code. Security-sensitive changes must have explicit regression tests. No credentials, real user records, or third-party source files are included in this repository.

## License

MIT. See [LICENSE](LICENSE) and [third-party notices](THIRD_PARTY_NOTICES.md).
