/**
 * WooCommerce Blocks payment method for RT Bank Transfer.
 *
 * BK-08: nothing here intercepts Place Order. WooCommerce Blocks submits the
 * checkout through the Store API, which runs every validation (stock, terms,
 * captcha / anti-fraud hooks, this gateway's validators) and then calls
 * process_payment(). The redirect it returns sends the shopper to RT's
 * payment page; RT returns them to the shop afterwards.
 *
 * The only data this component contributes is the consent checkbox (when the
 * merchant enabled it), passed to the gateway as payment method data so
 * validate_fields() sees it exactly as in the classic checkout.
 */
(function () {
    const { registerPaymentMethod } = window.wc?.wcBlocksRegistry || {};
    const { createElement, RawHTML, useState, useEffect, Fragment } = window.wp?.element || {};
    const { getSetting } = window.wc?.wcSettings || {};

    if (typeof registerPaymentMethod !== 'function' || typeof createElement !== 'function') {
        return;
    }

    const PAYMENT_METHOD = 'rt_bank_transfer';

    const settings =
        (window.wc?.wcSettings?.getPaymentMethodData?.(PAYMENT_METHOD)) ||
        (typeof getSetting === 'function' ? getSetting(PAYMENT_METHOD + '_data', {}) : {}) ||
        {};

    const label = settings.title || 'Bank transfer (ACH)';
    const description = settings.description || '';
    const showConsent = settings.show_consent_checkbox === true;

    /**
     * Content shown when the method is selected: the description, the
     * redirect notice and, if enabled, the consent checkbox whose value is
     * handed to the gateway on payment setup.
     */
    const Content = function (props) {
        const { eventRegistration, emitResponse } = props;
        const { onPaymentSetup } = eventRegistration;
        const [consent, setConsent] = useState(false);

        useEffect(
            function () {
                const unsubscribe = onPaymentSetup(function () {
                    if (showConsent && !consent) {
                        return {
                            type: emitResponse.responseTypes.ERROR,
                            message:
                                'You must consent to the collection of your data to process this payment.',
                            messageContext: emitResponse.noticeContexts.PAYMENTS,
                        };
                    }
                    return {
                        type: emitResponse.responseTypes.SUCCESS,
                        meta: {
                            paymentMethodData: {
                                rtbtch_consent: consent ? 'on' : '',
                                rtbtch_nonce: settings.consent_nonce || '',
                            },
                        },
                    };
                });
                return unsubscribe;
            },
            [onPaymentSetup, consent, emitResponse]
        );

        const children = [];

        if (description) {
            children.push(
                createElement(RawHTML, { key: 'description', className: 'rt-bank-transfer-description' }, description)
            );
        }

        if (settings.redirect_notice) {
            children.push(
                createElement('p', { key: 'notice', className: 'rt-bank-transfer-redirect-notice' }, settings.redirect_notice)
            );
        }

        if (showConsent) {
            children.push(
                createElement(
                    'p',
                    { key: 'consent', className: 'form-row form-row-wide rt-bank-transfer-consent' },
                    createElement(
                        'label',
                        { htmlFor: 'rtbtch_consent' },
                        createElement('input', {
                            type: 'checkbox',
                            id: 'rtbtch_consent',
                            name: 'rtbtch_consent',
                            checked: consent,
                            onChange: function (e) {
                                setConsent(!!e.target.checked);
                            },
                        }),
                        ' ' + (settings.consent_label || 'I consent to the collection of my data to process this payment')
                    )
                )
            );
        }

        return createElement(Fragment || 'div', {}, children);
    };

    /**
     * The option's title, with the RT logo on the right as WooCommerce shows
     * other payment logos.
     */
    const Label = function (props) {
        const c = (props && props.components) || {};
        const text = c.PaymentMethodLabel ? createElement(c.PaymentMethodLabel, { text: label }) : createElement('span', null, label);
        if (!settings.icon) {
            return text;
        }
        const logo = c.PaymentMethodIcons
            ? createElement(c.PaymentMethodIcons, { icons: [{ id: 'rt', src: settings.icon, alt: 'RT' }], align: 'right' })
            : createElement('img', { src: settings.icon, alt: 'RT', width: 24, height: 24 });
        return createElement(
            'span',
            { style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '8px', width: '100%' } },
            text,
            logo
        );
    };

    const methodConfig = {
        name: settings.id || PAYMENT_METHOD,
        label: createElement(Label, {}),
        ariaLabel: label,

        content: createElement(Content, {}),

        edit: createElement('div', { className: 'rt-bank-transfer-edit' }, label),

        canMakePayment: function () {
            return settings.can_pay !== false;
        },

        supports: {
            features: settings.supports || ['products'],
        },
    };

    if (settings.title && settings.isActive) {
        registerPaymentMethod(methodConfig);
    }
})();
