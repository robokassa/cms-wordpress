(function () {
    'use strict';

    const methods = window.robokassaPaymentMethods || [];
    const configs = methods.map((method) => ({
        method,
        settings: window.wc.wcSettings.getSetting(`${method.gateway_id}_data`, null),
    })).filter((entry) => entry.settings);

    configs.forEach(({ method, settings }) => {
        const label = window.wp.htmlEntities.decodeEntities(settings.title || method.title);
        const Content = () => {
            const agreement = window.wp.data.useSelect((select) => {
                if (method.gateway_id !== 'robokassa') {
                    return '';
                }
                const store = select('wc/store/cart');
                const cart = store && typeof store.getCartData === 'function' ? store.getCartData() : null;
                const text = cart && cart.extensions && cart.extensions.robokassa
                    ? cart.extensions.robokassa.subscription_agreement : '';
                return typeof text === 'string' ? text : '';
            }, [method.gateway_id]);
            return window.wp.element.createElement(
                window.wp.element.Fragment,
                null,
                window.wp.element.createElement(window.wp.element.RawHTML, null, settings.description || ''),
                agreement ? window.wp.element.createElement(
                    window.wp.element.RawHTML,
                    { className: 'robokassa-subscription-agreement' },
                    agreement
                ) : null
            );
        };
        window.wc.wcBlocksRegistry.registerPaymentMethod({
            name: method.gateway_id,
            label,
            content: window.wp.element.createElement(Content, null),
            edit: window.wp.element.createElement(Content, null),
            canMakePayment: ({ cart, cartTotals, paymentRequirements = [] } = {}) => {
                if (paymentRequirements.some((feature) => !(settings.supports || []).includes(feature))) {
                    return false;
                }
                if (!cartTotals || cartTotals.total_price === undefined || cartTotals.total_price === null || cartTotals.total_price === '') {
                    return true;
                }
                const minorUnit = Number(cartTotals.currency_minor_unit || 0);
                if (!Number.isInteger(minorUnit) || minorUnit < 0) {
                    return false;
                }
                const multiplier = 10 ** minorUnit;
                let total = Number(cartTotals.total_price);
                const pricing = cart && cart.extensions && cart.extensions.robokassa;
                if (pricing) {
                    total += Math.round(Number(pricing.markup_amount) * multiplier)
                        - Math.round(Number(pricing.markup_applied) * multiplier);
                }
                const amount = total / multiplier;
                const limits = settings.limits || {};
                if (amount === 0) {
                    return true;
                }
                return Number.isFinite(amount)
                    && amount > 0
                    && (limits.min === null || limits.min === undefined || amount >= limits.min)
                    && (limits.max === null || limits.max === undefined || limits.max <= 0 || amount <= limits.max);
            },
            ariaLabel: label,
            supports: { features: settings.supports || [] },
        });
    });

    function init() {
        if (window.wp.data && typeof window.wp.data.select === 'function' && window.wp.data.select('core/editor')) {
            return;
        }
        const params = new URLSearchParams(window.location.search);
        const requested = String(params.get('payment_method') || '').toLowerCase();
        const target = methods.find((method) => method.gateway_id === requested
            || String(method.alias || '').toLowerCase() === requested);
        const gateway = target ? target.gateway_id : (params.get('source') === 'robokassa_widget' ? 'robokassa' : '');
        if (gateway) {
            const choose = () => {
                const input = document.querySelector(`input[name="radio-control-wc-payment-method-options"][value="${gateway}"]`);
                if (!input || input.disabled) {
                    return false;
                }
                if (!input.checked) {
                    input.click();
                }
                return input.checked;
            };
            if (!choose()) {
                const observer = new MutationObserver(() => {
                    if (choose()) {
                        observer.disconnect();
                    }
                });
                observer.observe(document.body, { childList: true, subtree: true });
                window.setTimeout(() => observer.disconnect(), 5000);
            }
        }
        if (!configs.some(({ settings }) => Number(settings.markup) > 0)
            || !window.wp.data || typeof window.wp.data.select !== 'function' || typeof window.wp.data.subscribe !== 'function') {
            return;
        }
        let previous = '';
        let failed = '';
        let pending = false;
        const selectedMethod = () => {
            const store = window.wp.data.select('wc/store/payment');
            return store && typeof store.getActivePaymentMethod === 'function'
                ? store.getActivePaymentMethod() : '';
        };
        const update = () => {
            const api = window.wc.blocksCheckout;
            if (!api || typeof api.extensionCartUpdate !== 'function' || pending) {
                return;
            }
            const selected = selectedMethod();
            if (!selected || selected === previous || selected === failed) {
                return;
            }
            pending = true;
            Promise.resolve().then(() => api.extensionCartUpdate({ namespace: 'robokassa', data: { payment_method: selected } }))
                .then(() => {
                    previous = selected;
                    failed = '';
                })
                .catch((error) => {
                    previous = '';
                    failed = selected;
                    const data = window.wc.wcBlocksData;
                    if (data && typeof data.processErrorResponse === 'function') {
                        data.processErrorResponse(error);
                    }
                })
                .finally(() => {
                    pending = false;
                    if (selectedMethod() !== selected) {
                        update();
                    }
                });
        };
        window.wp.data.subscribe(update);
        update();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
