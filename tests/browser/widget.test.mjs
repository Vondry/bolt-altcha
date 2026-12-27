/**
 * The widget in a real browser, on the site of the E2E tests: what a visitor sees and what the
 * form sends. Needs Google Chrome (or CHROME_PATH) and PHP (or PHP_BINARY).
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtempSync, rmSync, unlinkSync, existsSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, afterEach, before, beforeEach, describe, it } from 'node:test';
import { chromium } from 'playwright-core';

const root = join(import.meta.dirname, '../..');
// As in the README, with the strictest directives it promises to work under.
const CSP = "default-src 'self'; require-trusted-types-for 'script'; trusted-types svelte-trusted-html default";

const freePort = () =>
    new Promise((resolve) => {
        const server = createServer().listen(0, '127.0.0.1', () => {
            const { port } = server.address();
            server.close(() => resolve(port));
        });
    });

let site;
let url;
let server;
let browser;
let page;
let posts;

before(async () => {
    site = mkdtempSync(join(tmpdir(), 'bolt-altcha-browser-'));
    const port = await freePort();
    url = `http://127.0.0.1:${port}`;
    server = spawn(process.env.PHP_BINARY ?? 'php', ['-S', `127.0.0.1:${port}`, join(root, 'tests/browser/router.php')], {
        env: { ...process.env, SITE_DIR: site, SITE_CSP: CSP, PHP_CLI_SERVER_WORKERS: '4' },
        stdio: 'ignore',
        detached: true,
    });
    for (let i = 0; i < 100; i += 1) {
        try {
            if ((await fetch(url)).ok) break;
        } catch {
            // Not up yet.
        }
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    browser = await chromium.launch(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : { channel: 'chrome' });
});

after(async () => {
    await browser?.close();
    // The server and its workers.
    if (server) process.kill(-server.pid);
    // The link first, so nothing follows it into the repository.
    const link = join(site, 'vendor/tomvondracek/bolt-altcha');
    if (existsSync(link)) unlinkSync(link);
    rmSync(site, { recursive: true, force: true });
});

beforeEach(async () => {
    page = await browser.newPage();
    page.setDefaultTimeout(8000);
    posts = [];
    page.on('request', (request) => {
        if (request.method() === 'POST') posts.push(request.postData() ?? '');
    });
});

afterEach(() => page.close());

const solution = (post) => new URLSearchParams(post).get('reset_password_request_form[altcha]');

async function openForm({ novalidate = false } = {}) {
    await page.goto(`${url}/bolt/reset-password`, { waitUntil: 'commit' });
    await page.locator('button.btn').waitFor();
    await page.locator('input[type=email]').fill('admin@example.com');
    if (novalidate) await page.evaluate(() => (document.querySelector('form').noValidate = true));
}

describe('the hidden widget', () => {
    it('solves its challenge when the form is sent', async () => {
        await openForm();
        await page.locator('button.btn').click();

        await page.getByText('accepted').waitFor();
        assert.equal(posts.length, 1);
        assert.ok(solution(posts[0]));
    });

    it('says what is wrong when the challenge can not be loaded', async () => {
        await page.route('**/altcha/challenge/**', (route) => route.fulfill({ status: 503, body: 'no' }));
        await openForm();
        await page.evaluate(() => {
            window.failures = 0;
            document.addEventListener('statechange', (event) => (window.failures += event.detail.state === 'error' ? 1 : 0), true);
        });

        for (let click = 1; click <= 2; click += 1) {
            await page.locator('button.btn').click();
            await page.waitForFunction((clicks) => window.failures === clicks, click);
            await page.locator('altcha-widget .altcha-error').waitFor({ state: 'visible' });
        }
        assert.equal(posts.length, 0);

        // And hides again once it works.
        await page.unroute('**/altcha/challenge/**');
        await page.locator('button.btn').click();
        await page.getByText('accepted').waitFor();
    });

    it('waits for the widget when the form is sent before that has loaded', async () => {
        await page.route('**/altcha.js*', async (route) => {
            await new Promise((resolve) => setTimeout(resolve, 1500));
            await route.continue();
        });
        await openForm();
        await page.waitForTimeout(300);
        await page.locator('button.btn').click();

        await page.getByText('accepted').waitFor();
        assert.equal(posts.length, 1);
        assert.ok(solution(posts[0]));
    });

    it('sends the form once for a double click, also without the validation of the browser', async () => {
        await openForm({ novalidate: true });
        await page.waitForFunction(() => document.querySelector('altcha-widget')?.getState?.() === 'unverified');
        await page.locator('button.btn').click();
        await page.waitForTimeout(100);
        await page.locator('button.btn').click({ noWaitAfter: true }).catch(() => undefined);

        await page.getByText('accepted').waitFor();
        assert.equal(posts.length, 1);
        assert.ok(solution(posts[0]));
    });

    it('lets the form go when the widget can not be loaded, so the server can answer', async () => {
        await page.route('**/altcha.js*', (route) => route.abort());
        await openForm();
        await page.waitForTimeout(300);
        await page.locator('button.btn').click();

        await page.getByText('The check that you are not a robot failed.').waitFor();
        assert.equal(posts.length, 1);
    });

    // The widget listens to these on the window to record how the visitor moves and types.
    const recorders = ['keydown', 'keyup', 'pointermove', 'scroll', 'touchmove'];
    const listeners = async () => {
        await page.addInitScript(() => {
            window.listeners = [];
            const { addEventListener } = window;
            window.addEventListener = function (type, ...rest) {
                window.listeners.push(type);
                return addEventListener.call(this, type, ...rest);
            };
        });
        await openForm();
        await page.waitForFunction(() => document.querySelector('altcha-widget')?.getState?.() === 'unverified');
        // Set when the widget has mounted, like the recording.
        await page.waitForFunction(() => window.$altcha.instances.size === 1);

        return page.evaluate((types) => types.filter((type) => window.listeners.includes(type)), recorders);
    };

    it('does not record how the visitor moves and types', async () => {
        assert.deepEqual(await listeners(), []);

        await page.locator('button.btn').click();
        await page.getByText('accepted').waitFor();
        assert.ok(solution(posts[0]));
    });

    it('records it when the site asks for it', async () => {
        await page.route('**/bolt/reset-password', async (route) => {
            const response = await route.fetch();
            const body = (await response.text()).replace(/ configuration="[^"]*"/, ' configuration="{&quot;humanInteractionSignature&quot;:true}"');
            await route.fulfill({ response, body });
        });

        assert.deepEqual(await listeners(), recorders);
    });

    it('can be sent again with fetch() after a reset, as the README says', async () => {
        await openForm();
        await page.waitForFunction(() => document.querySelector('altcha-widget')?.getState?.() === 'unverified');
        const send = () =>
            page.evaluate(
                () =>
                    new Promise((resolve) => {
                        const form = document.querySelector('form');
                        form.addEventListener(
                            'submit',
                            async (event) => {
                                event.preventDefault();
                                const response = await fetch('/newsletter', {
                                    method: 'POST',
                                    body: new URLSearchParams({ altcha: new FormData(form).get('reset_password_request_form[altcha]') }),
                                });
                                form.querySelector('altcha-widget').reset();
                                resolve(response.status);
                            },
                            { once: true },
                        );
                        form.requestSubmit();
                    }),
            );

        assert.deepEqual([await send(), await send()], [200, 200]);
    });
});
