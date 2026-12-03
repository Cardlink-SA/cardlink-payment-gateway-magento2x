/*browser:true*/
/*global define*/
/**
 * Open cardlink_checkout/payment/redirect, which places the order and posts it to the
 * payment gateway. The action only accepts a POST carrying the form key, so it cannot be
 * triggered by a link or image on another site.
 */
define(['jquery', 'mage/url'], function ($, url) {
    'use strict';

    /**
     * @param {HTMLIFrameElement} [iframe] Load the gateway inside this IFRAME instead of the page.
     */
    return function (iframe) {
        var form = document.createElement('form'),
            input = document.createElement('input'),
            config = window.checkoutConfig || {};

        form.method = 'post';
        form.action = url.build('cardlink_checkout/payment/redirect');
        form.style.display = 'none';

        input.type = 'hidden';
        input.name = 'form_key';
        input.value = config.formKey || $('input[name="form_key"]').first().val() || '';
        form.appendChild(input);

        if (iframe) {
            // A form can only target a named browsing context. The template names the IFRAME;
            // for a theme override without the name, naming the element is not enough (the
            // browser keeps the window name it was created with), so name its window too.
            if (!iframe.getAttribute('name')) {
                iframe.setAttribute('name', 'cardlink_checkout_gateway_frame');
                try {
                    iframe.contentWindow.name = 'cardlink_checkout_gateway_frame';
                } catch (e) {
                    // A cross-origin page is still loaded in the frame; it keeps its own name.
                }
            }
            form.target = iframe.getAttribute('name');
        }

        document.body.appendChild(form);
        // Through the prototype, so a page element named "submit" cannot shadow the method.
        HTMLFormElement.prototype.submit.call(form);
        document.body.removeChild(form);
    };
});
