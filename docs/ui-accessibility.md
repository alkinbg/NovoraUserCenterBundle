# UI, browser checks and accessibility — phase 21

The bundle remains server-rendered Twig and scoped, dependency-free CSS. Test-only Node dependencies are installed inside examples/demo/tests/browser; they are not required by host applications. The browser workflow installs actual Symfony 7.4 and 8.2 demo applications on disposable loopback servers with generated synthetic credentials.

## Changes

- Descriptive localized document titles and a main landmark in the standalone layout.
- Contextual row actions and session revoke names for assistive technology; a labeled keyboard-scrollable directory region with a visible hint.
- Stronger input/button borders, keyboard outlines including textareas, invalid-field styling, inline checkbox labels and wrapped controls. Explicit theme overrides and automatic OS light/dark preferences remain supported.
- Responsive layout at 390 and 320 CSS pixels, with horizontal scrolling confined to the genuinely two-dimensional directory table. Typed minimum column widths prevent character-by-character text compression, and lists with more than four entries use a native keyboard-operable disclosure in the directory only. Every list value remains available; profiles and custom cell templates retain their ordinary rendering. Browser checks cover collapsed row size and keyboard expansion.
- Host layout example includes a keyboard skip link and correctly styled host links. The standalone layout is exercised separately. Host overrideability, routing, CSRF and business logic remain unchanged.

## Automated acceptance

The Browser accessibility workflow runs Chromium and Firefox with English and Bulgarian, automatic and explicit themes, both desktop color schemes and mobile viewports (1440×1000, 390×844, 320×800). The standalone layout and the example host layout are both included. Each configuration covers login, directory (normal/empty/disabled), profile, edit, all five lifecycle forms, password change including invalid current password, avatar management, managed sessions, global/account Security Center and the four recovery page states. Actual form submission, search, sorting, pagination, keyboard focus and horizontal scroll are exercised. Synthetic avatar uploads, registered sessions, failed logins and a private mailbox populate the real UI. The recovery link is never published in an artifact. No external network mail or browser requests are allowed.

For each planned view the test checks a meaningful title, landmarks, actual theme and locale, viewport reflow and WCAG A/AA tagged axe-core rules. Screenshots of actual rendered pages are uploaded as short-lived workflow artifacts. A successful axe scan is not certification of WCAG conformance; automated checks miss screen-reader usability, understandable content and visual judgment. Screenshot generation is not human visual review or a pixel-comparison baseline. Check the artifacts and conduct manual keyboard/screen reader review, actual Safari/mobile device testing, zoom/contrast review and host-specific style/access checks before claiming full accessibility. The host must provide an appropriate main landmark, language, skip navigation and accessible custom fields/forms when overriding layouts and form themes.

Use a fresh disposable checkout. Install demo Composer dependencies, then in examples/demo/tests/browser run npm install and npx playwright install --with-deps chromium. Run bash examples/demo/tests/browser-smoke.sh from the repository root. Optional fixture environment variables are NOVORA_BROWSER (chromium/firefox), NOVORA_DEMO_LOCALE (en/bg), NOVORA_DEMO_THEME (auto/light/dark), NOVORA_DEMO_LAYOUT (host/standalone). Select them before the first container compilation; do not reuse an existing demo database. The test refuses existing data. The demo host's own labels remain English; bundle translations are English and Bulgarian.

See the [Browser accessibility workflow](https://github.com/alkinbg/NovoraUserCenterBundle/actions/workflows/browser-accessibility.yml).
