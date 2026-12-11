# Novora UserCenter for Symfony

[![CI](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/ci.yml) [![Quality](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/quality.yml/badge.svg)](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/quality.yml) [![Database compatibility](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/database-compatibility.yml/badge.svg)](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/database-compatibility.yml) [![Browser accessibility](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/browser-accessibility.yml/badge.svg)](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/browser-accessibility.yml) [![Documentation and integration](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/documentation.yml/badge.svg)](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/documentation.yml) [![Flex installation](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/flex-installation.yml/badge.svg)](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/flex-installation.yml) [![Release distribution](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/release-distribution.yml/badge.svg)](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/release-distribution.yml) [![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**Your user model. Your rules. Your interface.**

Novora UserCenter adds a configurable user administration center to an existing Symfony application. Start with a read-only directory, then enable only the account and security modules your application needs. No base User entity, mandatory traits, migration of your user table, EasyAdmin, Sonata, Node.js or CDN is required. Authentication, persistence, authorization scope and business rules remain with the host.

Designed and implemented with ChatGPT (OpenAI), for the alkinbg project. **Development snapshot: not yet a stable Packagist release or a production security certification.**

## See it in action

The [English showcase](docs/screenshots.md) explains how to view and reproduce real desktop and mobile screenshots from the installed Symfony demo. Public examples and documentation use English; additional locales are optional and follow the host application.

## Quick start

Requirements: PHP 8.4 or 8.5, Composer 2, Symfony 7.4 or 8.1+, Doctrine ORM 3, DBAL 3.10+ or 4.x, DoctrineBundle 2.14+ or 3.x, Twig, translation and assets. Symfony 8.0 is not in the supported dependency range. The [compatibility matrix](docs/verification.md) tests Symfony 7.4, 8.1 and 8.2; [database checks](docs/database-compatibility.md) cover SQLite and the specified MariaDB, MySQL and PostgreSQL versions. PHP mbstring is required for SQLite Unicode search.

In a **disposable development copy** of your existing application, use an approved local checkout of this repository:

```bash
composer config repositories.novora-user-center path /absolute/path/to/NovoraUserCenterBundle
composer require 'alkinbg/novora-user-center-bundle:@dev'
```

If your host uses Flex without the candidate recipe and its automatic post-update scripts require a fully configured container, perform this manual source installation with `--no-scripts`, complete the registration/configuration below, then rerun the host's normal Composer scripts. See [Flex installation](docs/wiki/Flex-Installation.md) for the separately tested inactive recipe; it is not yet a published Symfony contrib recipe.

Add the following entry to the existing `config/bundles.php` array if it is not already registered:

```php
Novora\UserCenterBundle\NovoraUserCenterBundle::class => ['all' => true],
```

Create `config/packages/novora_user_center.yaml`. Begin with one existing mapped property; replace the class and field with those in your application.

```yaml
novora_user_center:
    enabled: true
    user_class: App\Entity\User
    access_role: ROLE_USER_CENTER_ADMIN
    columns:
        email:
            label: Email
            searchable: true
            sortable: true
```

Import the core routes in `config/routes/novora_user_center.yaml`, choosing an unused administration prefix inside your existing authenticated firewall.

```yaml
novora_user_center:
    resource: '@NovoraUserCenterBundle/config/routes.php'
    prefix: /admin/user-center
```

Grant the dedicated role only to administrators allowed to read the entire configured directory. Leave the host's current user provider, firewall and role assignments in place. Enable Twig, the translator and asset support. Then:

```bash
php bin/console assets:install public
php bin/console lint:container
php bin/console debug:router novora_user_center_index
php bin/console router:match /admin/user-center/users --method=GET
```

Open `/admin/user-center/users` after signing in through your existing authentication flow. Verify anonymous and ordinary accounts cannot access either list or detail pages. The read-only directory needs no schema installation.

Use the [installation guide](docs/wiki/Installation.md) for a complete walkthrough, [Employee configuration example](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/employee.yaml) for a differently named model, and [existing YAML host fixture](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/minimal-host/README.md) to reproduce an independent installation with a pre-existing user table and administration route. Review [configuration](docs/wiki/Configuration.md) and [custom user models](docs/wiki/Custom-User-Models.md) before adding columns. Never configure credentials or confidential fields; no automatic discovery can determine what is safe to disclose.

## Modules

| Module | What it provides |
| --- | --- |
| [Directory and profiles](docs/index.md) | Explicit display fields, literal search, status filtering, sorting, pagination, customizable Twig UI |
| [Account actions](docs/wiki/Account-Actions.md) | Host-owned profile editing, native POST-only impersonation on Symfony 8.2+ |
| [Activity and presence](docs/wiki/Activity-and-Presence.md) | Recent authenticated activity, login/logout history, separate retained storage |
| [Password management](docs/wiki/Password-Management.md) | Reusable policy, opt-in self-service change, password activity hooks |
| [Password recovery](docs/wiki/Password-Recovery.md) | SymfonyCasts reset tokens, durable request queue, encrypted outbox and dedicated synchronous email transport |
| [Avatars](docs/wiki/Avatar-Management.md) | Initials, private image uploads, opt-in providers |
| [User lifecycle](docs/wiki/User-Lifecycle.md) | Explicit host commands for creation, delegated roles, activation, deactivation and confirmed deletion |
| [Managed sessions](docs/wiki/Session-Management.md) | Registry, expiry and revocation enforcement for a selected stateful interactive firewall |
| [Risk detection](docs/wiki/Risk-Detection.md) | Alert-only authentication observations, custom detectors and opt-in geolocation |
| [Security Center](docs/wiki/Security-Center.md) | Source-wide authorized dashboard with separate section grants |

The directory is read-only by default; optional writes and telemetry require explicit host integration. Recovery additionally needs SymfonyCasts ResetPasswordBundle, Symfony Mailer, Messenger, ext-sodium and host-verified transaction boundaries. Local image uploads need ext-gd. A custom directory can use LDAP, external APIs or another data source, but Doctrine remains a package dependency. The default directory and global Security Center are not tenant-scoped security solutions.

Not supplied: administrative password changes, general HTTP anomaly detection, automatic account blocking by risk signals, notification delivery or incident resolution.

## Try it locally

- [Full Symfony demo](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/demo/README.md): working form login, synthetic accounts, optional modules, real HTTP and browser regression tests. Local-only; never deploy the fixture to production.
- [Existing application integration](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/minimal-host/README.md): separate standard YAML host, existing schema and routes, no optional recovery packages.
- [HTML preview](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/preview.html): illustrative mock data, not a running Symfony application.

## Developer documentation

Development commands require the complete source checkout; Composer's distribution archive intentionally excludes the development fixtures and workflows. Use the canonical repository documentation and examples linked here.

[Handbook](docs/wiki/Home.md) · [Integration and production checklist](docs/wiki/Integration-Checklist.md) · [Configuration](docs/wiki/Configuration.md) · [Design and theming](docs/design.md) · [Troubleshooting](docs/wiki/Troubleshooting.md) · [Contributing](CONTRIBUTING.md)

The bundle ships a dependency-free scoped stylesheet, a standalone layout, host template overrides, per-column templates, light/dark/auto themes and English/Bulgarian translations. English is the reference catalogue. The host selects the request locale and should include English in its translator fallback list. See [Internationalization](docs/wiki/Internationalization.md) for configuration, overrides and contributing translations.

```bash
composer install
composer smoke
composer test
phpstan analyse --no-progress
php-cs-fixer fix --dry-run --diff
python3 tests/documentation.py
python3 tests/internationalization.py
```

PHPStan 2 and PHP CS Fixer 3 are standalone development tools, not runtime dependencies. See [verification](docs/verification.md), [database compatibility](docs/database-compatibility.md), [concurrency and performance](docs/concurrency-performance.md) and [UI accessibility](docs/ui-accessibility.md) for the actual test scopes and limitations.

## Security and release status

Read [SECURITY.md](SECURITY.md) before enabling modules. The [internal security review](docs/security-audit.md), CI and synthetic host tests are useful evidence, not independent human certification. Do not expose this development snapshot in production. Review authorization, transaction boundaries, schema changes, logging, privacy, retention and operations in your real host. See the [roadmap](docs/roadmap.md) and [release gates](docs/maintainers.md).

## License

MIT. See [LICENSE](LICENSE) and [third-party notices](THIRD_PARTY_NOTICES.md).
