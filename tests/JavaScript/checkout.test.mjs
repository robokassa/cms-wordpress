import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const blockSource = readFileSync(new URL('../../assets/js/robokassa-blocks.js', import.meta.url), 'utf8');
const classicSource = readFileSync(new URL('../../assets/js/robokassa-checkout.js', import.meta.url), 'utf8');
const flush = () => new Promise((resolve) => setImmediate(resolve));

function blockFixture({ ready = false, markup = 0, search = '', input = null, limits = {}, supports = ['products'], editor = false, agreement = '' } = {}) {
    const methods = [
        { gateway_id: 'robokassa', title: 'Robokassa' },
        { gateway_id: 'robokassa_podeli', alias: 'Podeli', title: 'Подели' },
    ];
    const registrations = [];
    const subscribers = [];
    const requests = [];
    const errors = [];
    const observers = [];
    const state = { method: 'robokassa', cart: { extensions: { robokassa: { subscription_agreement: agreement } } } };
    const document = {
        readyState: ready ? 'complete' : 'loading',
        body: {},
        addEventListener() {},
        querySelector: () => input,
    };
    const settings = { title: 'Robokassa', description: '', markup, limits, supports };
    const window = {
        robokassaPaymentMethods: methods,
        location: { search },
        setTimeout() {},
        wc: {
            wcSettings: { getSetting: () => settings },
            wcBlocksRegistry: { registerPaymentMethod: (method) => registrations.push(method) },
            blocksCheckout: {
                extensionCartUpdate: (request) => new Promise((resolve, reject) => requests.push({ request, resolve, reject })),
            },
            wcBlocksData: { processErrorResponse: (error) => errors.push(error) },
        },
        wp: {
            htmlEntities: { decodeEntities: (value) => value },
            element: { RawHTML: () => null, Fragment: 'fragment', createElement: (type, props, ...children) => ({ type, props: props || {}, children }) },
            data: {
                select: (name) => name === 'core/editor' ? (editor ? {} : null)
                    : name === 'wc/store/cart' ? ({ getCartData: () => state.cart })
                    : ({ getActivePaymentMethod: () => state.method }),
                useSelect: (callback) => callback(window.wp.data.select),
                subscribe: (callback) => subscribers.push(callback),
            },
        },
    };
    const MutationObserver = class {
        constructor(callback) { this.callback = callback; observers.push(this); }
        observe() {}
        disconnect() { this.disconnected = true; }
    };
    vm.runInNewContext(blockSource, { window, document, URLSearchParams, MutationObserver });
    return {
        registrations, requests, errors, observers,
        setAgreement(text) { state.cart.extensions.robokassa.subscription_agreement = text; },
        select(method) {
            state.method = method;
            subscribers.forEach((callback) => callback());
        },
    };
}

test('blocks show live subscription consent only for the primary Robokassa method', () => {
    const agreement = '<p>Регулярные списания: <a href="https://shop.example.test/privacy">политика</a></p>';
    const fixture = blockFixture({ agreement });
    const primary = () => fixture.registrations[0].content.type();
    const partner = () => fixture.registrations[1].content.type();
    assert.equal(primary().children[1].props.className, 'robokassa-subscription-agreement');
    assert.equal(primary().children[1].children[0], agreement);
    assert.equal(partner().children[1], null);
    fixture.setAgreement('');
    assert.equal(primary().children[1], null);
    fixture.setAgreement(agreement);
    assert.equal(primary().children[1].children[0], agreement);
    fixture.setAgreement(null);
    assert.equal(primary().children[1], null);
});

test('blocks availability reacts to cart amount, precision, limits and required features', () => {
    const { registrations } = blockFixture({ limits: { min: 100, max: 1000 } });
    const available = registrations[0].canMakePayment;
    assert.equal(available({ cartTotals: { total_price: '9999', currency_minor_unit: 2 } }), false);
    assert.equal(available({ cartTotals: { total_price: '10000', currency_minor_unit: 2 } }), true);
    assert.equal(available({ cartTotals: { total_price: '100001', currency_minor_unit: 2 } }), false);
    assert.equal(available({ cartTotals: { total_price: '100', currency_minor_unit: 0 } }), true);
    assert.equal(available({ cartTotals: { total_price: 'invalid', currency_minor_unit: 2 } }), false);
    assert.equal(available({ cartTotals: { total_price: '-10000', currency_minor_unit: 2 } }), false);
    assert.equal(available({ cartTotals: { total_price: '0', currency_minor_unit: 2 } }), true);
    assert.equal(available({ paymentRequirements: ['subscriptions'] }), false);
});

test('prospective markup keeps availability stable before and after selecting Robokassa', () => {
    const available = blockFixture({ limits: { min: 100, max: 110 } }).registrations[0].canMakePayment;
    const cart = { extensions: { robokassa: { markup_applied: '0.00', markup_amount: '9.50' } } };
    assert.equal(available({ cart, cartTotals: { total_price: '9500', currency_minor_unit: 2 } }), true);
    cart.extensions.robokassa.markup_applied = '9.50';
    assert.equal(available({ cart, cartTotals: { total_price: '10450', currency_minor_unit: 2 } }), true);
    cart.extensions.robokassa.markup_amount = '20.00';
    assert.equal(available({ cart, cartTotals: { total_price: '10450', currency_minor_unit: 2 } }), false);
});

test('blocks synchronize the latest selection after an in-flight cart update', async () => {
    const fixture = blockFixture({ ready: true, markup: 10 });
    await flush();
    assert.equal(fixture.requests.length, 1);
    fixture.select('bacs');
    fixture.select('cod');
    assert.equal(fixture.requests.length, 1);
    fixture.requests[0].resolve();
    await flush();
    assert.equal(fixture.requests.length, 2);
    assert.equal(fixture.requests[1].request.data.payment_method, 'cod');
    fixture.requests[1].resolve();
    await flush();
    fixture.select('cod');
    assert.equal(fixture.requests.length, 2);
});

test('an error does not cause a request loop and a newer selection is still synchronized', async () => {
    const fixture = blockFixture({ ready: true, markup: 10 });
    await flush();
    fixture.requests[0].resolve();
    await flush();
    fixture.select('bacs');
    await flush();
    fixture.select('robokassa');
    fixture.requests[1].reject(new Error('fixture cart failure'));
    await flush();
    assert.equal(fixture.errors.length, 1);
    assert.equal(fixture.requests.length, 3);
    assert.equal(fixture.requests[2].request.data.payment_method, 'robokassa');
    fixture.requests[2].reject(new Error('fixture cart failure'));
    await flush();
    fixture.select('robokassa');
    fixture.select('robokassa');
    await flush();
    assert.equal(fixture.requests.length, 3);
});

test('disabled block payment input cannot be selected from a widget URL', () => {
    let clicks = 0;
    const input = { disabled: true, checked: false, click() { clicks += 1; this.checked = true; } };
    const fixture = blockFixture({ ready: true, search: '?payment_method=podeli', input });
    assert.equal(clicks, 0);
    assert.equal(fixture.observers.length, 1);
    input.disabled = false;
    fixture.observers[0].callback();
    assert.equal(clicks, 1);
    assert.equal(fixture.observers[0].disconnected, true);
});

function classicFixture(input, search) {
    const handlers = [];
    let updates = 0;
    const body = {};
    function collection(elements) {
        return {
            on(event, selector, callback) { handlers.push(callback); return this; },
            filter(callback) { return collection(elements.filter((element) => callback.call(element))); },
            prop(key, value) { elements.forEach((element) => { element[key] = value; }); return this; },
            trigger(event) {
                if (event === 'update_checkout') { updates += 1; }
                if (event === 'change') { elements.forEach((element) => handlers.forEach((handler) => handler.call(element))); }
                return this;
            },
        };
    }
    function jQuery(value) {
        if (typeof value === 'function') { value(); return undefined; }
        return collection(value === body ? [body] : [input]);
    }
    vm.runInNewContext(classicSource, {
        document: { body }, jQuery, URLSearchParams,
        window: { location: { search }, robokassaCheckoutMethods: [{ gateway_id: 'robokassa_podeli', alias: 'Podeli' }] },
    });
    return updates;
}

test('classic widget selection updates checkout once and ignores disabled inputs', () => {
    const enabled = { value: 'robokassa_podeli', disabled: false, checked: false };
    assert.equal(classicFixture(enabled, '?payment_method=podeli'), 1);
    assert.equal(enabled.checked, true);
    const disabled = { value: 'robokassa_podeli', disabled: true, checked: false };
    assert.equal(classicFixture(disabled, '?payment_method=podeli'), 0);
    assert.equal(disabled.checked, false);
});

test('editor previews register the method without changing the customer cart', async () => {
    const fixture = blockFixture({ ready: true, markup: 10, editor: true });
    await flush();
    assert.equal(fixture.registrations.length, 2);
    assert.equal(fixture.requests.length, 0);
});
