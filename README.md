# Cardlink Checkout Payment Gateway for Magento 2.x

- Contributors: cardlink
- Tags: payments, payment-gateway
- Requires at least: 2.2.6
- Tested up to: 2.4.8
- Requires PHP: 7.x - 8.x
- License: GPLv2 or later
- License URI: http://www.gnu.org/licenses/gpl-2.0.html

## Changelog
- **1.3.8**
  - Security hardening.
  - Fix customers being logged out when returning from the payment gateway with SameSite=Lax cookies; SameSite=None cookie settings are no longer required on Magento 2.3.1 and later.
  - Notify administrators in the admin panel when a new module version is published.
- **1.3.7**
  - Fix orders not being created for a captured payment when the address contains characters Magento rejects (e.g. parentheses in the city), and stop retries from consuming new order increment IDs.
- **1.3.6**
  - Fix card payments being wrongly rejected with "Invalid payment response received."; card payment responses are now verified with the card shared secret.
- **1.3.5**
  - Add diagnostic logging (shown when "Log debug info" is enabled) to help trace payment-response signature failures on multistore installations. Shared secrets are never written to the log.
- **1.3.4**
  - Fix capture failing under PHP 8.5 even though the payment succeeded at the gateway.
  - A PHP notice during a gateway call is no longer treated as a failed transaction.
  - Fix a successful capture being rejected when the gateway returns an empty `ErrorCode`.
  - Fix a PHP 8.5 deprecation notice on every page render from the CSP policy plugin.
  - Speed up the admin order page by not querying the gateway when no Void button is shown.
- **1.3.3**
  - Fix exception on the payment response page when "Create order and hold stock" is set to No. The order ID sent to the gateway carried its random suffix twice, so the response no longer resolved back to the quote and no order was created.
  - Fix "Original transaction is not found" (error code O2) on capture, refund and void. Stores upgraded from an earlier version never received the `cardlink_order_id` column, so the gateway transaction reference was lost on save. The column is now added on `bin/magento setup:upgrade`, and existing orders fall back to the reference recorded with the payment transaction.
  - Prevent a replayed gateway response or background confirmation from placing a second order for the same quote.
  - Silence the "Implicitly marking parameter as nullable is deprecated" notices raised by the payment method adapter under PHP 8.4.
- **1.3.2**
  - Fix bug with guest checkout under Magento 2.3.7.
- **1.3.1**
  - Fix bug with activation under Magento 2.3.7.
- **1.3.0**
  - Support for background confirmations.
  - Support secondary transactions (capture, refund, cancel) through VPOS XML API calls.
- **1.2.5**
  - Fixes for PHP 7.x support.
- **1.2.4**
  - Remove requirement for IRIS customer code configuration setting. (If you already use IRIS with your own seller id, DO NOT install the new version!)
- **1.2.3**
  - Add Cardlink and Worldline as IRIS business partners. (If you already use IRIS with your own seller id, DO NOT install the new version!)
  - Various fixes for IRIS payments.
- **1.2.2**
  - Fix minor IRIS redirection issues.
  - Enforce Terms and Conditions acceptance requirement on checkout.
- **1.2.1**
  - Minor fixes in the cron task and related admin field.
  - Limit added to that field with a valid range of 10-60 minutes. Leave empty to disable feature.
  - Updated README.
- **1.2.0**
  - Added configurable order creation and stock management (option to create order before or after successful payment)
  - Enhanced automatic order cancellation system (option to configure expiration time)
  - Updated README.
- **1.1.2**
  - Require merchant information when activating payment methods.
- **1.1.1**
  - Minor fixes.
  - Updated README.
  - Added check for payment method code in OrderPaymentSaveBefore observer.
- **1.1.0**
  - Added support for IRIS payments.
- **1.0.5**
  - Fixed guest checkout bug.
- **1.0.4**
  - Minor bug fixes.
- **1.0.3**
  - Order creation only happens after successful payment.
  - Fixed bug with credit memo creation.
  - Fixed bug with reorder in admin.
- **1.0.2**
  - Fixed a bug that failed checkout with PayPal Standard.
  - Changed auto cancel order period to 60 minutes.
- **1.0.1**
  - Only send order confirmation email to customer when the order has been successfully paid for.
  - Auto cancel order after 30 minutes in pending payment state.
- **1.0.0**
  - Initial release

## Support tickets

In case that you face any technical issue during the installation process, you can contact the Cardlink e-commerce team at ecommerce_support@cardlink.gr.

## Description

Cardlink Payment Gateway allows you to accept payment through various schemes such as Visa, Mastercard, Maestro, American Express, Diners, Discover cards on your website, with or without variable installments.
This module aims to offer new payment solutions to Cardlink merchants for their Magento 2.x online store without having web development knowledge. However, for the initial module installation some technical knowledge will be required.

Merchants with e-shops (redirect cases only) will be able to integrate the Cardlink Payment Gateway into their checkout page using the CSS layout that they want. They can also choose between the redirect and IFRAME options for the payment environment. Once the payment is made, the customer returns to the online store and the order is updated.
Once you have completed the requested tests and any changes to your website, you can activate your account and start accepting payments. 

## Features

1. A dropdown option for instance between Worldline, Nexi and Cardlink.
2. Option to enable test environment (sandbox). All transactions will be re-directed to the endpoint that represents the production environment by default. The endpoint will be different depending on which acquirer has been chosen from instance dropdown option.
3. Ability to define the maximum number of installments regardless of the total order amount.
4. Ability to define the ranges of the total order amounts and the maximum number of installments for each range.
5. Option for pre-authorization or sale transactions.
6. Option for a user tokenization service. The card token will be stored at the merchant’s e-shop database and will be used by customers to auto-complete future payments. 
7. In-store checkout option: the merchant can configure the payment process to take place inside a pop up with IFRAME to mask the redirection process from the customers.
8. A text field for providing the absolute or relative (to Cardlink Payment Gateway location on server) URL of custom CSS stylesheet, to apply custom CSS styles in the payment page.
9. Translation ready for Greek & English languages.
10. Configurable automatic cancellation of pending orders.
11. Only send the order confirmation email to the customer after a successful payment.
12. Support for IRIS payments for Worldline, Nexi and Cardlink acquirers.
13. The IFRAME feature is not supported for IRIS payments.
14. Configurable order creation (before or after successful payment).


## Background Confirmation Endpoint (Webhook)

The module provides a background confirmation endpoint for server-to-server (S2S) notifications from the payment gateway. This endpoint processes the same payment confirmation data as the regular Response controller but returns a JSON response instead of redirecting the user.

Configure this URL in the Cardlink VPOS back-office as the **background confirmation URL** for your merchant account:

```
https://<your-magento-store>/cardlink_checkout/payment/backgroundconfirmation
```

### Endpoint Details

| Property | Value |
|----------|-------|
| **URL** | `https://<your-magento-store>/cardlink_checkout/payment/backgroundconfirmation` |
| **Relative Path** | `/cardlink_checkout/payment/backgroundconfirmation` |
| **HTTP Method** | `POST` |
| **Content-Type** | `application/json` (response) |

### Security

The endpoint does **not** require HTTP authentication credentials, but every request is validated before processing:

- The `User-Agent` header must identify the Cardlink gateway HTTP client.
- The request must arrive over HTTPS in production (non-HTTPS is only allowed in sandbox/test mode).
- All required fields (`Status`, `OrderId`, `Digest`, `MerchantId`) must be present.
- The HMAC-SHA256 cryptographic signature (`Digest`) is verified against the shared secret configured for the payment method (standard card, IRIS).
- The `MerchantId` in the request must match the merchant ID in the module configuration.

Requests that fail any of these checks are rejected with HTTP 400.

### JSON Response Format

```json
{
    "success": true,
    "status": "ok",
    "message": "Payment processed successfully",
    "order_id": 123,
    "order_increment_id": "000000001",
    "order_state": "processing",
    "order_status": "processing"
}
```

### Response Status Values

| Status | Description |
|--------|-------------|
| `ok` | Payment was successfully processed |
| `processed` | Failed/canceled payment was processed |
| `already_processed` | Order was already processed (idempotent) |
| `error` | Invalid signature or unknown payment status |

### HTTP Response Codes

| Code | Description |
|------|-------------|
| `200` | Request processed successfully |
| `400` | Invalid request (bad signature, missing fields, or unknown status) |
| `500` | Internal server error |

## Installation

You need to manually upload the contents of the .zip file of the module’s latest version to your server’s web root folder that your Magento store is installed.
You will first need to extract the file’s contents to a temporary folder. Then, go to the ``Cardlink\Checkout\Controller\Payment`` folder.
If you are using previous Magento version 2.2.x, replace the ``Response.php`` file with the contents of file ``Response-v2.2.php``.
A message will be displayed during Magento 2 setup commands if this file has not been replaced, so that the administrator is aware.

Depending on your hosting provider, you will probably have to be familiar with the process of transferring files using an FTP or SFTP client. If no FTP/SFTP access is provided, use your hosting provider’s administration panel to upload the folders to the folder of your Magento installation. 

Using an SSH console, go to your web root folder (or the folder your Magento store is installed) and execute the following commands to enable the extension and execute its installation scripts.

```
# bin/magento module:enable Cardlink_Checkout 
# bin/magento setup:upgrade
# bin/magento setup:di:compile
```

### Cookie Settings (SameSite)

The payment gateway sends the customer back to your store with a form post from its own domain. Browsers do not send cookies with ``SameSite=Lax`` (Magento's default) on such a cross-site post, so without special handling the customer would return without their session and be logged out.

Whether you need to change your hosting settings depends on your Magento version:

| Magento version | Module version | Cookie settings |
|---|---|---|
| 2.3.1 and later | 1.3.8 and later | **No changes needed** |
| 2.2.6 – 2.3.0 | any | ``SameSite=None`` required |
| any | before 1.3.8 | ``SameSite=None`` required |

Where ``SameSite=None`` is required, follow the instructions below. On Magento 2.3.1 and later, upgrading the module to 1.3.8 removes the need for them.

From version 1.3.8, on Magento 2.3.1 and later, the gateway returns the customer to an intermediate page of the module that does not open a session. That page immediately forwards the payment result to your store from your store's own domain, so the browser includes the customer's session cookie and they stay logged in.

If your store already sets ``SameSite=None`` using the instructions below, you can leave those settings in place after upgrading; the module works with either setting.

#### SameSite=None Settings (Magento 2.2.6 – 2.3.0, or module before 1.3.8)

The following configuration instructions will set ``SameSite=None`` on all cookies set by your store, so customer sessions persist after returning from the payment gateway.

##### Apache Web Server

For hosting solutions running the Apache web server software, you will need to add the following lines to your web site’s root ``.htaccess`` file. Make sure the ``mod_headers`` Apache module is installed and active.

```
<IfModule mod_headers.c>
Header always edit Set-Cookie ^(.*)$ $1;SameSite=None;Secure
</IfModule>
```

##### Nginx Web Server

If your hosting provider uses the Nginx web server instead, you will need to add/edit the following lines of code to your virtual host’s configuration file.

```
location / {
    proxy_cookie_path / "/; SameSite=None; Secure";
    …
}
```

##### Plesk Hosting Control Panel

If you are using Plesk and nginx in proxy mode, under ``Apache & nginx Setting for ... > Additional nginx directives`` add only the following line:

```
proxy_cookie_path / "/; SameSite=None; Secure";
```

If you are only using Apache, add the following configuration lines in the ``Additional Apache directives`` section on the same page. By default, Plesk has the Apache ``mod_headers`` module installed and active; however, verify that this is the case for your Plesk installation.

```
<IfModule mod_headers.c>
Header always edit Set-Cookie ^(.*)$ $1;SameSite=None;Secure
</IfModule>
```

##### Custom or Unknown Hosting

If you do not have full control of your hosting services, or not very confident with such changes, you can try installing the [Veriteworks CookieFix](https://github.com/Veriteworks/CookieFix) extension.
Follow the instructions on the extension's GitHub page and set the SameSite setting to None.


If you are still unsure or unfamiliar with the actions described above, please ask a trained IT person or contact your hosting provider to do them for you.

## Screenshots

1. The Cardlink Payment Gateway settings screen used to configure the main Cardlink gateway (``Stores > Configuration > Sales > Payment Methods``).

![screencapture-admin-admin-system-config-edit-section-payment](README-FILES/screencapture-admin-admin-system-config-edit-section-payment.png)

2. This is the front end of the Cardlink Payment Gateway plugin, located on the checkout page.

![screencapture-checkout](README-FILES/screencapture-checkout.png)

3. To set up IRIS payments, you will need to have the Merchant ID and Shared Secret specifically issued for use with IRIS. Other settings are similar to the ones for Card Payments.

![screen-capture-admin-system-iris-configuration](README-FILES/screen-capture-admin-system-iris-configuration.png)

4. To create orders (and thus hold stock) before successful payment, set the option to Yes. Setting the option to No will create the order after successful payment. Forgotten or pending order payment requests are automatically cancelled after the expiration time.

![screen-capture-create-order-cancel-order](README-FILES/screen-capture-create-order-cancel-order.png)

