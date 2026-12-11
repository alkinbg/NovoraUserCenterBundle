# Repository maintenance

## GitHub metadata

- Name: NovoraUserCenterBundle
- Description: Configurable user administration and account security for Symfony, without changing your user model.
- Homepage: the published wiki or documentation site, once available.
- Topics: symfony, symfony-bundle, php, doctrine, user-management, user-administration, authentication, account-security, twig, open-source.
- License: MIT (LICENSE and Composer SPDX identifier).

Keep Issues and Wiki enabled. Enable Discussions if a community develops. Consider private vulnerability reporting, and protect the main branch with reviewable pull requests and passing CI. Actual settings are maintained in GitHub; these files do not activate them.

## Wiki

Versioned source pages are in [docs/wiki](wiki/Home.md). GitHub stores its Wiki in a separate Git repository. The maintainer must enable Wiki and create the initial Home page in the web interface before that repository exists. See [GitHub's documentation](https://docs.github.com/en/communities/documenting-your-project-with-wikis/adding-or-editing-wiki-pages).

To publish the prepared Markdown pages, run the following from the main repository checkout with authenticated Git access:

```bash
git clone https://github.com/alkinbg/NovoraUserCenterBundle.wiki.git /tmp/NovoraUserCenterBundle.wiki
# Convert source-relative handbook links to the Wiki's page URLs.
for page in docs/wiki/*.md; do
    sed -E 's#\]\(([A-Za-z-]+)\.md\)#](https://github.com/alkinbg/NovoraUserCenterBundle/wiki/\1)#g' "$page" > "/tmp/NovoraUserCenterBundle.wiki/$(basename "$page")"
done
git -C /tmp/NovoraUserCenterBundle.wiki diff
git -C /tmp/NovoraUserCenterBundle.wiki add -- '*.md'
git -C /tmp/NovoraUserCenterBundle.wiki diff --cached
git -C /tmp/NovoraUserCenterBundle.wiki commit -m "docs: publish Novora UserCenter handbook"
git -C /tmp/NovoraUserCenterBundle.wiki push
```

Review the staged diff before committing, especially if wiki pages already exist. The command does not delete unrelated pages. Keep docs in the main repository as the canonical source and review synchronization changes with every milestone.

## Flex recipe

The candidate for version 1.0 is under [recipes/alkinbg/novora-user-center-bundle/1.0](../recipes/alkinbg/novora-user-center-bundle/1.0). The [compiled endpoint](../recipes/flex/index.json) is a testable, custom-repository candidate, not an approved Symfony contrib recipe. Keep the candidate version aligned with the actual published package. The test only overrides the fixture's path repository version; it does not create a release. Source, generated manifest and endpoint consistency are checked by `python3 tests/flex-recipe.py`. After committing changes to the source recipe, run `python3 tests/flex-recipe.py --write` and commit the regenerated endpoint. Consult [Symfony's recipe guidelines](https://github.com/symfony/recipes-contrib) before submitting the minimal manifest, YAML files and post-install output to the separate contrib repository. Do not submit a recipe for a package version that is not available. Verify the actual published package and accepted recipe in a clean Flex project after publication; local endpoint tests do not establish that the public index offers the recipe. No external recipe PR or release is created by the test workflow.

## Distribution rehearsal

Run `SYMFONY_VERSION='7.4.*' bash tests/release-package.sh` and repeat for `8.2.*` from a clean source checkout. This verifies a Git export with the actual export-ignore rules, then installs that exact ZIP into the existing read-only host and full optional-module demo via Composer with no development dependencies. The temporary package repository simulates 1.0.0-RC1 without creating a real tag, contacting a publishing API or changing minimum-stability. See [release readiness](release-readiness.md).

## Release gate

- All intended dependency combinations must pass CI.
- Review security and configuration with at least two host applications.
- Verify frontend behavior in a real Symfony application.
- Update the changelog and compatibility notes.
- Review third-party license notices.
- Publish a tagged release and Packagist listing only after the maintainer accepts the milestone.

No release, Packagist listing, GitHub Pages site, branch protection, Wiki publication, or security certification is implied by these instructions.
