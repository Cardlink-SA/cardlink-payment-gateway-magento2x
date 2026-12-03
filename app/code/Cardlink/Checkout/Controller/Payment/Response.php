<?php

namespace Cardlink\Checkout\Controller\Payment;

use Cardlink\Checkout\Logger\Logger;
use Cardlink\Checkout\Model\ApiFields;
use Cardlink\Checkout\Model\PaymentStatus;
use Cardlink\Checkout\Helper\Data;
use Cardlink\Checkout\Helper\Payment;
use Cardlink\Checkout\Service\CallbackLock;
use Cardlink\Checkout\Service\Diagnostics;
use Cardlink\Checkout\Service\OrderLookup;
use Exception;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Controller action to handle payment gateway responses.
 * Validates, processes, and redirects based on the payment response.
 *
 * IMPORTANT: This controller requires Magento 2.3.0 or higher due to its use of
 * CsrfAwareActionInterface and HttpPostActionInterface. For Magento 2.2.x compatibility,
 * use Response-v2.2.php instead.
 *
 * @author Cardlink S.A.
 */
class Response extends Action implements CsrfAwareActionInterface, HttpPostActionInterface, \Magento\Framework\App\PageCache\NotCacheableInterface
{
    /** @var FormKey */
    protected $formKey;

    /** @var Logger */
    protected $logger;

    /** @var UrlInterface */
    private $urlBuilder;

    /** @var Session */
    private $checkoutSession;

    /** @var ManagerInterface */
    protected $messageManager;

    /** @var Data */
    private $dataHelper;

    /** @var Payment */
    private $paymentHelper;

    /** @var RedirectFactory */
    protected $resultRedirectFactory;

    /** @var OrderFactory */
    protected $orderFactory;

    /**
     * @var QuoteFactory
     */
    protected $quoteFactory;

    /**
     * @var QuoteManagement
     */
    protected $quoteManagement;

    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var OrderLookup
     */
    private $orderLookup;

    /**
     * @var Diagnostics
     */
    private $diagnostics;

    /**
     * @var CallbackLock
     */
    private $callbackLock;

    /**
     * Response constructor.
     *
     * @param Context $context
     * @param Session $checkoutSession
     * @param ManagerInterface $messageManager
     * @param UrlInterface $urlBuilder
     * @param RedirectFactory $resultRedirectFactory
     * @param Logger $logger
     * @param Data $dataHelper
     * @param Payment $paymentHelper
     * @param OrderFactory $orderFactory
     * @param OrderLookup $orderLookup
     * @param FormKey $formKey
     * @param Diagnostics|null $diagnostics
     * @param CallbackLock|null $callbackLock
     */
    public function __construct(
        Context $context,
        Session $checkoutSession,
        ManagerInterface $messageManager,
        UrlInterface $urlBuilder,
        RedirectFactory $resultRedirectFactory,
        Logger $logger,
        Data $dataHelper,
        Payment $paymentHelper,
        OrderFactory $orderFactory,
        QuoteFactory $quoteFactory,
        QuoteManagement $quoteManagement,
        OrderRepositoryInterface $orderRepository,
        OrderLookup $orderLookup,
        FormKey $formKey,
        ?Diagnostics $diagnostics = null,
        ?CallbackLock $callbackLock = null
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->messageManager = $messageManager;
        $this->urlBuilder = $urlBuilder;
        $this->resultRedirectFactory = $resultRedirectFactory;
        $this->logger = $logger;
        $this->dataHelper = $dataHelper;
        $this->paymentHelper = $paymentHelper;
        $this->orderFactory = $orderFactory;
        $this->quoteFactory = $quoteFactory;
        $this->quoteManagement = $quoteManagement;
        $this->orderRepository = $orderRepository;
        $this->orderLookup = $orderLookup;
        $this->formKey = $formKey;
        $this->diagnostics = $diagnostics ?: ObjectManager::getInstance()->get(Diagnostics::class);
        $this->callbackLock = $callbackLock ?: ObjectManager::getInstance()->get(CallbackLock::class);

        parent::__construct($context);
    }


    /**
     * Main execution method for processing payment gateway responses.
     *
     * @return ResultInterface
     * @throws Exception
     */
    public function execute(): ResultInterface
    {
        $responseData = $this->getRequest()->getParams();
        $orderId = 0;
        $message = null;
        $clientIp = $this->getClientIp();

        if ($this->dataHelper->logDebugInfoEnabled()) {
            $this->logger->debug('Received payment gateway response from IP: ' . $clientIp);
            $this->logger->debug(json_encode($this->paymentHelper->redactForLog($responseData), JSON_PRETTY_PRINT));
        }

        $this->diagnostics->logCallbackContext('Payment response', $this->getRequest(), $responseData);

        // Security: Enforce HTTPS in production
        if (!$this->isSecureRequest() && !$this->isTestMode()) {
            $this->logger->warning('Payment response received over non-HTTPS connection from IP: ' . $clientIp);
            $this->messageManager->addErrorMessage(__('Secure connection required.'));
            return $this->redirectToCart();
        }

        // Security: Validate required fields are present
        $requiredFields = [ApiFields::Status, ApiFields::OrderId, ApiFields::Digest, ApiFields::MerchantId];
        $missingFields = $this->validateRequiredFields($responseData, $requiredFields);
        if (!empty($missingFields)) {
            $this->logger->warning('Payment response missing required fields: ' . implode(', ', $missingFields) . ' from IP: ' . $clientIp);
            $this->messageManager->addErrorMessage(__('Invalid payment response received.'));
            return $this->redirectToCart(['error' => 'invalid-response']);
        }

        // Security: Validate signature for ALL requests upfront
        $isValidSignature = $this->validatePaymentGatewayResponse($responseData);
        if (!$isValidSignature) {
            $this->logger->warning('Payment response received invalid signature from IP: ' . $clientIp . ' for order: ' . ($responseData[ApiFields::OrderId] ?? 'unknown'));
            $this->messageManager->addErrorMessage(__('Invalid payment response received.'));
            return $this->redirectToCart(['error' => 'invalid-response']);
        }

        // Security: Validate merchant ID matches configuration
        if (!$this->validateMerchantId($responseData)) {
            $this->logger->warning('Payment response received mismatched merchant ID from IP: ' . $clientIp);
            $this->messageManager->addErrorMessage(__('Invalid payment response received.'));
            return $this->redirectToCart(['error' => 'invalid-response']);
        }

        // Only one callback per order/quote at a time, or concurrent copies of the same
        // response could each pass the check below and create or invoice an order.
        $lockName = $this->callbackLock->acquire((string) $responseData[ApiFields::OrderId]);
        if ($lockName === null) {
            $alreadyProcessed = $this->isOrderAlreadyProcessed($responseData);
            if ($alreadyProcessed !== null) {
                return $this->redirectAlreadyProcessed($alreadyProcessed);
            }
            $this->logger->warning('Payment response: another callback for gateway order ID ' . $responseData[ApiFields::OrderId] . ' is still being processed.');
            $this->messageManager->addNoticeMessage(__('Your payment is still being processed. You will receive an order confirmation by email shortly.'));
            return $this->redirectToCart();
        }

        try {
            return $this->processLockedResponse($responseData, $clientIp);
        } finally {
            $this->callbackLock->release($lockName);
        }
    }

    /**
     * Process a validated response while holding the callback lock.
     *
     * @param array $responseData
     * @param string $clientIp
     * @return ResultInterface
     * @throws Exception
     */
    private function processLockedResponse(array $responseData, string $clientIp): ResultInterface
    {
        $orderId = 0;
        $status = $responseData[ApiFields::Status] ?? null;

        // Check if order has already been processed (by Response or Webhook controller)
        $alreadyProcessed = $this->isOrderAlreadyProcessed($responseData);
        if ($alreadyProcessed !== null) {
            return $this->redirectAlreadyProcessed($alreadyProcessed);
        }

        switch ($status) {
            case PaymentStatus::AUTHORIZED:
            case PaymentStatus::CAPTURED:
                $result  = $this->processSuccessfulPayment($responseData);
                $orderId = $result[0];
                $message = $result[1];
                $success = true;
                $this->logger->info('Payment response: Successfully processed payment for order ' . $orderId);
                if ($result[2] === false) {
                    return $this->redirectForeignSession();
                }
                break;
            case PaymentStatus::CANCELED:
            case PaymentStatus::REFUSED:
            case PaymentStatus::ERROR:
                $message = $this->processFailedPayment($responseData);
                $success = false;
                $this->markOrderCanceled($responseData);
                $this->clearSession();
                $this->logger->info('Payment response: Processed failed/canceled payment with status: ' . $status);
                break;
            default:
                // Leave the order alone. A signed status the module does not know is either a
                // gateway change or a tampered response (field borders in the digest can be
                // shifted), and cancelling here could cancel an order that was actually paid.
                // The background confirmation still settles the order.
                $success = false;
                $message = (string) __('Unknown payment status received.');
                $this->messageManager->addErrorMessage($message);
                $this->logger->warning('Payment response received unknown status: ' . $status . ' from IP: ' . $clientIp . ' for gateway order ID ' . $responseData[ApiFields::OrderId] . '; order left unchanged.');
                break;
        }

        return $this->handleRedirect($success, $message, $orderId);
    }

    /**
     * Send the customer on for an order an earlier callback already processed.
     *
     * @param array $alreadyProcessed Result of isOrderAlreadyProcessed().
     * @return ResultInterface
     */
    private function redirectAlreadyProcessed(array $alreadyProcessed): ResultInterface
    {
        $order = $alreadyProcessed['order'];
        if (!$this->setSessionFromOrder($order)) {
            return $this->redirectForeignSession();
        }
        $success = $alreadyProcessed['success'];
        $orderId = $order->getIncrementId();
        $message = $success
            ? __('Payment has already been processed.')
            : __('Order has already been canceled.');
        if ($this->dataHelper->logDebugInfoEnabled()) {
            $this->logger->debug("Order {$orderId} already processed, skipping. State: {$order->getState()}");
        }
        return $this->handleRedirect($success, (string) $message, $orderId);
    }


    /**
     * Validates the incoming response from the payment gateway.
     *
     * @param array $responseData
     * @return bool
     */
    private function validatePaymentGatewayResponse(array $responseData): bool
    {
        $payMethod = $responseData['payMethod'] ?? $responseData[ApiFields::PaymentMethod] ?? '';
        
        if ($payMethod === 'IRIS') {
            $secretPath = Data::XML_PATH_CONFIG_IRIS_SHARED_SECRET;
            $secret = $this->dataHelper->getIrisSharedSecret();
        } elseif ($this->isGooglePayMerchant($responseData)) {
            $secretPath = Data::XML_PATH_CONFIG_GOOGLEPAY_SHARED_SECRET;
            $secret = $this->dataHelper->getGooglePaySharedSecret();
        } else {
            $secretPath = Data::XML_PATH_CONFIG_SHARED_SECRET;
            $secret = $this->dataHelper->getSharedSecret();
        }

        $isValid = $this->paymentHelper->validateResponseData(
            $responseData,
            $secret
        );

        // Fallback: card and wallet payments can share one merchant account, so a response may
        // be signed with the card shared secret even when a different secret was selected above.
        // Try the card secret before rejecting an otherwise authentic response.
        if (!$isValid) {
            $cardSecret = $this->dataHelper->getSharedSecret();
            if ($cardSecret !== '' && $cardSecret !== $secret
                && $this->paymentHelper->validateResponseData($responseData, $cardSecret)) {
                $secretPath = Data::XML_PATH_CONFIG_SHARED_SECRET;
                $secret = $cardSecret;
                $isValid = true;
            }
        }

        if (array_key_exists(ApiFields::XlsBonusDigest, $responseData)) {
            $isValid = $isValid && $this->paymentHelper->validateXlsBonusResponseData(
                $responseData,
                $secret
            );
        }

        $this->diagnostics->logSignatureCheck(
            'Payment response',
            $this->getRequest(),
            $responseData,
            $secretPath,
            (string) $secret,
            (bool) $isValid
        );

        return $isValid;
    }

    /**
     * Process a successful payment response.
     *
     * @param array $responseData
     * @return array [Order ID, message, whether the order went into this session (null: no order)]
     * @throws LocalizedException
     * @throws Exception
     */
    private function processSuccessfulPayment(array $responseData): array
    {
        $orderIdStr = $responseData[ApiFields::OrderId];
        $message = $responseData[ApiFields::Message] ?? '';
        $parsed = $this->paymentHelper->parseGatewayOrderId($orderIdStr);
        $orderId = $parsed['increment_id'];

        // Attempt to load the order by its increment ID. With "Create order and hold
        // stock" disabled there is none yet, and the orderid encodes the quote instead.
        // Whether the order went into this browser's session; null while no order was resolved.
        $sessionSet = null;
        $order = $orderId !== '' ? $this->paymentHelper->getOrderByIncrementId($orderId) : null;
        if ($order && $order->getId()) {
            $quote = $this->quoteFactory->create()->load($order->getQuoteId());
            $sessionSet = $this->setSessionFromOrder($order);
            $this->recordPayment($order, $responseData);
        } else {
            // If no order is found, treat it as a quote
            $quote = $this->paymentHelper->getQuoteById($parsed['quote_id']);
            if ($quote && $quote->getIsActive() && $quote->getId()) {
                $order = $this->createOrderFromQuote($quote->getId());
                $orderId = $order->getIncrementId();
                $sessionSet = $this->setSessionFromOrder($order);
                $this->recordPayment($order, $responseData);
            } else {
                $this->logger->error(
                    'Payment response: no order and no active quote found for gateway order ID ' . $orderIdStr
                );
            }
        }

        // Guard on the quote ID as well: saving a quote that failed to load would insert
        // an empty one instead of deactivating the customer's cart.
        if (isset($order) && $order && isset($quote) && $quote && $quote->getId()) {
            $quote->setIsActive(false);
            $quote->save();
        }

        return [$orderId, $message, $sessionSet];
    }

    /**
     * Mark the order paid, or log that it was held because the payment did not match it.
     *
     * A held order still exists and was charged, so the customer continues to the success
     * page; the merchant reviews it from the order's hold comment.
     *
     * @param Order $order
     * @param array $responseData
     * @return void
     */
    private function recordPayment(Order $order, array $responseData): void
    {
        if (!$this->paymentHelper->markSuccessfulPayment($order, $responseData)) {
            $this->logger->warning('Payment response: order ' . $order->getIncrementId() . ' was put on hold for review instead of being marked paid.');
        }
    }

    /**
     * Send the customer to the cart, breaking out of the payment IFRAME when checkout runs in one.
     *
     * @param array $params Extra route parameters.
     * @return ResultInterface
     */
    private function redirectToCart(array $params = []): ResultInterface
    {
        $params = ['_secure' => true] + $params;

        if ($this->dataHelper->doCheckoutInIframe()) {
            $resultPage = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
            $block = $resultPage->getLayout()->getBlock('cardlinkcheckout.payment.response');
            if ($block) {
                $block->setRedirectUrl($this->urlBuilder->getUrl('checkout/cart', $params))
                    ->setMessage('')
                    ->setOrderId(0);
                return $resultPage;
            }
        }

        return $this->resultRedirectFactory->create()->setPath('checkout/cart', $params);
    }

    /**
     * Processes a failed payment response.
     *
     * @param array $responseData
     * @return string
     */
    private function processFailedPayment(array $responseData): string
    {
        $message = $responseData[ApiFields::Message] ?? 'The payment was canceled or declined.';
        $this->messageManager->addErrorMessage(__($message));
        return $message;
    }

    /**
     * Create an order from a quote.
     *
     * @param string $quoteId
     * @return Order
     * @throws Exception
     */
    private function createOrderFromQuote(string $quoteId): Order
    {
        $quote = $this->quoteFactory->create()->load($quoteId);
        if (!$quote->getId()) {
            $this->logger->error("Quote not found for quoteId={$quoteId}");
            throw new \Exception('Quote not found');
        }

        $this->logger->info("Loaded quote {$quote->getId()} (reserved order ID: {$quote->getReservedOrderId()})");

        // Ensure guest settings are properly configured before order creation
        $this->ensureQuoteIsReady($quote);

        // Keep a reserved order ID across retries so failed submits don't burn increment IDs
        $this->paymentHelper->ensureReservedOrderId($quote);

        $this->logger->info("Using reserved order ID {$quote->getReservedOrderId()} for quote {$quote->getId()}");

        // Convert quote to order
        if ($this->isMagentoVersionBelow('2.3.0')) {
            $orderId = $this->quoteManagement->placeOrder($quote->getId());
            $order = $this->orderRepository->get($orderId);
        } else {
            try {
                $order = $this->quoteManagement->submit($quote);
            } catch (LocalizedException $e) {
                // The payment is already captured, so retry once with address punctuation
                // Magento rejects (e.g. parentheses in the city) removed.
                if (!$this->paymentHelper->sanitizeQuoteAddresses($quote)) {
                    throw $e;
                }
                $this->logger->warning("Quote {$quote->getId()} failed validation ({$e->getMessage()}), retrying with a sanitized address.");
                $order = $this->quoteManagement->submit($quote);
            }
        }

        // Deactivate the quote so it can't be reused
        $quote->setIsActive(false)->save();

        $this->logger->info("Created order {$order->getIncrementId()} from quote {$quote->getId()}");

        return $order;
    }

    /**
     * Redirects the user to the success or failure page based on payment result.
     *
     * @param bool $success
     * @param string $message
     * @param int|string $orderId Order increment ID, or 0 when no order was resolved.
     * @return ResultInterface
     */
    private function handleRedirect(bool $success, string $message, $orderId): ResultInterface
    {
        if ($this->dataHelper->doCheckoutInIframe()) {
            $redirectUrl = $success
                ? $this->urlBuilder->getUrl('checkout/onepage/success', ['_secure' => true])
                : $this->urlBuilder->getUrl('checkout/onepage/failure', ['_secure' => true]);

            $resultPage = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
            $block = $resultPage->getLayout()->getBlock('cardlinkcheckout.payment.response');
            $block->setRedirectUrl($redirectUrl)
                ->setMessage(__($message))
                ->setOrderId($orderId);

            return $resultPage;
        }

        $resultRedirect = $this->resultRedirectFactory->create();
        $resultRedirect->setPath($success ? 'checkout/onepage/success' : 'checkout/onepage/failure');
        return $resultRedirect;
    }

    /**
     * CSRF validation bypass for payment gateway callbacks.
     *
     * This method intentionally returns true to allow POST requests from the external
     * Cardlink payment gateway without a CSRF token. This is necessary because:
     * 1. Payment gateway callbacks originate from Cardlink's servers, not from the user's browser
     * 2. The gateway cannot include a Magento CSRF token in its callback
     * 3. Security is ensured through digest/signature validation of the callback data
     *
     * The callback is protected against tampering by:
     * - Validating the digest signature using the shared secret
     * - Validating the merchant ID matches configuration
     * - Checking required fields are present
     * - Logging all callback attempts for audit purposes
     *
     * @param RequestInterface $request
     * @return bool Always returns true to bypass CSRF validation
     * @see validatePaymentGatewayResponse() for actual security validation
     */
    public function validateForCsrf(RequestInterface $request): bool
    {
        return true;
    }

    /**
     * CSRF exception creation override for payment gateway callbacks.
     *
     * Returns null to prevent CSRF exceptions from being thrown for this controller.
     * See validateForCsrf() for security documentation.
     *
     * @param RequestInterface $request
     * @return InvalidRequestException|null Always returns null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Clear the session regarding orders and quotes.
     */
    private function clearSession(): void
    {
        $this->checkoutSession->unsLastQuoteId();
        $this->checkoutSession->unsLastSuccessQuoteId();
        $this->checkoutSession->unsLastOrderId();
        $this->checkoutSession->unsLastRealOrderId();
        $this->checkoutSession->unsLastOrderStatus();
    }

    /**
     * Check if the order has already been processed (payment marked or order canceled).
     *
     * @param array $responseData
     * @return array|null Returns array with 'order' and 'success' keys if already processed, null otherwise
     */
    private function isOrderAlreadyProcessed(array $responseData): ?array
    {
        $orderIdStr = $responseData[ApiFields::OrderId] ?? '';
        if (empty($orderIdStr)) {
            return null;
        }

        $parsed = $this->paymentHelper->parseGatewayOrderId($orderIdStr);
        $order = $parsed['increment_id'] !== ''
            ? $this->paymentHelper->getOrderByIncrementId($parsed['increment_id'])
            : null;

        // With "Create order and hold stock" disabled the orderid carries the quote ID,
        // so an already processed payment has to be recognised through the order that
        // was created from that quote - otherwise a replayed response places a second one.
        if ((!$order || !$order->getId()) && $parsed['quote_id']) {
            $order = $this->orderLookup->getLatestByQuoteId($parsed['quote_id'], false);
        }

        if (!$order || !$order->getId()) {
            return null;
        }

        $state = $order->getState();

        // Order is in a final successful state (processing or complete)
        if (in_array($state, [Order::STATE_PROCESSING, Order::STATE_COMPLETE])) {
            return ['order' => $order, 'success' => true];
        }

        // Order is in a final failed state (canceled or closed)
        if (in_array($state, [Order::STATE_CANCELED, Order::STATE_CLOSED])) {
            return ['order' => $order, 'success' => false];
        }

        // Order was put on hold because the payment did not match it (see markSuccessfulPayment).
        // An order held before any gateway result was recorded is still processed.
        if ($state === Order::STATE_HOLDED && $order->getPayment() && $order->getPayment()->getCardlinkTxId()) {
            return ['order' => $order, 'success' => true];
        }

        return null;
    }

    /**
     * Set checkout session variables from an existing order, if this session may show it.
     *
     * @param Order $order
     * @return bool False when the session belongs to someone else and was left untouched.
     */
    private function setSessionFromOrder(Order $order): bool
    {
        if (!$this->paymentHelper->sessionMayShowOrder($order)) {
            $this->logger->warning('Payment response for order ' . $order->getIncrementId()
                . ' arrived in a checkout session that does not belong to it; the session was left untouched.');
            return false;
        }

        $this->checkoutSession->setLastQuoteId($order->getQuoteId())
            ->setLastSuccessQuoteId($order->getQuoteId())
            ->setLastOrderId($order->getId())
            ->setLastRealOrderId($order->getIncrementId())
            ->setLastOrderStatus($order->getStatus());
        return true;
    }

    /**
     * Send a browser whose session does not own the order to the cart, without order details.
     *
     * @return ResultInterface
     */
    private function redirectForeignSession(): ResultInterface
    {
        $this->messageManager->addNoticeMessage(
            __('Your payment is being processed. You will receive an order confirmation by email shortly.')
        );
        return $this->redirectToCart();
    }

    /**
     * Check the option of Create order and hold stock for IRIS is enabled
     *
     * @return bool
     */
    private function isIrisCreateOrderEnabled(): bool
    {
        $enableIrisPayments = $this->dataHelper->isIrisEnabled();
        $IrisCreateOrderEnabled = $this->dataHelper->isIrisCreateOrderEnabled();
        return ($enableIrisPayments && $IrisCreateOrderEnabled);
    }

    /**
     * Check the option of Create order and hold stock is enabled
     *
     * @return bool
     */
    private function isCreateOrderEnabled(): bool
    {
        $cardlinkEnabled = $this->dataHelper->isEnabled();
        $CreateOrderEnabled = $this->dataHelper->isCreateOrderEnabled();
        return ($cardlinkEnabled && $CreateOrderEnabled);
    }

    /**
     * Mark an order as cancelled.
     *
     * @param array $responseData
     * @return void
     */
    private function markOrderCanceled(array $responseData): void
    {
        $isCreateOrderEnabled = $this->isCreateOrderEnabled() || $this->isIrisCreateOrderEnabled();

        // Only the order flow has something to cancel: with order creation disabled the
        // quote is simply left active so the customer can retry from the cart.
        if (!$isCreateOrderEnabled) {
            return;
        }

        $incrementId = $this->paymentHelper->parseGatewayOrderId($responseData[ApiFields::OrderId])['increment_id'];
        if ($incrementId === '') {
            return;
        }

        $order = $this->paymentHelper->getOrderByIncrementId($incrementId);
        if ($order && $order->getId()) {
            $this->paymentHelper->markCanceledPayment($order, $responseData);
        }
    }

    private function isMagentoVersionBelow($ver): bool
    {
        $objectManager = ObjectManager::getInstance();
        $productMetadata = $objectManager->get(\Magento\Framework\App\ProductMetadataInterface::class);
        $magentoVersion = $productMetadata->getVersion();
        return version_compare($magentoVersion, $ver, '<');
    }

    /**
     * Validate that required fields are present in the response data.
     *
     * @param array $responseData
     * @param array $requiredFields
     * @return array List of missing fields (empty if all present)
     */
    private function validateRequiredFields(array $responseData, array $requiredFields): array
    {
        $missingFields = [];
        foreach ($requiredFields as $field) {
            if (!isset($responseData[$field]) || $responseData[$field] === '') {
                $missingFields[] = $field;
            }
        }
        return $missingFields;
    }

    /**
     * Validate that the merchant ID in the response matches our configuration.
     *
     * @param array $responseData
     * @return bool
     */
    private function validateMerchantId(array $responseData): bool
    {
        $responseMerchantId = $responseData[ApiFields::MerchantId] ?? '';
        $payMethod = $responseData[ApiFields::PaymentMethod] ?? '';

        if ($payMethod == 'IRIS') {
            $configuredMerchantId = $this->dataHelper->getIrisMerchantId();
        } elseif ($this->isGooglePayMerchant($responseData)) {
            $configuredMerchantId = $this->dataHelper->getGooglePayMerchantId();
        } else {
            $configuredMerchantId = $this->dataHelper->getMerchantId();
        }

        return $responseMerchantId === $configuredMerchantId;
    }

    /**
     * Get the client's IP address, handling proxy scenarios.
     *
     * @return string
     */
    private function getClientIp(): string
    {
        $request = $this->getRequest();

        // Check for proxy headers (in order of preference)
        $proxyHeaders = [
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP',
            'HTTP_CLIENT_IP'
        ];

        foreach ($proxyHeaders as $header) {
            $ip = $request->getServer($header);
            if ($ip) {
                // X-Forwarded-For can contain multiple IPs, take the first one
                $ips = explode(',', $ip);
                return trim($ips[0]);
            }
        }

        return $request->getServer('REMOTE_ADDR') ?? 'unknown';
    }

    /**
     * Check if the current request is over HTTPS.
     *
     * @return bool
     */
    private function isSecureRequest(): bool
    {
        $request = $this->getRequest();
        
        // Check standard HTTPS indicator
        if ($request->getServer('HTTPS') === 'on' || $request->getServer('HTTPS') === '1') {
            return true;
        }

        // Check for proxy/load balancer headers
        if ($request->getServer('HTTP_X_FORWARDED_PROTO') === 'https') {
            return true;
        }

        // Check server port
        if ($request->getServer('SERVER_PORT') == 443) {
            return true;
        }

        return false;
    }

    /**
     * Check if the module is running in test/sandbox mode.
     *
     * @return bool
     */
    private function isTestMode(): bool
    {
        $environment = $this->dataHelper->getTransactionEnvironment();
        $irisEnvironment = $this->dataHelper->getIrisTransactionEnvironment();
        
        // Consider test mode if any payment method is in sandbox
        return $environment === \Cardlink\Checkout\Model\Config\Source\TransactionEnvironments::SANDBOX_ENVIRONMENT
            || $irisEnvironment === \Cardlink\Checkout\Model\Config\Source\TransactionEnvironments::SANDBOX_ENVIRONMENT
            || ($this->dataHelper->isGooglePayEnabled()
                && $this->dataHelper->getGooglePayTransactionEnvironment() === \Cardlink\Checkout\Model\Config\Source\TransactionEnvironments::SANDBOX_ENVIRONMENT);
    }

    /**
     * Check if the response is from a Google Pay transaction by matching merchant ID.
     *
     * @param array $responseData
     * @return bool
     */
    private function isGooglePayMerchant(array $responseData): bool
    {
        // Only treat a response as Google Pay when Google Pay is enabled; otherwise card
        // responses keep using the card shared secret.
        if (!$this->dataHelper->isGooglePayEnabled()) {
            return false;
        }

        // Card and Google Pay can share one merchant account, so the merchant ID alone cannot
        // tell them apart. Distinguish by the pay method the gateway reports.
        $payMethod = strtolower(trim((string) ($responseData[ApiFields::PaymentMethod] ?? '')));
        if ($payMethod !== 'googlepay') {
            return false;
        }

        $responseMerchantId = $responseData[ApiFields::MerchantId] ?? '';
        $googlePayMerchantId = $this->dataHelper->getGooglePayMerchantId();
        return $responseMerchantId && $googlePayMerchantId && $responseMerchantId === $googlePayMerchantId;
    }

    /**
     * Ensure quote is ready for order submission by setting required guest fields.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @return void
     */
    private function ensureQuoteIsReady(\Magento\Quote\Model\Quote $quote): void
    {
        // Resolve customer email (existing quote value, then billing, then shipping).
        $email = $quote->getCustomerEmail();
        if (!$email) {
            $billingAddress = $quote->getBillingAddress();
            if ($billingAddress && $billingAddress->getEmail()) {
                $email = $billingAddress->getEmail();
            } else {
                $shippingAddress = $quote->getShippingAddress();
                if ($shippingAddress && $shippingAddress->getEmail()) {
                    $email = $shippingAddress->getEmail();
                }
            }
        }

        // For a quote without a logged-in customer, force a clean guest checkout.
        // Without the is-guest flag and NOT_LOGGED_IN group, QuoteManagement::submit()
        // runs CustomerManagement::populateCustomerInfo() and tries to create a Customer
        // account from the quote's empty customer data object, failing with
        // "The customer email is missing."
        if (!$quote->getCustomerId()) {
            $quote->setCheckoutMethod('guest');
            $quote->setCustomerIsGuest(true);
            $quote->setCustomerGroupId(\Magento\Customer\Model\Group::NOT_LOGGED_IN_ID);

            if ($email) {
                $quote->setCustomerEmail($email);
                $customer = $quote->getCustomer();
                if ($customer) {
                    $customer->setEmail($email);
                    $customer->setGroupId(\Magento\Customer\Model\Group::NOT_LOGGED_IN_ID);
                    $quote->setCustomer($customer);
                }
                if ($this->dataHelper->logDebugInfoEnabled()) {
                    $this->logger->debug("Set guest customer email to {$email} for quote {$quote->getId()}");
                }
            } else {
                $this->logger->warning("Unable to determine customer email for quote {$quote->getId()}");
            }
        }
        $quote->save();
    }
}
