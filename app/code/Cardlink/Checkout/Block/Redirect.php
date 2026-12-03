<?php

namespace Cardlink\Checkout\Block;

/**
 * Block used for rendering the data form for the page redirecting the customers to the payment gateway.
 * 
 * @author Cardlink S.A.
 */
class Redirect extends \Magento\Framework\View\Element\Template
{
    // Mark as private so it’s not stored in FPC output
    protected function _isScopePrivate()
    {
        return true;
    }

    // If you also override cache lifetime, returning null is fine here.
    public function getCacheLifetime()
    {
        return null; // not cached as a block fragment
    }

    /**
     * Retrieve the block data of the redirection form.
     * 
     * @return array
     */
    public function getFormData()
    {
        return $this->getData('formData');
    }

    /**
     * Retrieve the URL of the payment gateway that the transaction request will be sent to.
     * 
     * @return string
     */
    public function getPaymentGatewayUrl()
    {
        return $this->getData('paymentGatewayUrl');
    }

    /**
     * Retrieve the rendered HTML code of the payment gateway redirection form.
     * 
     * @param bool $autoSubmit Determine whether the form will be automatically submitted when the page load event fires.
     * @return string
     */
    public function getRedirectForm($autoSubmit = true)
    {
        $ret = '<form name="cardlink_checkout" method="post" target="_self" action="' . $this->escapeHtmlAttr($this->getPaymentGatewayUrl()) . '">' . PHP_EOL;
        foreach ($this->getFormData() as $formFieldKey => $formFieldValue) {
            $ret .= '<input type="hidden" name="' . $this->escapeHtmlAttr($formFieldKey) . '" value="' . $this->escapeHtmlAttr($formFieldValue) . '" />' . PHP_EOL;
        }
        $ret .= '</form>' . PHP_EOL;

        if ($autoSubmit) {
            $ret .= \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\Cardlink\Checkout\Service\InlineScriptRenderer::class)
                ->render(' window.addEventListener("load", function() { document.forms["cardlink_checkout"].submit(); }); ') . PHP_EOL;
        }

        return $ret;
    }
}
