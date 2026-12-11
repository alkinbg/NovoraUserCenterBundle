# English showcase

Novora UserCenter is an international Symfony bundle. The public showcase uses English, real server-rendered Twig views and synthetic accounts. These screenshots are not design mockups.

Open the [Browser accessibility workflow](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/browser-accessibility.yml), select a successful run and download the novora-english-showcase artifact. The curated set contains:

| Screenshot | View |
| --- | --- |
| desktop-light--directory.png | Account directory, search and pagination |
| desktop-dark--security.png | Security Center, summary cards and risk/activity panels |
| mobile-light--profile.png | Responsive account profile |
| narrow-dark--own-sessions.png | Managed sessions at 320 CSS pixels |

The artifact is retained for 30 days; old runs may expire. The complete English and Bulgarian regression screenshot sets have separate short-lived artifacts. Only generated synthetic data is shown. No real user data, cookies, traces or recovery links are included in the curated set.

## Reproduce the screenshots

In a fresh disposable checkout, install the demo Composer dependencies as described in the [demo guide](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/demo/README.md). Install test-only browser tooling:

```bash
cd examples/demo/tests/browser
npm install
npx playwright install --with-deps chromium
cd ../../../..
NOVORA_BROWSER=chromium NOVORA_DEMO_LOCALE=en NOVORA_DEMO_THEME=auto bash examples/demo/tests/browser-smoke.sh
```

The test writes PNGs to build/browser-audit. The ordinary demo already defaults to English. A browser screenshot is evidence of rendering, not proof of full accessibility or a production deployment.

For an interactive static design illustration see [HTML preview](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/preview.html); it is distinct from the installed application.
