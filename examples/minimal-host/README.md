# Existing Symfony host — manual installation fixture

This is a conventional YAML-configured Symfony application used exclusively for integration tests. Before the test installs Novora, it already has a Doctrine Employee model with a string primary key, a different login identifier, an authenticated HTTP Basic firewall, three synthetic accounts and a GET/POST /admin/users route. The baseline intentionally has no Novora package or optional recovery dependencies. This is not a deployable user application.

From the Novora repository root, with PHP 8.4+, Composer 2, SQLite PDO and mbstring available:

```bash
bash examples/minimal-host/tests/install.sh
# Or test the specific host kernel branches:
SYMFONY_VERSION='7.4.*' bash examples/minimal-host/tests/install.sh
SYMFONY_VERSION='8.2.*' bash examples/minimal-host/tests/install.sh
```

The script copies this fixture into a new temporary directory, generates local synthetic secrets, installs the original host and seeds its SQLite database, then checks the original firewall and administration route. It installs the bundle using the manual path-repository instructions, registers it in the existing bundles array, copies the versioned [Employee configuration](../employee.yaml) and [route import](../routes.yaml), and runs the documented console commands. It exercises the real Symfony Kernel and security/Doctrine stack using synthetic requests (no external HTTP server). It verifies anonymous/ordinary denial, administrator access, literal Unicode search, disabled status filtering, exact stable IDs, read-only defaults, the existing GET/POST route, CSS installation, absent optional/dev dependencies and identical existing database schema and rows. Only the disposable copy is removed on exit.

The full [demo](../demo/README.md) separately covers stateful form login, optional modules and actual HTTP/browser tests. This fixture uses HTTP Basic solely to exercise the read-only directory with an independent, stateless host. Do not reuse its synthetic credentials, fixture firewall or test settings in production. Neither fixture replaces independent production-specific host verification.

See the [installation guide](../../docs/wiki/Installation.md) and [documentation workflow](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/documentation.yml).
