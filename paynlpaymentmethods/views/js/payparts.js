(function ($) {
    'use strict';

    var payPartsCardComponent = null;
    var payPartsSessionId = null;
    var payPartsReferenceAdded = false;
    var payPartsReference = null;
    var payPartsInitInProgress = false;

    function getPayPartsConfig() {
        return window.paynlPayParts || null;
    }

    function getSelectedPaymentOptionId() {
        var $checked = $('input[name="payment-option"]:checked');
        if (!$checked.length) {
            return null;
        }

        var optionId = $checked.attr('id');
        if (!optionId) {
            return null;
        }

        var $input = $('#pay-with-' + optionId + '-form')
            .find('input[name="payment_option_id"]')
            .first();

        if (!$input.length) {
            $input = $('#' + optionId + '-additional-information')
                .find('input[name="payment_option_id"]')
                .first();
        }

        if (!$input.length) {
            $input = $('form.paynl-payparts input[name="payment_option_id"]').first();
        }

        return $input.length ? String($input.val()) : null;
    }

    function isPayPartsMethodSelected() {
        var config = getPayPartsConfig();
        if (!config) {
            return false;
        }

        return getSelectedPaymentOptionId() === String(config.paymentOptionId);
    }

    function ensurePayPartsSdkLoaded() {
        var config = getPayPartsConfig();
        if (window.PayPartsSDK || !config || !config.sdkUrl) {
            return;
        }

        if (document.querySelector('script[data-payparts-sdk="1"]')) {
            return;
        }

        var script = document.createElement('script');
        script.type = 'module';
        script.src = config.sdkUrl;
        script.dataset.paypartsSdk = '1';
        document.head.appendChild(script);
    }

    function waitForPayPartsSdk(timeoutMs) {
        timeoutMs = timeoutMs || 10000;
        ensurePayPartsSdkLoaded();

        return new Promise(function (resolve, reject) {
            var started = Date.now();

            function check() {
                if (window.PayPartsSDK) {
                    resolve(window.PayPartsSDK);
                    return;
                }

                if (Date.now() - started >= timeoutMs) {
                    reject(new Error('PayPartsSDK not loaded'));
                    return;
                }

                setTimeout(check, 100);
            }

            check();
        });
    }

    function initSession(force) {
        var config = getPayPartsConfig();
        if (!config || !config.sessionUrl) {
            return Promise.resolve(false);
        }

        if (!$('#card-section').length) {
            return Promise.resolve(false);
        }

        if (payPartsInitInProgress) {
            return Promise.resolve(false);
        }

        if (payPartsCardComponent && !force) {
            return Promise.resolve(true);
        }

        payPartsInitInProgress = true;

        return $.ajax({
            url: config.sessionUrl,
            type: 'POST',
            dataType: 'json'
        }).then(function (data) {
            if (!data || !data.success || !data.data || !data.data.sessionToken) {
                console.error('PayParts session failed', data);
                payPartsInitInProgress = false;
                return false;
            }

            return initPayment(data.data.sessionToken, data.data.sessionId)
                .then(function () {
                    return true;
                })
                .catch(function (error) {
                    console.error('PayParts init failed', error);
                    return false;
                })
                .finally(function () {
                    payPartsInitInProgress = false;
                });
        }, function (xhr) {
            console.error('PayParts session request failed', xhr && xhr.responseText ? xhr.responseText : xhr);
            payPartsInitInProgress = false;
            return false;
        });
    }

    async function initPayment(sessionToken, sessionId) {
        var config = getPayPartsConfig();
        if (!config || sessionToken == null) {
            return;
        }

        await waitForPayPartsSdk();

        payPartsSessionId = sessionId;
        payPartsReferenceAdded = false;
        payPartsReference = null;
        payPartsCardComponent = null;

        var checkout = await window.PayPartsSDK.init({
            sessionToken: sessionToken,
            apiUrl: config.apiUrl,
            language: config.language || 'nl',
            country: config.country || 'NL',
            debugMode: !!config.debugMode,
            creditCardOptions: {
                hideSubmitButton: true
            }
        });

        checkout.events = {
            onReady: function (event) {
                event.resolve();
            },
            onSubmit: function (event) {
                if (payPartsReferenceAdded) {
                    event.resolve({ reference: String(payPartsReference) });
                    return;
                }

                $.ajax({
                    url: config.orderUrl,
                    type: 'POST',
                    data: { sessionId: payPartsSessionId },
                    dataType: 'json'
                }).done(function (data) {
                    if (!data || !data.success || !data.reference) {
                        event.reject(new Error(data && data.error ? data.error : 'Order creation failed'));
                        return;
                    }

                    payPartsReference = data.reference;
                    payPartsReferenceAdded = true;
                    event.resolve({ reference: String(payPartsReference) });
                }).fail(function () {
                    event.reject(new Error('Order creation failed'));
                });
            },
            onSuccess: function (event) {
                var separator = event.returnUrl.indexOf('?') === -1 ? '?' : '&';
                var finishUrl = event.returnUrl
                    + separator + 'id=' + encodeURIComponent(event.orderId)
                    + '&reference=' + encodeURIComponent(payPartsReference || '')
                    + '&statusCode=' + encodeURIComponent(event.paymentStatus && event.paymentStatus.action ? event.paymentStatus.action : '')
                    + '&statusAction=' + encodeURIComponent(event.paymentStatus && event.paymentStatus.code ? event.paymentStatus.code : '');

                function goFinish() {
                    window.location.href = finishUrl;
                    event.resolve();
                }

                if (config.linkUrl && payPartsSessionId && event.orderId) {
                    $.ajax({
                        url: config.linkUrl,
                        type: 'POST',
                        data: {
                            sessionId: payPartsSessionId,
                            orderId: event.orderId
                        },
                        dataType: 'json'
                    }).always(function () {
                        goFinish();
                    });
                    return;
                }

                goFinish();
            },
            onError: function (event) {
                console.error('PayParts payment error', event);
                event.resolve();
            }
        };

        payPartsCardComponent = checkout.prepare('card-payments');
        await payPartsCardComponent.bind('#card-section');
    }

    function submitPayParts(e) {
        if (!isPayPartsMethodSelected()) {
            return true;
        }

        if (e) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }

        function doSubmit() {
            if (!payPartsCardComponent) {
                console.error('PayParts card component not ready');
                return false;
            }
            payPartsCardComponent.submit();
            return false;
        }

        if (payPartsCardComponent) {
            return doSubmit();
        }

        initSession(true).then(function (ready) {
            if (ready) {
                doSubmit();
            }
        });

        return false;
    }

    function bindPlaceOrderIntercept() {
        document.addEventListener('click', function (e) {
            var target = e.target;
            if (!target) {
                return;
            }

            var button = target.closest
                ? target.closest('#payment-confirmation button, #payment-confirmation input[type="submit"], button[name="confirmOrder"]')
                : null;

            if (!button) {
                return;
            }

            if (!isPayPartsMethodSelected()) {
                return;
            }

            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();
            submitPayParts(e);
        }, true);

        $(document).on('submit', 'form.paynl-payparts, #pay-with-payment-option-form form.paynl, form.js-payment-option-form', function (e) {
            if (!isPayPartsMethodSelected() && !$(this).hasClass('paynl-payparts')) {
                return;
            }

            if ($(this).hasClass('paynl-payparts') || isPayPartsMethodSelected()) {
                return submitPayParts(e);
            }
        });

        $(document).on('submit', 'form.paynl-payparts', function (e) {
            return submitPayParts(e);
        });
    }

    $(function () {
        if (!getPayPartsConfig()) {
            return;
        }

        initSession(false);
        bindPlaceOrderIntercept();

        $(document).on('change', 'input[name="payment-option"]', function () {
            if (isPayPartsMethodSelected()) {
                initSession(!payPartsCardComponent);
            }
        });
    });
})(jQuery);
