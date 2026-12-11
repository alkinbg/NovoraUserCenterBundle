# Symfony Flex installation

The repository contains a 1.0 candidate recipe, not an accepted recipe in Symfony's official/contrib index. There is no stable Packagist release yet. The manual [installation](Installation.md) remains available and does not require the Flex plugin.

## What the candidate does

Flex registers NovoraUserCenterBundle in the existing bundles array. It copies only:

- config/packages/novora_user_center.yaml — explicitly disabled, with commented examples of a user model and fields.
- config/routes/novora_user_center.yaml — a commented, inactive route import.

It never guesses the User entity, adds a role, edits security.yaml, changes the host login/provider, writes data, creates tables, sets secrets, installs optional recovery dependencies, or starts workers. The usual host-owned Composer auto-scripts may still publish public bundle assets. No Novora operational controllers, listeners, commands or authorization services are registered when inactive.

The default for existing manually configured applications remains enabled: true. An enabled configuration still requires a real mapping or adapter and nonempty columns. The inactive flag is reserved for the unconfigured installation; combining it with an existing directory mapping or enabled modules is rejected. This is not a runtime kill switch. In particular, never disable managed-session enforcement without the coordinated invalidation described in [Session Management](Session-Management.md), or leave recovery workers running against removed configuration. Do not import any Novora routes in inactive mode.

## Rehearse the actual lifecycle

The [Flex workflow](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/flex-installation.yml) serves the committed [compiled recipe](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/recipes/flex) over a loopback-only HTTP endpoint in the disposable existing YAML host. The fixture explicitly allows the real symfony/flex plugin, uses a dedicated temporary Composer home/cache, and opts in to this candidate only. It simulates package version 1.0.x-dev in the path repository; it never creates a tag or publishes a package.

Run from the bundle root with PHP 8.4+, Composer 2, SQLite PDO, mbstring, Python 3 and curl:

```bash
python3 tests/flex-recipe.py
SYMFONY_VERSION='7.4.*' bash examples/minimal-host/tests/flex-install.sh
SYMFONY_VERSION='8.2.*' bash examples/minimal-host/tests/flex-install.sh
```

The test seeds the existing application before requiring Novora, checks the actual Flex lock recipe version/ref and copied files, and runs standard Symfony cache/assets Composer auto-scripts. It verifies inactive container and route behavior, unchanged versioned host configuration and database (Symfony regenerates its own reference.php/schema.json metadata), then explicit read-only activation and standard Composer removal. After removal it checks the bundle and recipe lock entries, configuration files and published assets are absent, while the original routes, registered host bundles, host files and database still work. These are synthetic host tests, not independent production deployments.

## Activate after installation

Once an actual recipe is available and reviewed, Composer may offer to execute it. Review and consent to the particular recipe; never globally trust unrelated contrib recipes. Before accepting a recipe in an existing project, check that its two destination filenames are unused. If you already have Novora configuration, use the manual integration path or back up and deliberately migrate your files. Flex can track pre-existing destinations even when it skips copying them and may remove them later; do not force a recipe onto an existing installation. Keep your application and lock files in version control.

On the first install, inspect the recipe's config and the host firewall. Replace the inactive configuration with your own explicit mapping, for example:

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

Use only real mapped, approved fields. Uncomment the route import, using an unused admin prefix. Do not grant the role broadly. Run the normal host cache warmup and the verification commands in the [installation guide](Installation.md), including real anonymous, ordinary and administrator requests. Enable optional modules only after the [integration checklist](Integration-Checklist.md).

## Remove a read-only installation

In a reviewed development/staging checkout, commit or back up the recipe-owned files, including edits, and check symfony.lock. Remove host-owned route imports, service references, Twig references and configuration overlays that depend on the bundle as part of the same deployment. For a clean recipe-managed installation with only the directory active, normal removal is:

```bash
composer remove alkinbg/novora-user-center-bundle
php bin/console lint:container
php bin/console debug:router
```

Flex unregisters the bundle and may remove both recipe-owned files **even when they have been edited**. Do not put unrelated host routes or configuration in those files. In an application using the usual assets:install auto-script, Symfony removes obsolete bundle assets; otherwise review and remove only the Novora asset directory, never unrelated assets. Review the Composer/recipe lock diffs and verify your original application. Manual installations must remove their own configuration/import/registration as well. If the recipe cannot be retrieved or the lock is inconsistent, use the host's reviewed manual removal procedure rather than forcing recipe reinstallation.

For optional modules, coordinate shutdown, retention, workers, credential and session invalidation first. Composer removal is not a data erasure or schema migration mechanism. It must not be used as a shortcut to disable session enforcement. Never automatically delete the user table, telemetry, token tables, outbox records or avatar storage. Follow the module-specific removal and rollback procedures in the [integration checklist](Integration-Checklist.md).

## Release boundary

The source [recipe directory](https://github.com/alkinbg/NovoraUserCenterBundle/tree/main/recipes/alkinbg/novora-user-center-bundle/1.0) is ready for separate review and submission after a real package version is available. The local/custom endpoint is used to prove the Flex install/removal protocol; recipe-upgrade archives and official contrib distribution are not verified. See [Symfony Flex private recipe documentation](https://symfony.com/doc/current/setup/flex_private_recipes.html) and [contrib recipe guidelines](https://github.com/symfony/recipes-contrib). Production and external publication remain separate release gates.

[Back to home](Home.md)
