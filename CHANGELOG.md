# Changelog

All notable changes are documented here. This project intends to follow [Semantic Versioning](https://semver.org/) after its first stable release.

## [Unreleased]

### Added

- Read-only user directory and profile with explicit field configuration.
- Doctrine ORM adapter and a replaceable directory contract.
- Server-side search, sorting, status filtering and pagination.
- Responsive, customizable Twig UI and scoped design tokens.
- English and Bulgarian translations.
- Test fixtures, CI matrix, and contributor documentation.
- PHPStan and PHP CS Fixer configurations, test coverage artifacts, and a local Symfony demo with an HTTP smoke test.

### Security

- Dedicated access role and fully authenticated session required.
- Access denied during impersonation.
- Private, non-cacheable responses and explicit display-field allowlist.

No production release or security certification is implied by this changelog.
