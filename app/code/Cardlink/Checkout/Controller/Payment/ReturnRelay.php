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

/**
 * First stop for the customer's browser coming back from the payment gateway.
 *
 * The gateway posts its response cross-site, so a SameSite=Lax session cookie is not sent.
 * This action runs without a session (see Plugin\ReturnRelaySessionChecker), so it does not
 * replace the customer's session cookie with a new one, and renders a page that re-posts the
 * same fields to payment/response from the store's own origin, where the cookie is sent.
 */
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
        if (!$fields || !$this->allValidStrings($fields)) {
            return $this->rawFactory->create()->setHttpResponseCode(400)->setContents('Invalid payment response.');
        }

        $result = $this->layoutFactory->create();
        $result->addDefaultHandle();
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('Referrer-Policy', 'no-referrer', true);
        return $result;
    }

    /**
     * Every field must be a UTF-8 string: the relay page escapes each value into an HTML
     * attribute, and Magento's escaper throws on invalid UTF-8. The gateway's own form posts
     * UTF-8, so only a forged request fails here.
     *
     * @param array $fields
     * @return bool
     */
    private function allValidStrings(array $fields): bool
    {
        foreach ($fields as $name => $value) {
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || !mb_check_encoding((string) $name, 'UTF-8')) {
                return false;
            }
        }
        return true;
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
