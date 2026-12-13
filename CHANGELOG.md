# Changelog

All notable changes are documented here. This project intends to follow [Semantic Versioning](https://semver.org/) after its first stable release.

## [Unreleased]

### Added

- Optional ID-based keyset pagination for the Doctrine directory. The default remains numbered pages with a total count.

- Release distribution rehearsal: validate the committed Git export, exclude development files and install the exact ZIP into both the read-only host and full demo on Symfony 7.4 and 8.2. No package is published or tagged by the rehearsal.

- English-first public presentation, translation catalogue parity and placeholder checks, real Symfony fallback/override and recovery template tests, and a curated English browser screenshot artifact. Bulgarian remains a fully supported additional locale.

- Symfony Flex 1.0 candidate recipe and real Composer/Flex lifecycle CI for Symfony 7.4 and 8.2. The recipe registers the bundle and creates two Novora-owned inactive configuration files; no route, role, user model, schema, secret or optional security module is enabled automatically. Existing manual configurations remain enabled by default; enabled: false is reserved for an unconfigured installation.

- Step-by-step manual integration guide, module/operations checklist, versioned documentation link checks and a separate conventional Symfony YAML host fixture that installs the bundle after seeding the existing user table and route.

- Browser accessibility CI for the installed demos in Chromium and Firefox, including English/Bulgarian, light/dark/auto themes, desktop/mobile layouts, keyboard interactions, axe scans and synthetic screenshots.

- Independent-process concurrency regression scenarios for presence, risk deduplication, session revocation, outbox leases and host-serialized recovery; measured directory projection and presence lookup on 100,000 synthetic accounts in server CI.

- Cross-database compatibility CI for MySQL 8.4, MariaDB 11.4 and PostgreSQL 18 with DBAL 3.10 and 4.x, exercising the real stores and SymfonyCasts ORM recovery persistence.
- Reject non-canonical directory ID aliases and NUL bytes in directory IDs and search terms consistently across database collations.

- Read-only user directory and profile with explicit field configuration.
- Doctrine ORM adapter and a replaceable directory contract.
- Server-side search, sorting, status filtering and pagination.
- Responsive, customizable Twig UI and scoped design tokens.
- English and Bulgarian translations.
- Test fixtures, CI matrix, and contributor documentation.
- PHPStan and PHP CS Fixer configurations, test coverage artifacts, and a local Symfony demo with an HTTP smoke test.

- Opt-in host-owned profile editing and native Symfony 8.2+ impersonation controls with an exit banner.

- Opt-in presence tracking and authentication/impersonation history with isolated DBAL storage, dedicated permissions and retention tools.

- Reusable Symfony password constraints, optional self-service password change, and password history summaries with explicit recovery hooks.

- Optional avatar presentation with initials, private normalized uploads, custom providers and opt-in Gravatar.

- Independently enabled user creation, role management, activation, deactivation and confirmed deletion through a host-owned lifecycle handler, with activity events.

- Optional complete password recovery with SymfonyCasts token lifecycle, async Messenger requests, canonical HTTPS links, HTML/plain-text mail templates, shared policy and retained events.

- Optional managed stateful browser sessions, approximate client/device labels, idle and absolute expiry, scoped individual/bulk revocation and registry maintenance.

- Optional alert-only authentication risk engine with keyed correlations, bounded retention, configurable thresholds and scores, custom detectors, optional geolocation and impossible-travel estimates.

- Optional read-only Security Center with account, presence, session and risk summaries, bounded activity and alert lists, period/severity filters, account drill-down, section permissions and responsive themed templates.

### Changed

- Avoid redundant counts for complete first pages, batch scoped activity lookups and retention writes, and support large directory page numbers.

- Separate optional lifecycle form adapters from typed command handlers; consolidate common directory request authorization. Existing pre-release lifecycle integrations must supply a form adapter and accept immutable commands instead of Symfony FormInterface objects.

### Security

- Recheck recovery request expiry under lock and keep external password breach checks outside the transaction. Apply private response headers consistently across bundle controllers and security events.

- Recovery delivery workers no longer report committed completion when their outbox lease has been reclaimed before acknowledgement.

- Recovery delivery requires a dedicated synchronous mail transport and a non-null acceptance result. Token persistence now explicitly selects a connection-aware SymfonyCasts repository; the recovery persistence adapter rejects mismatched DBAL connections and ambient transactions. Existing pre-release recovery integrations must update the handler, repository and configuration; no schema change is required by this follow-up.

- Dedicated access role and fully authenticated session required.
- Access denied during impersonation.
- Separate edit and impersonation permissions, explicit host target policy, named forms, CSRF and a dedicated POST switch route. No GET fallback.
- Private, non-cacheable responses and explicit display-field allowlist.

No production release or security certification is implied by this changelog.
