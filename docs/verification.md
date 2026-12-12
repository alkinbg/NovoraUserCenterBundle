# Verification status

## Current verified release-readiness baseline (phase 24)

[main b1c9635](https://github.com/alkinbg/NovoraUserCenterBundle/commit/b1c96354724ea7272ab8936df4d7793c9d87ab32) passed seven workflow groups. See [release readiness](release-readiness.md) for links, current real-host pilot evidence and pending acceptance gates. Results apply only to the referenced tree. No release or production certification is implied.

## Historical verified baseline (phase 21)

[main 2a0ff62](https://github.com/alkinbg/NovoraUserCenterBundle/commit/2a0ff62a1c0cba3ed6c982186d5f01175c8b37c7) has the same tree as the successfully checked PR #26 head. [Compatibility CI](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48753086758) passed all five dependency jobs. [Quality](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48753086666) passed static analysis, style, 274 PHPUnit tests / 1558 assertions (76.03% line coverage, one deprecation and the SMTP test skipped in the normal suite), the separate real SMTP regression and both installed HTTP demos. [Database compatibility](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48753086745) passed six server/DBAL jobs, including bounded concurrency and directory performance fixtures. [Browser accessibility](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48753086692) passed all four configurations, 352 rendered views with zero automated findings.

These are results for a particular checked tree, not live status or production certification. Consult the current [workflow runs](https://github.com/alkinbg/NovoraUserCenterBundle/actions) after any change. Remaining limits include independent human security review, real host authorization and write concurrency, production load and operations, Safari/physical-device/screen-reader review, and actual release/recipe verification. See the [integration checklist](wiki/Integration-Checklist.md). The separate [Documentation and integration workflow](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/documentation.yml) exercises the manual installation in an existing YAML-configured synthetic host and validates versioned handbook links.

## Historical development record

The following entries preserve early failures and results at their original scope; they are not the current release-readiness status.

Local development environment: PHP 8.4 CLI. Composer and the SQLite PDO driver are unavailable, and network DNS resolution for getcomposer.org failed. Dependency-free smoke checks and PHP lint are executed locally. The PHPUnit integration, controller and actual Twig tests are authored but not executed here. The configured GitHub Actions workflow must run before publishing; do not interpret an authored test as a passing test.

The preview uses synthetic data and separate browser checks. It is not evidence that Symfony integration, ORM behavior or access control works in a deployed application.

Local results: 21 dependency-free PHP checks passed. All PHP source and test files passed syntax checking. Chromium verified preview filtering, sorting, pagination, profile navigation, theme/accent switching, and viewport overflow at 390 px. The standalone preview was inspected visually on desktop and mobile.

The repository foundation updates (routing attributes, prefixed configuration, CI matrix and documentation) need a fresh CI run. The earlier local results do not establish that the revised snapshot passes all tests.

## First GitHub CI run

[Foundation commit CI](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48571358772): Composer validation, dependency installation, PHP syntax checks and all 21 smoke checks passed in all five matrix jobs. The PHPUnit run failed: four jobs needed native lazy objects for their standalone ORM fixture, and the lowest-dependency job reported leaked exception handlers in its Kernel tests. The test configuration now opts into native lazy objects when supported and includes Symfony Runtime as a development dependency, so FrameworkBundle does not replace PHPUnit's handlers. Full verification requires the new CI results; no check has been suppressed.

[Second CI run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48571855919): all five PHPUnit jobs passed their assertions (including real firewall tests). The four highest-dependency jobs completed successfully. The lowest-dependency job failed Composer audit because DoctrineBundle 2.13 required the abandoned doctrine/cache package. The minimum DoctrineBundle version has therefore been raised to 2.14; the dependency audit remains mandatory. The lowest-dependency job also reported PHP deprecations originating in vendor packages. These are visible in the logs and are not suppressed; they are not yet a clean dependency baseline.

[Third CI run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48572107672): four highest-dependency jobs passed; all 17 tests also passed in the lowest-dependency job, but the audit still reported doctrine/cache. Review of the upstream Composer manifests confirmed that DBAL 3.8.2 independently requires doctrine/cache, while DBAL 3.10.0 does not. The minimum DBAL version is now 3.10. The full audit remains mandatory; the new CI results determine whether the revised dependency floor passes.

[Fourth CI run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48587471339): all five matrix jobs succeeded, including Composer audit. The 21 smoke checks and 17 PHPUnit tests passed. The lowest-dependency job still reported 29 vendor deprecations. No advisories or abandoned packages were reported. The new quality checks and installed demo have their own acceptance gates; see the associated pull request for their results.

[Initial quality run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48588968425): PHPStan level 6 and the installed Symfony demo passed. PHPUnit reported 17 tests, 56 assertions and 84.38% line coverage. PHP CS Fixer identified two formatting changes; these have been addressed. The expanded HTTP and contract tests require a new successful run.

## Presence and security activity

[Initial compatibility run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48595101232): all five dependency configurations passed. [Initial quality run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48595101116): both installed Symfony HTTP demos passed; 63 PHPUnit tests and 136 assertions passed, with 65.20% line coverage. PHP CS Fixer passed. PHPStan flagged an overly narrow firewall-list annotation, which has been corrected without removing runtime validation. Additional focused listener and configuration tests are included in the follow-up commit. See the pull request for final verification.

## Password management

[Initial compatibility run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48621523709): all five dependency configurations passed. [Initial quality run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48621523701): both real HTTP demos passed; 87 PHPUnit tests, 180 assertions and 73.16% line coverage. PHP CS Fixer passed. PHPStan flagged the unconstrained strength property type; the validated property now declares its precise score range. The follow-up also resolves the login destination before persistence and checks that invalid form responses do not reflect credentials. See the pull request for final verification. No live external breach check or end-to-end forgotten-password flow has been tested.

## Avatar management

[Initial compatibility run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48624453749): all five dependency configurations passed. [Initial quality run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48624453753): PHPStan level 6 and both real HTTP demo jobs passed; 108 PHPUnit tests, 235 assertions and 72.92% line coverage. PHP CS Fixer identified one quoting-style difference in a test. The follow-up corrects the formatting and adds targeted upload, PNG, authorization and rate-limit tests. Gravatar URL generation is tested offline; no real external user data or network requests to Gravatar are used. See the pull request for final verification.

## User lifecycle and role management

[Initial compatibility run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48647525346): all five dependency configurations passed. [Initial quality run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48647525126): both installed Symfony HTTP demos passed; 135 PHPUnit tests and 318 assertions passed, with 76.74% line coverage. PHP CS Fixer passed. PHPStan reported three redundant nullsafe accesses inside null coalescing expressions and one redundant type check in the lifecycle voter. These are corrected without suppressing analysis or weakening authorization; the next CI run verifies the result. The demo protects all privileged accounts, rather than implementing a general last-administrator counting algorithm. The host must enforce its own invariants transactionally and handle dependent data and session revocation. No concurrent multi-node or external host integration has been verified.

## Complete password recovery

[Initial compatibility run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48650945567): all five dependency configurations passed. [Initial quality run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48650945531): PHPStan level 6 and 158 PHPUnit tests with 370 assertions passed (69.90% line coverage). Both demo jobs failed during syntax checking of the modified demo kernel, and PHP CS Fixer reported one whitespace difference. The follow-up corrects the demo configuration and formatting, and adds focused tests for the actual recovery controller. See the pull request for final verification. Real SMTP delivery and concurrent multi-node production integration are not tested.

[Second compatibility run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48651368135): all five configurations passed. [Second quality run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48651368065): PHPStan and PHP CS Fixer passed; 166 tests and 414 assertions passed (77.28% line coverage). The installed demos passed the previous modules and reached recovery, but the security exception listener translated an anonymous invalid-CSRF denial into a login redirect. The public recovery form now throws an HTTP 403 exception directly. The following run verifies that behavior.

## Managed sessions

[Initial compatibility run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48656891511) and [initial quality run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48656891457): the first full test pass identified a duplicate translation unit ID (718) in the two XLIFF catalogs. Static analysis and formatting passed. The duplicate ID is corrected and both catalogs checked for unique unit IDs. See the pull request for final verification. The session registry requires a dedicated stateful interactive firewall, consistent storage and session locking; real multi-node, other database/session handler and visual browser verification remain outstanding.

## Authentication risk monitoring

[Initial compatibility run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48658688225): all five dependency configurations passed. [Initial quality run](https://github.com/alkinbg/NovoraUserCenterBundle/actions/runs/48658688130): both installed Symfony HTTP demos passed; 209 PHPUnit tests with 610 assertions passed (75.42% line coverage). PHPStan rejected the overly narrow PHPDoc list type on a constructor that intentionally validates arbitrary array keys at runtime. The follow-up corrects the contract and adds a regression test for associative firewall configuration. See the pull request for final verification. Geographic rules use synthetic location fixtures; no real GeoIP provider, general HTTP traffic monitoring, concurrent distributed event delivery, production database performance or independent security review is verified.
