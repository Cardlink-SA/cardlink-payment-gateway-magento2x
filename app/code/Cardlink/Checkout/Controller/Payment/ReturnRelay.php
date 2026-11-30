<?php
declare(strict_types=1);

namespace Cardlink\Checkout\Controller\Payment;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\LayoutFactory;

class ReturnRelay implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /** @var Http */
    private $request;

    /** @var LayoutFactory */
    private $layoutFactory;

    /** @var RawFactory */
    private $rawFactory;

    public function __construct(Http $request, LayoutFactory $layoutFactory, RawFactory $rawFactory)
    {
        $this->request = $request;
        $this->layoutFactory = $layoutFactory;
        $this->rawFactory = $rawFactory;
    }

    public function execute(): ResultInterface
    {
        $fields = (array) $this->request->getPostValue();
        if (!$fields || count(array_filter($fields, 'is_string')) !== count($fields)) {
            return $this->rawFactory->create()->setHttpResponseCode(400)->setContents('Invalid payment response.');
        }

        $result = $this->layoutFactory->create();
        $result->addDefaultHandle();
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('Referrer-Policy', 'no-referrer', true);
        return $result;
    }

    public function validateForCsrf(RequestInterface $request): bool
    {
        // The response controller verifies the Cardlink signature after the relay.
        return true;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }
}
