<?php

declare(strict_types=1);

namespace Cardlink\Checkout\Plugin\Controller;

use Cardlink\Checkout\Helper\Data;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\Controller\ResultFactory;

/**
 * Answers 404 on the Google Pay / Apple Pay endpoints while that payment method is disabled.
 *
 * The routes exist whether or not the method is offered at checkout, so without this guard
 * the wallet controllers - which sign data and talk to the gateway - stay reachable on
 * stores that never enabled them.
 */
class WalletEnabledGuard
{
    /** @var Data */
    private $dataHelper;

    /** @var ResultFactory */
    private $resultFactory;

    public function __construct(Data $dataHelper, ResultFactory $resultFactory)
    {
        $this->dataHelper = $dataHelper;
        $this->resultFactory = $resultFactory;
    }

    /**
     * @param ActionInterface $subject
     * @param callable $proceed
     * @return mixed
     */
    public function aroundExecute(ActionInterface $subject, callable $proceed)
    {
        // The interceptor's class name still carries the controller's, e.g. "...\ApplePayInit\Interceptor".
        $class = get_class($subject);
        $enabled = strpos($class, '\\ApplePay') !== false
            ? $this->dataHelper->isApplePayEnabled()
            : $this->dataHelper->isGooglePayEnabled();

        if (!$enabled) {
            return $this->resultFactory->create(ResultFactory::TYPE_RAW)
                ->setHttpResponseCode(404)
                ->setContents('');
        }

        return $proceed();
    }
}
