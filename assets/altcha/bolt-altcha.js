/*
 * bolt-altcha loader (tomvondracek/bolt-altcha). Not part of the ALTCHA package: `npm run build`
 * leaves this file alone.
 *
 * Loads the widget's "external" build, which contains no inline workers, and registers the
 * PBKDF2 and SHA workers as files of this site, so a strict Content-Security-Policy needs nothing
 * beyond 'self' (no blob: workers). Then hands the widget its texts: WidgetRenderer prints them,
 * translated by Symfony, as <script type="application/json" data-bolt-altcha-i18n="<language>">.
 * Module scripts run after the page is parsed, so every such element is there.
 *
 * Query parameter of this script's URL (set by WidgetRenderer):
 *   v  cache buster, passed on to every file loaded from here
 *
 * The widget starts verifying no sooner than 10 ms after it is mounted and fetches its challenge
 * first, so the workers registered right after the import are always in place in time.
 *
 * Trusted Types: Svelte renders the widget's {@html} (the footer with its ALTCHA link, also with
 * `hideFooter`) by assigning a plain string to innerHTML, past the widget's own
 * `svelte-trusted-html` policy. Under `require-trusted-types-for 'script'` that assignment throws,
 * the widget breaks while it mounts and never adds its field, so no protected form can be sent.
 * `new Worker(url)` is a Trusted Types sink as well. A `default` policy, created before the
 * widget, lets through the widget's texts and the URLs of the two workers below, nothing else.
 * The page's CSP must allow it: `trusted-types svelte-trusted-html default`.
 *
 * Two more things a visitor of a hidden widget would otherwise run into:
 *   - A form that is sent before the widget is there, again while it is solving, or again after an
 *     error, would go out without a solution. It waits, and is sent once.
 *   - An error of the widget is inside the hidden element. It is shown while it lasts.
 */
const here = new URL(import.meta.url);
const version = here.searchParams.get('v');
const suffix = version ? `?v=${encodeURIComponent(version)}` : '';
const asset = (path) => new URL(path + suffix, here).href;
const workerUrls = new Set(['pbkdf2.js', 'sha.js'].map((file) => asset(`./workers/${file}`)));

const widgetTexts = () => {
    let languages = {};
    globalThis.$altcha?.i18n?.store?.subscribe((value) => { languages = value ?? {}; })();

    return new Set(Object.values(languages).flatMap((texts) => Object.values(texts ?? {})));
};
if (globalThis.trustedTypes?.createPolicy && !globalThis.trustedTypes.defaultPolicy) {
    try {
        globalThis.trustedTypes.createPolicy('default', {
            // null refuses the assignment, as without a default policy.
            createHTML: (html) => (widgetTexts().has(html) ? html : null),
            createScriptURL: (url) => (workerUrls.has(url) ? url : null),
        });
    } catch (error) {
        console.warn("bolt-altcha: the CSP does not allow the Trusted Types policy 'default'; where it enforces Trusted Types (require-trusted-types-for), the widget can't render. Allow it: trusted-types svelte-trusted-html default", error);
    }
}

const widgetOf = (form) => [...document.querySelectorAll('altcha-widget')]
    .find((widget) => widget.closest('form') === form || (form.id !== '' && widget.getAttribute('form') === form.id));

// Forms that were sent before the widget was there, with the button that was used; null once it is.
let waiting = new Map();
let isLoaded = false;
document.addEventListener('submit', (event) => {
    const widget = widgetOf(event.target);
    if (!widget) {
        return;
    }

    // The visible modes tell the visitor themselves that they are not done yet.
    const state = isLoaded && widget.getAttribute('auto') === 'onsubmit' ? widget.getState() : null;
    if (['error', 'expired'].includes(state)) {
        // The widget holds the form back only while it is unverified, so after an error the form would
        // go out without a solution. This makes it try again.
        widget.reset();
    }

    if (waiting || state === 'verifying') {
        event.preventDefault();
        event.stopImmediatePropagation();
        waiting?.set(event.target, event.submitter);
    }
}, true);

const sendWaitingForms = () => {
    const forms = waiting;
    waiting = null;
    forms.forEach((submitter, form) => form.requestSubmit(submitter));
};

// The event does not bubble, hence the capture phase.
document.addEventListener('statechange', (event) => {
    const widget = event.target;
    if (widget.localName !== 'altcha-widget') {
        return;
    }

    const { state } = event.detail;
    const form = widget.closest('form') ?? document.getElementById(widget.getAttribute('form'));
    form?.toggleAttribute('aria-busy', false);
    if (state === 'verifying') {
        form?.setAttribute('aria-busy', 'true');
    }

    if (widget.getAttribute('display') === 'invisible') {
        widget.configure({ display: ['error', 'expired'].includes(state) ? 'standard' : 'invisible' });
    }
}, true);

try {
    await import(asset('./altcha.js'));
} catch (error) {
    // Without the widget the server rejects the form, and says so.
    sendWaitingForms();
    throw error;
}

const worker = (file) => () => new Worker(asset(`./workers/${file}`));
for (const algorithm of ['PBKDF2/SHA-256', 'PBKDF2/SHA-384', 'PBKDF2/SHA-512']) {
    globalThis.$altcha.algorithms.set(algorithm, worker('pbkdf2.js'));
}
for (const algorithm of ['SHA-256', 'SHA-384', 'SHA-512']) {
    globalThis.$altcha.algorithms.set(algorithm, worker('sha.js'));
}

const { i18n } = globalThis.$altcha;
for (const element of document.querySelectorAll('script[type="application/json"][data-bolt-altcha-i18n]')) {
    const language = element.dataset.boltAltchaI18n;
    try {
        i18n.set(language, { ...(i18n.get(language) ?? {}), ...JSON.parse(element.textContent) });
    } catch (error) {
        console.error('bolt-altcha: unreadable texts for "%s"', language, error);
    }
}

// After the widgets on the page have mounted.
setTimeout(() => {
    isLoaded = true;
    sendWaitingForms();
});
