<?php
declare(strict_types=1);

namespace Cardlink\Checkout\Block;

use Cardlink\Checkout\Service\InlineScriptRenderer;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

/**
 * Renders the form that re-posts the payment gateway's response to payment/response
 * from the store's own origin (see Controller\Payment\ReturnRelay).
 *
 * Magento's own Magento_Payment::transparent/redirect.phtml is not used: it submits from an
 * inline onload attribute, which a storefront Content Security Policy without 'unsafe-inline'
 * blocks. The submit script here is allowed by its hash instead, and a visible button remains
 * for a browser that runs no script.
 */
class ReturnRelay extends Template
{
    const FORM_NAME = 'cardlink_return_relay';

    /** @var InlineScriptRenderer */
    private $inlineScriptRenderer;

    public function __construct(Context $context, InlineScriptRenderer $inlineScriptRenderer, array $data = [])
    {
        parent::__construct($context, $data);
        $this->inlineScriptRenderer = $inlineScriptRenderer;
    }

    /**
     * @return string
     */
    public function getRedirectUrl(): string
    {
        return $this->_urlBuilder->getUrl('cardlink_checkout/payment/response', ['_secure' => true]);
    }

    /**
     * The gateway's response fields, passed on unchanged so the digest still verifies.
     *
     * @return string[]
     */
    public function getPostParams(): array
    {
        $params = [];
        foreach ((array) $this->getRequest()->getPostValue() as $name => $value) {
            if (is_string($value)) {
                $params[(string) $name] = $value;
            }
        }
        return $params;
    }

    /**
     * @return string
     */
    public function getAutoSubmitScript(): string
    {
        // Called through the prototype so a posted field named "submit" cannot shadow it.
        return $this->inlineScriptRenderer->render(
            'HTMLFormElement.prototype.submit.call(document.forms["' . self::FORM_NAME . '"]);'
        );
    }
}
