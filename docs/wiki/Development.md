# Development and contributing

Clone the [repository](https://github.com/alkinbg/NovoraUserCenterBundle), install Composer dependencies and run the test suite:

```bash
composer install
composer validate --strict --no-check-lock
php tests/smoke.php
vendor/bin/phpunit --display-deprecations
composer audit
phpstan analyse --no-progress
php-cs-fixer fix --dry-run --diff
```

The smoke checks are dependency-free. The PHPUnit suite includes input validation, controller authorization, SQLite-backed ORM fixtures, real Twig templates, and Symfony Kernel/firewall integration. CI targets the maintained Symfony branches and includes a lowest-dependency job.

Use PHP strict types, PSR-4 namespaces, Symfony conventions, immutable DTOs where appropriate and explicit dependency injection. Keep changes small, write English documentation and commit messages, preserve host contracts, and add regression tests.

See [contributing](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/CONTRIBUTING.md), [development rules](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/AGENTS.md), [verification status](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/verification.md) and [CI](https://github.com/alkinbg/NovoraUserCenterBundle/actions).

[Back to home](Home.md)

The independent quality workflow runs PHPStan, coding-standard checks, coverage generation, and a real installation in the local Symfony demo. See [the demo guide](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/demo/README.md) for local setup.
