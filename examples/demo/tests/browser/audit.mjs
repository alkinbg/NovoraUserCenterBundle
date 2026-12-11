import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdir, readFile, readdir } from 'node:fs/promises';
import { resolve } from 'node:path';
import axe from 'axe-core';
import { chromium, firefox } from 'playwright';

const base = 'http://127.0.0.1:8089';
const demo = resolve(import.meta.dirname, '../..');
const output = resolve(demo, '../../build/browser-audit');
const locale = process.env.NOVORA_DEMO_LOCALE || 'en';
const theme = process.env.NOVORA_DEMO_THEME || 'auto';
const standalone = process.env.NOVORA_DEMO_LAYOUT === 'standalone';
const engine = process.env.NOVORA_BROWSER || 'chromium';
const password = process.env.DEMO_PASSWORD;
assert.ok(password && password.length >= 12, 'A synthetic seed password is required.');
assert.ok(['chromium', 'firefox'].includes(engine));
await mkdir(output, { recursive: true });

const profiles = [
    { name: 'desktop-light', width: 1440, height: 1000, scheme: 'light' },
    { name: 'desktop-dark', width: 1440, height: 1000, scheme: 'dark' },
    { name: 'mobile-light', width: 390, height: 844, scheme: 'light' },
    { name: 'narrow-dark', width: 320, height: 800, scheme: 'dark' },
];
const browser = await ({ chromium, firefox }[engine]).launch({ headless: true });
const findings = [];
let checked = 0;
let recoveryPath;

async function context(profile) {
    const context = await browser.newContext({
        viewport: { width: profile.width, height: profile.height },
        colorScheme: profile.scheme,
        locale,
        hasTouch: profile.width < 600,
        reducedMotion: 'reduce',
        serviceWorkers: 'block',
    });
    await context.route('**/*', route => {
        if (new URL(route.request().url()).origin === base) {
            return route.continue();
        }
        return route.abort();
    });
    return context;
}

function check(condition, message) {
    assert.ok(condition, message);
}

async function navigate(page, path, status = 200) {
    const response = await page.goto(base + path, { waitUntil: 'load' });
    assert.equal(response?.status(), status, 'Unexpected HTTP status: ' + path.split('?')[0]);
    check(await page.locator('.uc').count() === 1, 'Expected one bundle view.');
}

async function audit(page, profile, name, { bundle = true } = {}) {
    const heading = page.locator('.uc h1');
    assert.equal(await heading.count(), 1, name + ': one primary heading');
    const headingText = (await heading.innerText()).trim();
    check(headingText.length > 0, name + ': nonempty heading');
    assert.equal(await page.locator('main').count(), 1, name + ': main landmark');
    if (bundle) {
        assert.equal(await page.title(), headingText, name + ': meaningful page title');
        if (locale === 'en') {
            check(!/[\u0400-\u052f]/u.test(await page.locator('.uc').innerText()), name + ': public English view contains Cyrillic text');
        }
        check(!/^(?:directory|action|activity|password|avatar|lifecycle|recovery|sessions|risk|security_center)\.[a-z0-9_.]+$/.test(headingText), name + ': untranslated heading');
        assert.equal(await page.locator('.uc').getAttribute('data-uc-theme'), theme);
        assert.equal(await page.locator('html').getAttribute('lang'), locale);
        const actualTheme = await page.locator('.uc').evaluate(el => getComputedStyle(el).colorScheme);
        assert.equal(actualTheme, theme === 'auto' ? profile.scheme : theme);
    }

    const layout = await page.evaluate(() => ({
        width: document.documentElement.clientWidth,
        scroll: document.documentElement.scrollWidth,
        clipped: [...document.querySelectorAll('.uc button, .uc input:not([type=hidden]), .uc select, .uc a')]
            .filter(el => el.getClientRects().length && !el.closest('.uc-table-scroll'))
            .filter(el => {
                const r = el.getBoundingClientRect();
                return r.left < -1 || r.right > document.documentElement.clientWidth + 1;
            }).map(el => el.tagName + ':' + (el.id || el.className)),
    }));
    if (layout.scroll > layout.width + 1 || layout.clipped.length) {
        findings.push(profile.name + '/' + name + ': horizontal page overflow ' + JSON.stringify(layout));
    }

    await page.addScriptTag({ content: axe.source });
    const violations = await page.evaluate(async () => {
        const result = await window.axe.run(document, {
            runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] },
        });
        return result.violations.map(v => ({
            id: v.id,
            impact: v.impact,
            targets: v.nodes.map(n => n.target),
        }));
    });
    for (const violation of violations) {
        findings.push(profile.name + '/' + name + ': axe ' + JSON.stringify(violation));
    }
    await page.screenshot({ path: resolve(output, profile.name + '--' + name + '.png'), fullPage: true, animations: 'disabled' });
    ++checked;
    console.log('NOVORA_UI ' + engine + ' ' + locale + ' ' + theme + ' ' + profile.name + ' ' + name + ' axe=' + violations.length + ' reflow=' + (layout.scroll <= layout.width + 1 && !layout.clipped.length ? 'pass' : 'fail'));
}

async function login(page, email) {
    await navigate(page, '/login');
    await page.locator('#username').fill(email);
    await page.locator('#password').fill(password);
    await Promise.all([
        page.waitForURL(/\/(admin\/users|account)$/),
        page.locator('form[action="/login"] button[type=submit]').click(),
    ]);
}

async function keyboardDirectory(page, profile) {
    await navigate(page, '/admin/users');
    await page.keyboard.press('Tab');
    if (!standalone) {
        assert.equal(await page.evaluate(() => document.activeElement?.className), 'demo-skip');
        await page.keyboard.press('Enter');
        assert.equal(await page.evaluate(() => document.activeElement?.id), 'demo-main');
        await page.keyboard.press('Tab');
    }
    const search = page.locator('#uc-search');
    // Move by Tab (not click) until the search field receives focus.
    for (let i = 0; i < 12 && !(await search.evaluate(el => el === document.activeElement)); ++i) {
        await page.keyboard.press('Tab');
    }
    check(await search.evaluate(el => el === document.activeElement), 'Directory search is keyboard reachable.');
    check(await search.evaluate(el => {
        const css = getComputedStyle(el);
        return el.matches(':focus-visible') && parseFloat(css.outlineWidth) >= 2 && css.outlineStyle !== 'none';
    }), 'Keyboard focus must remain visible.');
    await page.keyboard.type('Demo Viewer');
    await Promise.all([page.waitForURL(/q=Demo(\+|%20)Viewer/), page.keyboard.press('Enter')]);
    assert.equal(await page.locator('.uc-table tbody tr').count(), 1);
    check((await page.locator('.uc-table tbody').innerText()).includes('viewer@example.test'), 'Search did not return the expected account.');
    await navigate(page, '/admin/users');
    const table = page.locator('.uc-table-scroll');
    const linkNames = await table.locator('a[aria-label]').evaluateAll(links => links.map(link => link.getAttribute('aria-label')));
    assert.equal(linkNames.length, 12);
    assert.equal(new Set(linkNames).size, linkNames.length, 'Row action names must be distinct.');
    const readable = await table.locator('tbody tr').first().evaluate(row => {
        const name = row.querySelector('.uc-person');
        const action = row.querySelector('.uc-action-cell .uc-button');
        return { nameWidth: name.getBoundingClientRect().width, actionHeight: action.getBoundingClientRect().height, rowHeight: row.getBoundingClientRect().height };
    });
    check(readable.nameWidth >= 144 && readable.actionHeight <= 56 && readable.rowHeight <= 150, 'Directory row was squeezed or made unreadably tall: ' + JSON.stringify(readable));
    const details = table.locator('details.uc-table-details').first();
    assert.equal(await details.getAttribute('open'), null, 'Large lists should start compact.');
    await details.locator('summary').focus();
    await page.keyboard.press('Enter');
    check(await details.evaluate(el => el.open), 'Large lists must expand using the keyboard.');
    check(await details.locator('.uc-tag').count() > 4, 'All configured list values remain available.');
    await page.keyboard.press('Enter');
    check(!(await details.evaluate(el => el.open)), 'The list disclosure must close using the keyboard.');
    await table.evaluate(el => { el.scrollLeft = 0; });
    if (profile.width < 600) {
        check(await table.evaluate(el => el.scrollWidth > el.clientWidth), 'Wide table should scroll within its region.');
        await table.focus();
        await page.keyboard.press('ArrowRight');
        await page.waitForFunction(() => document.querySelector('.uc-table-scroll').scrollLeft > 0);
    }
    await navigate(page, '/admin/users');
    await page.locator('.uc-sort').filter({ hasText: 'Email' }).click();
    assert.equal(await page.locator('th[aria-sort]').getAttribute('aria-sort'), 'ascending');
    await page.locator('.uc-pagination a[rel=next]').click();
    check(new URL(page.url()).searchParams.get('page') === '2', 'Pagination failed.');
}

async function prepareRecovery(page) {
    await navigate(page, '/reset-password/request');
    await page.locator('input[name="recovery_request[identifier]"]').fill('viewer@example.test');
    await Promise.all([page.waitForURL('**/reset-password/check-email'), page.locator('.uc-form button[type=submit]').click()]);
    if (!recoveryPath) {
        for (const command of [
            ['messenger:consume', 'novora_recovery', '--limit=1', '--time-limit=15', '--no-interaction'],
            ['novora:recovery:outbox', 'deliver', '--no-interaction'],
        ]) {
            execFileSync('php', ['bin/console', ...command], { cwd: demo, stdio: 'ignore' });
        }
        const files = await readdir(resolve(demo, 'var/mailbox'));
        assert.equal(files.length, 1, 'Expected exactly one private fixture message.');
        const message = JSON.parse(await readFile(resolve(demo, 'var/mailbox', files[0]), 'utf8'));
        const match = message.text.match(/https:\/\/demo\.example\.test\/reset-password\/verify\?token=[A-Za-z0-9]{40}/);
        check(match, 'Expected local synthetic recovery link.');
        const url = new URL(match[0]);
        recoveryPath = url.pathname + url.search;
    }
}

try {
    // Keep a real registered viewer session for the target session list.
    const viewer = await context(profiles[0]);
    const viewerPage = await viewer.newPage();
    await login(viewerPage, 'viewer@example.test');
    await navigate(viewerPage, '/account/avatar');
    await viewerPage.locator('#uc-avatar-file').setInputFiles(resolve(demo, 'var/fixture-avatar.png'));
    await Promise.all([
        viewerPage.waitForResponse(r => r.url().endsWith('/account/avatar') && r.request().method() === 'POST' && r.status() === 303),
        viewerPage.locator('.uc-avatar-editor button[type=submit]').first().click(),
    ]);
    await viewerPage.locator('.uc-avatar-preview').waitFor({ state: 'visible' });
    // Real failed login attempts populate the risk UI using synthetic data.
    const rejected = await context(profiles[0]);
    const rejectedPage = await rejected.newPage();
    for (let i = 0; i < 3; ++i) {
        await navigate(rejectedPage, '/login');
        await rejectedPage.locator('#username').fill('viewer@example.test');
        await rejectedPage.locator('#password').fill('Synthetic-Wrong-Password');
        await Promise.all([
            rejectedPage.waitForResponse(r => r.url().endsWith('/login') && r.request().method() === 'POST'),
            rejectedPage.locator('form[action="/login"] button[type=submit]').click(),
        ]);
        await rejectedPage.locator('.demo-error').waitFor({ state: 'visible' });
    }
    await rejected.close();
    for (const profile of profiles) {
        const admin = await context(profile);
        try {
            const page = await admin.newPage();
            await navigate(page, '/login');
            await audit(page, profile, 'login', { bundle: false });
            await login(page, 'admin@example.test');
            if (profile === profiles[0]) {
                await navigate(page, '/account/avatar');
                await page.locator('#uc-avatar-file').setInputFiles(resolve(demo, 'var/fixture-avatar.png'));
                await Promise.all([
                    page.waitForResponse(r => r.url().endsWith('/account/avatar') && r.request().method() === 'POST' && r.status() === 303),
                    page.locator('.uc-avatar-editor button[type=submit]').first().click(),
                ]);
                await page.locator('.uc-avatar-preview').waitFor({ state: 'visible' });
            }
            await keyboardDirectory(page, profile);
            for (const [name, path] of [
                ['directory', '/admin/users'],
                ['directory-empty', '/admin/users?q=nonexistent-fixture'],
                ['directory-disabled', '/admin/users?status=disabled'],
                ['profile', '/admin/users/detail?id=2'],
                ['edit', '/admin/users/edit?id=2'],
                ['create', '/admin/users/lifecycle/create'],
                ['roles', '/admin/users/lifecycle/roles?id=4'],
                ['disable', '/admin/users/lifecycle/disable?id=4'],
                ['enable', '/admin/users/lifecycle/enable?id=5'],
                ['delete', '/admin/users/lifecycle/delete?id=5'],
                ['password', '/account/password'],
                ['avatar', '/account/avatar'],
                ['own-sessions', '/account/sessions'],
                ['account-sessions', '/admin/users/sessions?id=2'],
                ['security', '/admin/security'],
                ['account-security', '/admin/security?id=2'],
            ]) {
                await navigate(page, path);
                if (name === 'account-sessions') {
                    check(await page.locator('.uc-session-row').count() >= 1, 'Expected populated target session list.');
                }
                if (name === 'avatar') {
                    check(await page.locator('.uc-avatar-preview').count() === 1, 'Expected populated avatar editor.');
                }
                if (name === 'security') {
                    check(await page.locator('.uc-sc-alert').count() >= 1, 'Expected real synthetic risk alert.');
                }
                await audit(page, profile, name);
            }

            // Submit a validly structured but wrong current password, keeping
            // the account unchanged. The actual field error must be associated.
            await navigate(page, '/account/password');
            await page.locator('input[name="password[current]"]').fill('Synthetic-Incorrect-Password');
            for (const input of await page.locator('.uc-form input[type=password]').all()) {
                if (await input.getAttribute('name') !== 'password[current]') {
                    await input.fill('Synthetic-New-Password-5831');
                }
            }
            const result = page.waitForResponse(r => r.url().endsWith('/account/password') && r.request().method() === 'POST');
            await page.locator('.uc-form button[type=submit]').click();
            assert.equal((await result).status(), 422);
            const invalid = page.locator('.uc-form input[aria-invalid=true]');
            await invalid.first().waitFor({ state: 'visible' });
            check(await invalid.count() > 0, 'Invalid field must expose aria-invalid.');
            for (const input of await invalid.all()) {
                check(await input.evaluate(el => (el.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean).some(id => document.getElementById(id)?.textContent.trim())), 'Invalid field must reference its error.');
            }
            await audit(page, profile, 'password-error');
        } finally {
            await admin.close();
        }

        const anonymous = await context(profile);
        try {
            const page = await anonymous.newPage();
            await navigate(page, '/reset-password/request');
            await audit(page, profile, 'recovery-request');
            if (!recoveryPath) {
                await prepareRecovery(page);
            } else {
                await navigate(page, '/reset-password/check-email');
            }
            await audit(page, profile, 'recovery-check');
            await navigate(page, '/reset-password/complete', 400);
            await audit(page, profile, 'recovery-invalid');
            // Only the loopback equivalent of the privately captured fixture
            // link is visited. Never log the token or retain traces/cookies.
            const response = await page.goto(base + recoveryPath, { waitUntil: 'load' });
            assert.equal(response?.status(), 200, 'Fixture recovery verification failed.');
            assert.equal(new URL(page.url()).pathname, '/reset-password/complete');
            assert.equal(new URL(page.url()).search, '');
            await audit(page, profile, 'recovery-complete');
        } finally {
            await anonymous.close();
        }
    }
    await viewer.close();
} catch (error) {
    findings.push(String(error.message).replace(/([?&]token=)[A-Za-z0-9]{40}/g, '$1[redacted]'));
} finally {
    await browser.close();
}
console.log('NOVORA_UI_RESULT views=' + checked + ' findings=' + findings.length);
for (const finding of findings) {
    console.error(finding);
}
assert.equal(findings.length, 0, 'Browser audit found failures.');
assert.equal(checked, profiles.length * 22, 'Every planned view must be checked.');
