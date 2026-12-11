# Contributing

Keep changes focused. Start with an issue or a small PR. Run `composer smoke` and `composer test`. Add a regression test for behavior changes. For security concerns, follow `SECURITY.md`. Do not include real user data or secrets. Use the architecture and design guides under `docs/` and keep unsupported features clearly documented.

## Quality checks

Use the standalone PHPStan 2.x and PHP CS Fixer 3.x tools (not runtime dependencies). Run `phpstan analyse --no-progress` and `php-cs-fixer fix --dry-run --diff` before submitting changes. To format code locally, run `php-cs-fixer fix`. With Xdebug or PCOV enabled, run `vendor/bin/phpunit --coverage-text --coverage-clover=build/coverage/clover.xml --coverage-html=build/coverage/html`. The quality workflow uploads coverage as an artifact; a coverage percentage is not a substitute for targeted regression tests.

Run `python3 tests/documentation.py` when changing the versioned handbook. Test the [existing YAML host](examples/minimal-host/README.md) for manual installation changes and the actual [demo application](examples/demo/README.md) for optional module integration. See the [UI browser checks](docs/ui-accessibility.md) for accessibility and responsive changes. Never use real credentials or customer data in demos or CI.

For Flex recipe changes, verify the compiled endpoint using `python3 tests/flex-recipe.py` and run the [disposable Flex lifecycle test](docs/wiki/Flex-Installation.md). Do not publish a recipe or a version tag from a test.
