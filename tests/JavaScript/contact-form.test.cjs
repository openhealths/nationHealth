const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { runInNewContext } = require('node:vm');

const root = resolve(__dirname, '../..');
const script = readFileSync(resolve(root, 'resources/js/home.js'), 'utf8');
const blade = readFileSync(resolve(root, 'resources/views/home.blade.php'), 'utf8');

function classList(...initial) {
    const classes = new Set(initial);

    return {
        add: (...names) => names.forEach(name => classes.add(name)),
        remove: name => classes.delete(name),
        contains: name => classes.has(name),
    };
}

function setup(fetch) {
    const errors = [];
    const button = { disabled: false };
    const modal = { classList: classList('hidden') };
    const formError = { classList: classList('hidden'), textContent: '' };
    const close = {
        addEventListener(event, callback) {
            this[event] = callback;
        },
    };

    const input = {
        insertAdjacentElement(position, element) {
            errors.push(element);
        },
    };

    const form = {
        action: '/send-email',
        dataset: { errorMessage: 'Unable to send contact form' },
        querySelector(selector) {
            if (selector === 'button[type="submit"]') return button;
            if (['[name="email"]', '[name="phone"]'].includes(selector)) return input;
            return null;
        },
        addEventListener(event, callback) {
            this[event] = callback;
        },
        reset() {
            this.wasReset = true;
        },
    };

    const document = {
        addEventListener(event, callback) {
            callback();
        },
        getElementById(id) {
            return {
                'contact-form': form,
                'successModal': modal,
                'closeModal': close,
                'contact-form-error': formError,
            }[id];
        },
        querySelector() {
            return { getAttribute: () => 'test-token' };
        },
        querySelectorAll(selector) {
            return errors.filter(error => error.classList.contains(selector.slice(1)));
        },
        createElement() {
            const element = {
                classList: classList(),
                remove() {
                    errors.splice(errors.indexOf(element), 1);
                },
            };

            return element;
        },
    };

    runInNewContext(script, {
        document,
        fetch,
        FormData: class {
            constructor(source) {
                assert.equal(source, form);
            }
        },
        console: { error() {} },
    });

    return { form, button, modal, close, formError, errors };
}

function submit(form) {
    form.submit({ preventDefault() {} });

    return new Promise(resolve => setImmediate(resolve));
}

test('form and anchor have distinct identifiers', () => {
    assert.equal((blade.match(/id="consultation-form"/g) || []).length, 1);
    assert.equal((blade.match(/id="contact-form"/g) || []).length, 1);
    assert.match(blade, /<form\b[^>]*id="contact-form"/);
    assert.match(blade, /<input\b[^>]*name="phone"/);
    assert.match(blade, /<input\b[^>]*name="email"/);
});

test('successful submission resets form and shows modal', async () => {
    const { form, modal, button, close } = setup(async (url, options) => {
        assert.equal(url, '/send-email');
        assert.equal(options.method, 'POST');
        assert.equal(options.headers['X-CSRF-TOKEN'], 'test-token');

        return { json: async () => ({ success: true }) };
    });

    await submit(form);

    assert.equal(form.wasReset, true);
    assert.equal(modal.classList.contains('hidden'), false);
    assert.equal(button.disabled, false);

    close.click();
    assert.equal(modal.classList.contains('hidden'), true);
});

test('validation errors appear without resetting form', async () => {
    const { form, modal, button, errors } = setup(async () => ({
        json: async () => ({ errors: { email: ['Invalid email'] } }),
    }));

    await submit(form);

    assert.equal(errors[0].textContent, 'Invalid email');
    assert.equal(errors[0].classList.contains('error-email'), true);
    assert.equal(form.wasReset, undefined);
    assert.equal(modal.classList.contains('hidden'), true);
    assert.equal(button.disabled, false);
});

for (const [name, fetch] of [
    ['server error', async () => ({ json: async () => ({ success: false }) })],
    ['non-JSON response', async () => ({ json: async () => { throw new Error('Invalid JSON'); } })],
    ['network error', async () => { throw new Error('Network error'); }],
]) {
    test(name + ' displays error and enables retry', async () => {
        const { form, modal, button, formError } = setup(fetch);

        await submit(form);

        assert.equal(formError.classList.contains('hidden'), false);
        assert.equal(formError.textContent, form.dataset.errorMessage);
        assert.equal(form.wasReset, undefined);
        assert.equal(modal.classList.contains('hidden'), true);
        assert.equal(button.disabled, false);
    });
}

test('submission is blocked while request is pending', async () => {
    let calls = 0;
    let finish;

    const { form, button } = setup(() => {
        calls++;
        return new Promise(resolve => { finish = resolve; });
    });

    await submit(form);
    assert.equal(button.disabled, true);

    await submit(form);
    assert.equal(calls, 1);

    finish({ json: async () => ({ success: true }) });
    await new Promise(resolve => setImmediate(resolve));

    assert.equal(button.disabled, false);
});
