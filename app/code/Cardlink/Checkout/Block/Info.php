<?php

namespace Cardlink\Checkout\Block;

use Cardlink\Checkout\Helper\Tokenization;

/**
 * Information block used to display additional data regarding the payment process of the order.
 * 
 * @author Cardlink S.A.
 */
class Info extends \Magento\Payment\Block\Info
{
    /**
     * @var Tokenization
     */
    private $tokenizationHelper;

    /**
     * @param \Magento\Framework\View\Element\Template\Context $context
     * @param \Cardlink\Checkout\Helper\Tokenization $tokenizationHelper
     * @param \Magento\Payment\Model\Config $paymentConfig
     * @param array $data
     */
    public function __construct(
        \Magento\Framework\View\Element\Template\Context $context,
        \Cardlink\Checkout\Helper\Tokenization $tokenizationHelper,
        \Magento\Payment\Model\Config $paymentConfig,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->tokenizationHelper = $tokenizationHelper;
    }

    /**
     * Prepare credit card related payment info for display.
     *
     * @param \Magento\Framework\DataObject|array $transport
     * @return \Magento\Framework\DataObject
     */
    protected function _prepareSpecificInformation($transport = null)
    {
        if (null !== $this->_paymentSpecificInformation) {
            return $this->_paymentSpecificInformation;
        }
        $transport = parent::_prepareSpecificInformation($transport);
        $data = [];

        // Only execute the block code if the Cardlink Checkout payment method was used for the order.
        if ($this->getInfo()->getMethod() == \Cardlink\Checkout\Model\Config\Settings::CODE) {

            // If installments were selected, display their number.
            if (($installments = $this->getInfo()->getCardlinkInstallments()) > 1) {
                $data[(string)__('Installments')] = $installments;
            }

            // Display the card type used for the payment.
            if ($payMethod = $this->getInfo()->getCardlinkPayMethod()) {
                $data[(string)__('Credit Card Type')] = strtoupper($payMethod);
            }

            // If a stored token was used for the order. The token ID on the payment was chosen in
            // the browser, so only a card that belongs to the order's own customer is shown.
            if (($storedTokenId = $this->getInfo()->getCardlinkStoredToken()) > 0) {
                $storedToken = $this->tokenizationHelper->getCustomerStoredToken(
                    $this->getPaymentCustomerId(),
                    $storedTokenId
                );

                if ($storedToken != null) {
                    // Display the last four digits of the card and its expiration date.
                    $typeName = $this->tokenizationHelper->getCardTypeName($storedToken->type);
                    $data[(string)__('Credit Card Type')] = __(strtoupper((string) $typeName));
                    $data[(string)__('Credit Card Number')] = sprintf('xxxx-%s (%s)', $storedToken->maskedCC, $storedToken->expirationDate);
                }
            }

            // Display the payment status (if the customer either proceeded with the payment, explicitly canceled or any other payment gateway event).
            if ($payStatus = $this->getInfo()->getCardlinkPayStatus()) {
                $data[(string)__('Payment Status')] = __(strtoupper($payStatus));
            }

            // Display the payment reference number of a successful transaction.
            if ($payRef = $this->getInfo()->getCardlinkPayRef()) {
                $data[(string)__('Payment Reference')] = $payRef;
            }

            // Display the transaction ID, whether successful or not.
            if ($txId = $this->getInfo()->getCardlinkTxId()) {
                $data[(string)__('Transaction ID')] = $txId;
            }
        }

        return $transport->setData(array_merge($data, $transport->getData()));
    }

    /**
     * The customer of the order or cart this payment belongs to; 0 for a guest.
     *
     * @return int
     */
    private function getPaymentCustomerId()
    {
        $info = $this->getInfo();

        if ($info instanceof \Magento\Sales\Model\Order\Payment && $info->getOrder()) {
            return (int) $info->getOrder()->getCustomerId();
        }

        if ($info instanceof \Magento\Quote\Model\Quote\Payment && $info->getQuote()) {
            return (int) $info->getQuote()->getCustomerId();
        }

        return 0;
    }
}
