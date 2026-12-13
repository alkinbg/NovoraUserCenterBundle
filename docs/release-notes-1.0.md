# Novora UserCenter 1.0.0

Release preparation date: 13 December 2026. See the [release record](release-readiness.md) and [GitHub releases](https://github.com/alkinbg/NovoraUserCenterBundle/releases) for publication status.

## Overview

Your user model. Your rules. Your interface.

Novora UserCenter is a configurable user administration and account security bundle for existing Symfony applications. Start with a read-only user directory and profile, using your application's own mapped user entity or directory adapter. No mandatory User base class, trait, user-table migration, JavaScript build system, or external identity provider is required.

### What's included

- Search, sorting, numbered pages, optional [ID-based navigation](wiki/Configuration.md#optional-keyset-pagination) without a total count, explicit display-field allowlists and profile views.
- Responsive, customizable Twig layouts, light/dark/auto themes, English-first documentation and English/Bulgarian translation catalogues.
- Optional host-owned editing and account lifecycle operations, password change and recovery, avatars, activity and presence, managed sessions, alert-only authentication risk detection and Security Center.
- Explicit authorization and scope boundaries. Optional native impersonation requires Symfony 8.2 or newer within supported dependency constraints.
- Local candidate Symfony Flex recipe starts inactive. Installation does not grant roles or change the host's user schema.

### Compatibility

PHP 8.4 or 8.5; Symfony 7.4 or 8.1+ within the Composer constraints (Symfony 8.0 is excluded); Doctrine ORM 3, DBAL 3.10+ or 4.x and DoctrineBundle 2.14+ or 3.x. See [verification](verification.md) and [database compatibility](database-compatibility.md) for tested versions.

Host applications remain responsible for their own authentication, access scope, lifecycle policy, transaction boundaries, personal data and deployment. Use the [integration checklist](wiki/Integration-Checklist.md) and [security policy](../SECURITY.md) before enabling any optional module. The package is not an identity provider or a security certification.

### Installation once indexed by Packagist

```bash
composer require alkinbg/novora-user-center-bundle:^1.0
```

Follow the [manual installation guide](wiki/Installation.md). The public Flex recipe requires separate approval.

### Deployment checks

Install bundle assets and compile the host asset map as the deployment account that owns the generated directories. Warm the cache used by the web runtime, including any separate container mount. Check login and the directory with an authorized account, verify access denial for other users and rehearse rollback before rollout.

## Approval record (maintainer-only; keep sensitive evidence private)

- [x] Maintainer confirmed acceptance in two real applications.
- [x] Maintainer confirmed the independent human security review.
- [x] Maintainer confirmed operations, load and manual accessibility checks.
- [ ] Release-blocking findings resolved and affected tests rerun.
- [ ] Maintainer confirms public API/compatibility, scope, known limitations and [third-party notices](../THIRD_PARTY_NOTICES.md).
- [ ] Final version/date and support/security status recorded in README, SECURITY and CHANGELOG, without setting a fixed Composer version field.
- [ ] All seven CI groups pass on the final release commit (not only on a prior development snapshot).
- [ ] Exact approved release commit, tag and matching English release notes reviewed before publication.

Record the accepted commit SHA, CI run references, reviewer approval date and the final supported scope before publishing. See [release readiness](release-readiness.md) for the ordered publication procedure. A release candidate is distinct from a stable release, and must be described as such.

## After publication

- [ ] Verify the actual Packagist distribution reference in clean hosts.
- [ ] Submit and verify the public Flex recipe separately.
