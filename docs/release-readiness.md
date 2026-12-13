# Release readiness: version 1.0

On 13 December 2026 the maintainer confirmed the four review areas below for 1.0.0. Detailed evidence stays private. The release PR starts from [fd11edc](https://github.com/alkinbg/NovoraUserCenterBundle/commit/fd11edcc830751d4feb388f4d6a5d15a76517f4f). Record the final merged SHA and its seven successful workflows before tagging.

## Verified baseline

The [main baseline 44e04ee](https://github.com/alkinbg/NovoraUserCenterBundle/commit/44e04eee06dd8e9284dcb8757fbe47ff030f95a1) passed all seven workflow groups:

| Evidence | Scope |
| --- | --- |
| [Compatibility](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48999505998) | Five PHP/Symfony dependency combinations |
| [Quality](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48999505944) | Static analysis, style, PHPUnit, separate SMTP regression and installed HTTP demos |
| [Database and concurrency](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48999505923) | Server/DBAL compatibility, bounded independent-process races and directory measurements |
| [Browser accessibility](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48999505921) | Chromium/Firefox, English/Bulgarian, responsive and themed views |
| [Documentation and integration](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48999505883) | Versioned documentation and existing synthetic YAML host |
| [Flex installation](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48999505929) | Candidate recipe and actual Flex installation/activation/removal |
| [Release distribution](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48999505928) | Exact Composer ZIP installation in read-only and full-demo hosts |

These results apply only to that commit, not this documentation revision or a later release commit. Check the current commit's runs before publication. The SMTP regression runs separately from the ordinary PHPUnit suite. Historical metrics remain in [verification](verification.md).

## Real-host pilot evidence (11 December 2026)

- Host A: an existing Symfony 8.1 application with a custom Doctrine employee model, integer identifiers, host-owned administrative authorization and a separate external account type. The pinned development snapshot was installed in a disposable copy using synthetic SQLite data. The read-only HTTP integration passed one functional test with 72 assertions; existing locked packages, routes, fixture rows and table list were preserved. The audit reported no security vulnerability advisories. This is automated acceptance evidence, not an independent review or live deployment. The host's separate baseline browser regression remains outside the scope of the bundle.
- Host B: an existing Symfony 8.1 application using a different user model and a PostgreSQL test database. Composer installation of the pinned candidate preserved the host's locked dependencies. The container and asset checks passed, and the read-only functional test passed one test with 94 assertions on synthetic PostgreSQL data, including scoped soft-delete filtering and host authorization. The overall pilot remains red because the host dependency audit reported existing advisories affecting 19 packages; those require remediation before live integration. Functional success is not a waiver of the audit.

Both pilots use real application source trees in disposable test copies, not real user data. The first host's successful automated result does not complete the independent real-host review gate. No production service or schema was changed. Additional evidence, including manual accessibility, rollback and any enabled optional modules, must be reviewed by the maintainers through an appropriate private channel. No host identities or private logs are published here.

## Additional host verification (13 December 2026)

A third application pinned the exact development commit 44e04ee. The host maintainer confirmed the integrated directory and profile after deployment. The host supplies its own directory adapter, Twig overrides, authorization and subscription data. Its integration tests cover administrator login, restricted access, profile sections and navigation. This evidence covers the configured directory integration only. The optional credential, lifecycle and session modules require separate acceptance.

## Maintainer confirmations on 13 December 2026

| Review | Evidence to record privately | Status |
| --- | --- | --- |
| Independent security | Reviewer, reviewed SHA, enabled modules, findings and retest results | Confirmed by maintainer |
| Real hosts | Two independent host sign-offs with dependency audit results and access checks | Two hosts confirmed. The historical Host B audit above remains unresolved in this record |
| Operations | Representative workloads, concurrency, rollback, and worker and mail checks where applicable | Confirmed by maintainer |
| Accessibility | Keyboard and screen reader results, physical device, browser and unresolved issues | Confirmed by maintainer |
| Maintainer | Supported interfaces and versions, license notices, final release notes, final SHA and CI links | Pending |

Record reviewer decisions against the exact code examined. Recheck affected areas after any runtime change. Keep host identities, private reports and logs out of the public record.

## Distribution rehearsal

The [Release distribution workflow](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/release-distribution.yml) adds an actual Composer ZIP installation on Symfony 7.4 and 8.2. It builds from the committed Git tree using export-ignore, verifies the runtime files against that tree, rejects development files and creates temporary Composer repository metadata for a simulated 1.0.0. It installs the same ZIP into the existing read-only host and the complete demo and executes their real integration tests. No GitHub release, actual version tag, Packagist listing or public Flex recipe is created.

The rehearsal is not a test of the public Packagist index or GitHub-generated archive endpoint. Those checks require actual publication.

## Release requirements

- Independent human security review, including review of scope, host authorization, credential and lifecycle serialization, token/outbox transactions, session coverage and operational privacy. See [security audit](security-audit.md).
- Security and configuration review in two real host applications, with documented host-specific results and the [integration checklist](wiki/Integration-Checklist.md). The two synthetic demo/fixture types are useful but do not count as external host acceptance.
- Production-specific concurrency and load review, distributed session storage, mail transport and worker operation where those features are enabled. See [concurrency evidence](concurrency-performance.md).
- Manual accessibility review, screen readers and representative physical devices. Automated browser checks do not certify WCAG compliance.
- Maintainer acceptance of the final commit, compatibility promises, license notices and release notes. Do not waive these gates just because CI passes.

## Publication procedure after gates pass

Use the [1.0 release notes and approval record](release-notes-1.0.md). This is preparation only; it is not permission to tag or publish.

1. Confirm the final commit and current successful CI; review the independent reports privately, record the accepted commit and approve the release. Preserve the package name `alkinbg/novora-user-center-bundle`.
2. Verify the changelog under the actual approved version/date and update README/security/support statements. If release readiness requires a prerelease, explicitly approve its scope and communicate it as such.
3. Tag the exact approved commit using the chosen Semantic Versioning tag and publish matching English release notes. Do not put a fixed version field into composer.json. Do not publish a stable release from this rehearsal.
4. Sign in to [Packagist](https://packagist.org/), confirm the vendor namespace/ownership and [submit](https://packagist.org/packages/submit) the repository URL `https://github.com/alkinbg/NovoraUserCenterBundle`. Configure authenticated GitHub integration for package updates. Never store an API token in the repository or paste it into a public issue.
5. In a clean host, verify the version is visible and install the actual approved version from Packagist using Composer's default repository and prefer-dist. Repeat the read-only and optional-module acceptance checks. Confirm the downloaded reference matches the approved commit.
6. Submit the reviewed [Flex candidate](wiki/Flex-Installation.md) to Symfony recipes-contrib after the package/version is available. Verify the accepted public recipe separately. Until then, use the manual instructions; a local endpoint is not official recipe availability.

If any mandatory gate fails, retain development status, fix the problem and repeat the relevant verification. Do not move an already published tag or silently replace a release. Follow a new-version advisory/patch process when appropriate.

See [maintainer instructions](maintainers.md) and [SECURITY.md](../SECURITY.md).
