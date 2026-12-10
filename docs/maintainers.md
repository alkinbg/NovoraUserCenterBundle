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

## Release gate

- All intended dependency combinations must pass CI.
- Review security and configuration with at least two host applications.
- Verify frontend behavior in a real Symfony application.
- Update the changelog and compatibility notes.
- Review third-party license notices.
- Publish a tagged release and Packagist listing only after the maintainer accepts the milestone.

No release, Packagist listing, GitHub Pages site, branch protection, Wiki publication, or security certification is implied by these instructions.
