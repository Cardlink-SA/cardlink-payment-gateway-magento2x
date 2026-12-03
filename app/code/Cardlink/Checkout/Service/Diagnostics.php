<?php

declare(strict_types=1);

namespace Cardlink\Checkout\Service;

use Cardlink\Checkout\Helper\Data;
use Cardlink\Checkout\Logger\Logger;
use Cardlink\Checkout\Model\ApiFields;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Debug information for diagnosing gateway responses that fail signature validation.
 *
 * Payment requests are signed, and gateway responses validated, with the shared secret of
 * the store that serves the current URL. On a multistore installation that need not be the
 * store a quote belongs to: the customer returns to the domain named in the confirmUrl,
 * and the background confirmation arrives at the single URL registered with the gateway.
 * These entries record which store handled each leg and how Magento resolved it, the
 * credentials each store resolves to, and - when a response fails validation - which of
 * the shared secrets configured anywhere in the installation, if any, reproduces the
 * gateway's digest.
 *
 * Shared secrets are never logged. They appear as their length and a fingerprint keyed
 * with the installation's encryption key: equal secrets are recognisable across stores
 * and log entries, but the fingerprint is of no use outside this installation.
 *
 * Nothing is collected unless "Log debug info" is enabled, and no method throws, so
 * collecting diagnostics can never affect the payment flow.
 *
 * @author Cardlink S.A.
 */
class Diagnostics
{
    /**
     * Settings that decide where each payment method's requests go and how they are signed.
     *
     * The wallets are included because the Google Pay merchant ID decides which secret a
     * response is validated with, whether or not the wallets have admin settings.
     */
    private const METHOD_SETTINGS = [
        'card' => [
            'active' => Data::XML_PATH_CONFIG_ENABLED,
            'merchant_id' => Data::XML_PATH_CONFIG_MERCHANT_ID,
            'shared_secret' => Data::XML_PATH_CONFIG_SHARED_SECRET,
            'business_partner' => Data::XML_PATH_CONFIG_BUSINESS_PARTNER,
            'transaction_environment' => Data::XML_PATH_CONFIG_TRANSACTION_ENVIRONMENT,
        ],
        'iris' => [
            'active' => Data::XML_PATH_CONFIG_IRIS_ENABLED,
            'merchant_id' => Data::XML_PATH_CONFIG_IRIS_MERCHANT_ID,
            'shared_secret' => Data::XML_PATH_CONFIG_IRIS_SHARED_SECRET,
            'business_partner' => Data::XML_PATH_CONFIG_IRIS_BUSINESS_PARTNER,
            'transaction_environment' => Data::XML_PATH_CONFIG_IRIS_TRANSACTION_ENVIRONMENT,
        ],
        'googlepay' => [
            'active' => Data::XML_PATH_CONFIG_GOOGLEPAY_ENABLED,
            'merchant_id' => Data::XML_PATH_CONFIG_GOOGLEPAY_MERCHANT_ID,
            'shared_secret' => Data::XML_PATH_CONFIG_GOOGLEPAY_SHARED_SECRET,
            'business_partner' => Data::XML_PATH_CONFIG_GOOGLEPAY_BUSINESS_PARTNER,
            'transaction_environment' => Data::XML_PATH_CONFIG_GOOGLEPAY_TRANSACTION_ENVIRONMENT,
        ],
        'applepay' => [
            'active' => Data::XML_PATH_CONFIG_APPLEPAY_ENABLED,
            'merchant_id' => Data::XML_PATH_CONFIG_APPLEPAY_MERCHANT_ID,
            'shared_secret' => Data::XML_PATH_CONFIG_APPLEPAY_SHARED_SECRET,
            'business_partner' => Data::XML_PATH_CONFIG_APPLEPAY_BUSINESS_PARTNER,
            'transaction_environment' => Data::XML_PATH_CONFIG_APPLEPAY_TRANSACTION_ENVIRONMENT,
        ],
    ];

    /**
     * Posted fields that no response digest covers: the digests themselves, and the
     * controls of the auto-submitting form the gateway relays its response through.
     */
    private const UNSIGNED_FIELDS = [
        ApiFields::Digest,
        ApiFields::XlsBonusDigest,
        '_charset_',
        'submitButton',
    ];

    /**
     * Name of the way the module itself combines the response fields for the digest.
     */
    private const MODULE_FIELD_ORDER = 'module field order';

    /** @var Data */
    private $dataHelper;

    /** @var Logger */
    private $logger;

    /** @var GatewayOrderId */
    private $gatewayOrderId;

    /** @var StoreManagerInterface */
    private $storeManager;

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    /** @var EncryptorInterface */
    private $encryptor;

    /** @var ResourceConnection */
    private $resourceConnection;

    /** @var ProductMetadataInterface */
    private $productMetadata;

    /** @var ModuleListInterface */
    private $moduleList;

    /**
     * @param Data $dataHelper
     * @param Logger $logger
     * @param GatewayOrderId $gatewayOrderId
     * @param StoreManagerInterface $storeManager
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     * @param ResourceConnection $resourceConnection
     * @param ProductMetadataInterface $productMetadata
     * @param ModuleListInterface $moduleList
     */
    public function __construct(
        Data $dataHelper,
        Logger $logger,
        GatewayOrderId $gatewayOrderId,
        StoreManagerInterface $storeManager,
        ScopeConfigInterface $scopeConfig,
        EncryptorInterface $encryptor,
        ResourceConnection $resourceConnection,
        ProductMetadataInterface $productMetadata,
        ModuleListInterface $moduleList
    ) {
        $this->dataHelper = $dataHelper;
        $this->logger = $logger;
        $this->gatewayOrderId = $gatewayOrderId;
        $this->storeManager = $storeManager;
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->resourceConnection = $resourceConnection;
        $this->productMetadata = $productMetadata;
        $this->moduleList = $moduleList;
    }

    /**
     * Log the store a payment request was built in and the secret it was signed with.
     *
     * @param RequestInterface $request The request redirecting the customer to the gateway.
     * @param array $formData The signed payment request.
     * @param string $paymentMethodCode
     * @param int|string|null $quoteStoreId The store the quote belongs to.
     * @param string $gatewayUrl The gateway URL the request is posted to.
     */
    public function logPaymentRequest(
        RequestInterface $request,
        array $formData,
        string $paymentMethodCode,
        $quoteStoreId,
        string $gatewayUrl
    ): void {
        if (!$this->dataHelper->logDebugInfoEnabled()) {
            return;
        }

        try {
            $store = $this->getCurrentStore();
            $orderId = $this->text($formData[ApiFields::OrderId] ?? '');
            $quoteStore = $this->describeStoreId($quoteStoreId);

            $this->write("Payment request diagnostics for {$orderId}:", [
                'versions' => $this->getVersions(),
                'request' => $this->getRequestContext($request, $store['base_url']),
                'store' => $store,
                'quote_store' => $quoteStore + ['same_as_request' => $quoteStore['id'] === $store['id']],
                'payment_method' => $paymentMethodCode,
                'gateway_url' => $gatewayUrl,
                'merchant_id' => $this->text($formData[ApiFields::MerchantId] ?? ''),
                'confirm_url_host' => $this->getUrlHost($this->text($formData[ApiFields::ConfirmUrl] ?? '')),
                // Normally exactly one: the setting and scopes the signature came from.
                'signed_with' => $this->findRequestSecrets($formData),
                'settings_at_this_store' => $this->getMethodSettings(ScopeInterface::SCOPE_STORES, $store['code']),
            ]);
        } catch (\Throwable $e) {
            $this->logFailure('a payment request', $e);
        }
    }

    /**
     * Log how a gateway callback reached Magento and which store it is handled in.
     *
     * @param string $channel "Payment response" or "Background confirmation".
     * @param RequestInterface $request
     * @param array $responseData The response parameters as the controller reads them.
     */
    public function logCallbackContext(string $channel, RequestInterface $request, array $responseData): void
    {
        if (!$this->dataHelper->logDebugInfoEnabled()) {
            return;
        }

        try {
            $store = $this->getCurrentStore();
            $orderId = $this->text($responseData[ApiFields::OrderId] ?? '');

            $this->write("{$channel} diagnostics for {$orderId}:", [
                'versions' => $this->getVersions(),
                'request' => $this->getRequestContext($request, $store['base_url'])
                    + $this->getPayloadContext($request, $responseData),
                'store' => $store,
                'payment' => $this->describeGatewayOrder($orderId, $store['id']),
                'settings_at_this_store' => $this->getMethodSettings(ScopeInterface::SCOPE_STORES, $store['code']),
            ]);
        } catch (\Throwable $e) {
            $this->logFailure(strtolower($channel), $e);
        }
    }

    /**
     * Log the outcome of a response signature check.
     *
     * When the signature is invalid, every shared secret configured in the installation
     * is tried against the gateway's digest, combining the response fields in a few
     * different ways, to tell a wrong secret apart from a field-handling problem.
     *
     * @param string $channel "Payment response" or "Background confirmation".
     * @param RequestInterface $request
     * @param array $responseData The response parameters as the controller reads them.
     * @param string $secretPath The setting the validating secret was read from.
     * @param string $secret The secret the response was validated with.
     * @param bool $isValid The result of the controller's own validation.
     */
    public function logSignatureCheck(
        string $channel,
        RequestInterface $request,
        array $responseData,
        string $secretPath,
        string $secret,
        bool $isValid
    ): void {
        if (!$this->dataHelper->logDebugInfoEnabled()) {
            return;
        }

        try {
            $orderId = $this->text($responseData[ApiFields::OrderId] ?? '');
            $received = $this->text($responseData[ApiFields::Digest] ?? '');
            $fields = $this->getSignedResponseFields($responseData);

            $report = [
                'valid' => $isValid,
                'secret_used' => [
                    'setting' => $secretPath,
                    'store' => (string) $this->storeManager->getStore()->getCode(),
                ] + $this->describeSecret($secret),
                // What decides which secret validates the response.
                'secret_selection' => [
                    'pay_method' => $this->text($responseData[ApiFields::PaymentMethod] ?? ''),
                    'response_merchant_id' => $this->text($responseData[ApiFields::MerchantId] ?? ''),
                    'googlepay_merchant_id' => $this->text($this->dataHelper->getGooglePayMerchantId()),
                ],
                'signed_fields' => array_keys($fields),
                'signed_length' => strlen(implode('', $fields)),
                // The digest computed with the secret is deliberately not logged: for a forged
                // request it would be the valid signature of the attacker's own fields.
                'received_digest' => $received,
            ];

            if (array_key_exists(ApiFields::XlsBonusDigest, $responseData)) {
                $report['xlsbonus_digest_present'] = true;
            }

            if (!$isValid) {
                $report['diagnosis'] = $this->diagnoseMismatch($request, $responseData, $received, $secret);
            }

            $this->write("{$channel} signature check for {$orderId}:", $report);
        } catch (\Throwable $e) {
            $this->logFailure('the ' . strtolower($channel) . ' signature check', $e);
        }
    }

    /**
     * Work out which configured secret, if any, the gateway signed a response with.
     *
     * @param RequestInterface $request
     * @param array $responseData
     * @param string $received The digest the gateway sent.
     * @param string $usedSecret The secret the module validated the response with.
     * @return array
     */
    private function diagnoseMismatch(
        RequestInterface $request,
        array $responseData,
        string $received,
        string $usedSecret
    ): array {
        $moduleFields = $this->getSignedResponseFields($responseData);

        // A combination identical to an earlier one is dropped, so that each match
        // stands for a different way of reading the response.
        $combinations = array_unique([
            self::MODULE_FIELD_ORDER => implode('', $moduleFields),
            'module field order, values trimmed' => implode('', array_map('trim', $moduleFields)),
            'every posted field, in posted order' => implode('', $this->getPostedFields($request, $responseData)),
        ]);

        $secrets = $this->collectSecrets();
        $matches = [];

        foreach ($secrets as $candidate) {
            foreach ($combinations as $combination => $signed) {
                if (hash_equals($received, $this->digest($signed . $candidate['secret']))) {
                    $matches[] = [
                        'fields' => $combination,
                        'is_secret_module_used' => hash_equals($usedSecret, $candidate['secret']),
                    ] + $this->describeCandidate($candidate);
                }
            }
        }

        return [
            'verdict' => $this->getVerdict($matches),
            'matches' => $matches,
            'secrets_tested' => count($secrets),
            // A "+" the gateway did not URL-encode arrives as a space.
            'received_digest_contains_whitespace' => (bool) preg_match('/\s/', $received),
            'settings_by_store' => $this->getSettingsByStore(),
            'settings_in_database' => $this->getSettingsInDatabase(),
        ];
    }

    /**
     * Summarise the matches of a failed signature check in one sentence.
     *
     * @param array $matches
     * @return string
     */
    private function getVerdict(array $matches): string
    {
        if (!$matches) {
            return 'No shared secret configured in this installation reproduces the gateway\'s digest:'
                . ' the gateway signed this response with a secret that is not configured here,'
                . ' or the response changed on its way to Magento.';
        }

        foreach ($matches as $match) {
            if ($match['fields'] !== self::MODULE_FIELD_ORDER) {
                continue;
            }

            if ($match['is_secret_module_used']) {
                return 'The response digest is valid; the Alpha Bonus digest (xlsbonusdigest) is what failed.';
            }

            return 'The gateway signed this response with ' . implode('; ', $match['configured_as'])
                . ', not with the secret the module validated it with.';
        }

        $match = reset($matches);

        return 'The gateway\'s digest is reproduced with ' . implode('; ', $match['configured_as'])
            . ' only when the fields are combined as "' . $match['fields'] . '",'
            . ' which is not how the module combines them.';
    }

    /**
     * The configured secrets that reproduce the digest of a signed payment request.
     *
     * @param array $formData
     * @return array
     */
    private function findRequestSecrets(array $formData): array
    {
        // The signed request holds exactly the digested fields, in digest order.
        $signed = '';
        foreach ($formData as $field => $value) {
            if ($field !== ApiFields::Digest) {
                $signed .= $this->text($value);
            }
        }

        $digest = $this->text($formData[ApiFields::Digest] ?? '');
        $matches = [];

        foreach ($this->collectSecrets() as $candidate) {
            if (hash_equals($digest, $this->digest($signed . $candidate['secret']))) {
                $matches[] = $this->describeCandidate($candidate);
            }
        }

        return $matches;
    }

    /**
     * The response fields the module's digest covers, in the order it combines them.
     *
     * Mirrors Payment::validateResponseData(); the two must stay in step.
     *
     * @param array $responseData
     * @return string[] Values keyed by field name.
     */
    private function getSignedResponseFields(array $responseData): array
    {
        $fields = [];

        foreach (ApiFields::TRANSACTION_RESPONSE_DIGEST_CALCULATION_FIELD_ORDER as $field) {
            if ($field !== ApiFields::Digest && array_key_exists($field, $responseData)) {
                $fields[$field] = $this->text($responseData[$field]);
            }
        }

        return $fields;
    }

    /**
     * Every posted field a digest could cover, in the order the gateway posted them.
     *
     * @param RequestInterface $request
     * @param array $responseData Used when the posted fields cannot be read separately.
     * @return string[]
     */
    private function getPostedFields(RequestInterface $request, array $responseData): array
    {
        $posted = $this->getPost($request) ?: $responseData;
        $fields = [];

        foreach ($posted as $field => $value) {
            if (!in_array((string) $field, self::UNSIGNED_FIELDS, true)) {
                $fields[] = $this->text($value);
            }
        }

        return $fields;
    }

    /**
     * Every distinct shared secret configured in the installation.
     *
     * @return array[] The secret itself, which is never logged, and the settings and
     *                 scopes it is the effective value of.
     */
    private function collectSecrets(): array
    {
        $secrets = [];

        foreach (self::METHOD_SETTINGS as $settings) {
            $path = $settings['shared_secret'];

            foreach ($this->getScopes() as $scope) {
                $secret = $this->readSecret($path, $scope['type'], $scope['code']);

                if ($secret === '') {
                    continue;
                }

                // Keyed by the secret to merge equal values; the prefix stops a numeric
                // secret from becoming an integer key.
                $key = 'secret:' . $secret;

                if (!isset($secrets[$key])) {
                    $secrets[$key] = ['secret' => $secret, 'scopes' => []];
                }

                $secrets[$key]['scopes'][$path][] = $scope['label'];
            }
        }

        return array_values($secrets);
    }

    /**
     * Describe a collected secret without revealing it.
     *
     * @param array $candidate An entry of collectSecrets().
     * @return array
     */
    private function describeCandidate(array $candidate): array
    {
        $configuredAs = [];

        foreach ($candidate['scopes'] as $path => $scopes) {
            $configuredAs[] = $path . ' @ ' . implode(', ', $scopes);
        }

        return $this->describeSecret($candidate['secret']) + ['configured_as' => $configuredAs];
    }

    /**
     * Describe a secret by its length and keyed fingerprint.
     *
     * @param string $secret
     * @return array
     */
    private function describeSecret(string $secret): array
    {
        if ($secret === '') {
            return ['set' => false];
        }

        return [
            'set' => true,
            'length' => strlen($secret),
            // An HMAC keyed with the installation's encryption key, not a plain hash: it
            // cannot be used to test guesses at the secret outside this installation.
            'fingerprint' => substr((string) $this->encryptor->hash($secret), 0, 12),
        ];
    }

    /**
     * Read a shared secret the way the module does.
     *
     * @param string $path
     * @param string $scopeType
     * @param string|null $scopeCode
     * @return string
     */
    private function readSecret(string $path, string $scopeType, ?string $scopeCode): string
    {
        $value = $this->scopeConfig->getValue($path, $scopeType, $scopeCode);

        if (!is_scalar($value) || (string) $value === '') {
            return '';
        }

        return (string) $this->encryptor->decrypt((string) $value);
    }

    /**
     * The default scope, every website and every store view.
     *
     * @return array[]
     */
    private function getScopes(): array
    {
        $scopes = [['type' => ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 'code' => null, 'label' => 'default']];

        foreach ($this->storeManager->getWebsites() as $website) {
            $code = (string) $website->getCode();
            $scopes[] = ['type' => ScopeInterface::SCOPE_WEBSITES, 'code' => $code, 'label' => 'website ' . $code];
        }

        foreach ($this->storeManager->getStores() as $store) {
            $code = (string) $store->getCode();
            $scopes[] = ['type' => ScopeInterface::SCOPE_STORES, 'code' => $code, 'label' => 'store ' . $code];
        }

        return $scopes;
    }

    /**
     * The payment method settings in effect at a scope.
     *
     * Methods with nothing configured are left out, so that wallet settings left over
     * from another version stand out.
     *
     * @param string $scopeType
     * @param string|null $scopeCode
     * @return array
     */
    private function getMethodSettings(string $scopeType, ?string $scopeCode): array
    {
        $methods = [];

        foreach (self::METHOD_SETTINGS as $method => $settings) {
            $values = [];
            $configured = false;

            foreach ($settings as $name => $path) {
                if ($name === 'shared_secret') {
                    $values[$name] = $this->describeSecret($this->readSecret($path, $scopeType, $scopeCode));
                    $configured = $configured || $values[$name]['set'];
                    continue;
                }

                $value = $this->scopeConfig->getValue($path, $scopeType, $scopeCode);
                $values[$name] = is_scalar($value) ? (string) $value : null;
                $configured = $configured || ($values[$name] !== null && $values[$name] !== '');
            }

            if ($configured) {
                $methods[$method] = $values;
            }
        }

        return $methods;
    }

    /**
     * The payment method settings in effect at the default scope and in every store.
     *
     * @return array
     */
    private function getSettingsByStore(): array
    {
        $stores = [];

        foreach ($this->storeManager->getStores() as $store) {
            $code = (string) $store->getCode();
            $stores[$code] = [
                'id' => (int) $store->getId(),
                'website' => $this->getWebsiteCode((int) $store->getWebsiteId()),
                'active' => (bool) $store->getIsActive(),
                'base_url' => $this->getBaseUrl($store),
                'settings' => $this->getMethodSettings(ScopeInterface::SCOPE_STORES, $code),
            ];
        }

        return [
            'default' => $this->getMethodSettings(ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null),
            'stores' => $stores,
        ];
    }

    /**
     * The database rows behind the payment method settings, with the time each changed.
     *
     * Values set in app/etc/env.php or config.php take precedence without appearing here.
     *
     * @return array
     */
    private function getSettingsInDatabase(): array
    {
        $paths = [];
        $secretPaths = [];

        foreach (self::METHOD_SETTINGS as $settings) {
            foreach ($settings as $path) {
                $paths[] = $path;
            }
            $secretPaths[] = $settings['shared_secret'];
        }

        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('core_config_data'))
            ->where('path IN (?)', $paths)
            ->order(['path', 'scope', 'scope_id']);

        $rows = [];

        foreach ($connection->fetchAll($select) as $row) {
            $path = (string) $row['path'];
            $stored = $this->text($row['value'] ?? '');
            $entry = [
                'path' => $path,
                'scope' => $this->describeScope((string) $row['scope'], (int) $row['scope_id']),
            ];

            if (in_array($path, $secretPaths, true)) {
                $entry['value'] = $this->describeSecret(
                    $stored === '' ? '' : (string) $this->encryptor->decrypt($stored)
                );

                if ($stored !== '') {
                    // Saved through the admin, a secret is stored encrypted as
                    // "<key>:<cipher>:<data>". One written straight to the database is not,
                    // and does not decrypt back to the value that was entered.
                    $entry['value']['stored_encrypted'] = (bool) preg_match('/^\d+:\d+:/', $stored);
                }
            } else {
                $entry['value'] = isset($row['value']) ? $stored : null;
            }

            if (isset($row['updated_at'])) {
                $entry['updated_at'] = $this->text($row['updated_at']);
            }

            $rows[] = $entry;
        }

        return $rows;
    }

    /**
     * The quote or order a gateway orderid refers to, and the store it belongs to.
     *
     * Read straight from the database, so that collecting it cannot affect the quote and
     * order instances the controllers go on to load.
     *
     * @param string $gatewayOrderId
     * @param int $currentStoreId
     * @return array
     */
    private function describeGatewayOrder(string $gatewayOrderId, int $currentStoreId): array
    {
        $parsed = $this->gatewayOrderId->parse($gatewayOrderId);
        $connection = $this->resourceConnection->getConnection();
        $records = [];
        $type = 'not found';

        if ($parsed['increment_id'] !== '') {
            $records = $connection->fetchAll(
                $connection->select()
                    ->from(
                        $this->resourceConnection->getTableName('sales_order'),
                        ['entity_id', 'store_id', 'state', 'status', 'quote_id']
                    )
                    ->where('increment_id = ?', $parsed['increment_id'])
            );
            $type = $records ? 'order' : $type;
        }

        if (!$records && $parsed['quote_id'] !== null) {
            $records = $connection->fetchAll(
                $connection->select()
                    ->from(
                        $this->resourceConnection->getTableName('quote'),
                        ['entity_id', 'store_id', 'is_active', 'reserved_order_id']
                    )
                    ->where('entity_id = ?', $parsed['quote_id'])
            );
            $type = $records ? 'quote' : $type;
        }

        foreach ($records as $index => $record) {
            $storeId = (int) $record['store_id'];
            $records[$index]['store'] = $this->getStoreCode($storeId);
            $records[$index]['same_store_as_request'] = $storeId === $currentStoreId;
        }

        return [
            'orderid' => $gatewayOrderId,
            'type' => $type,
            'records' => $records,
        ];
    }

    /**
     * How the request reached Magento, and the inputs Magento resolves the store from.
     *
     * @param RequestInterface $request
     * @param string $storeBaseUrl
     * @return array
     */
    private function getRequestContext(RequestInterface $request, string $storeBaseUrl): array
    {
        $host = $this->getServer($request, 'HTTP_HOST');
        $cookies = $this->parseCookies($this->getServer($request, 'HTTP_COOKIE'));

        return [
            'method' => method_exists($request, 'getMethod') ? $this->text($request->getMethod()) : '',
            'host' => $host,
            'path' => $this->stripQuery($this->getServer($request, 'REQUEST_URI')),
            'host_matches_store_base_url' => strtolower((string) preg_replace('/:\d+$/', '', $host))
                === $this->getUrlHost($storeBaseUrl),
            'https' => $this->getServer($request, 'HTTPS'),
            'server_port' => $this->getServer($request, 'SERVER_PORT'),
            'x_forwarded_proto' => $this->getServer($request, 'HTTP_X_FORWARDED_PROTO'),
            'x_forwarded_host' => $this->getServer($request, 'HTTP_X_FORWARDED_HOST'),
            // Magento takes the store from the run code and type the web server sets,
            // overridden by the ___store parameter or the store cookie.
            'mage_run_code' => $this->getServer($request, 'MAGE_RUN_CODE'),
            'mage_run_type' => $this->getServer($request, 'MAGE_RUN_TYPE'),
            'store_parameter' => $this->text($request->getParam('___store', '')),
            'store_cookie' => $cookies['store'] ?? '',
            // Names only. A cross-site POST from the gateway carries no cookie whose
            // SameSite attribute is Lax or Strict, the session cookie included.
            'cookies_sent' => array_map('strval', array_keys($cookies)),
            'referer' => $this->stripQuery($this->getServer($request, 'HTTP_REFERER')),
            'user_agent' => $this->getServer($request, 'HTTP_USER_AGENT'),
        ];
    }

    /**
     * How the gateway's fields arrived, as far as it can change what the digest covers.
     *
     * @param RequestInterface $request
     * @param array $responseData
     * @return array
     */
    private function getPayloadContext(RequestInterface $request, array $responseData): array
    {
        $post = $this->getPost($request);
        $body = method_exists($request, 'getContent') ? $this->text($request->getContent()) : '';

        // getParams() lets route and query string parameters override posted ones,
        // which would change the values the digest is computed over.
        $overridden = [];
        foreach ($post as $field => $value) {
            if (array_key_exists($field, $responseData) && $responseData[$field] !== $value) {
                $overridden[] = (string) $field;
            }
        }

        return [
            'content_type' => $this->getServer($request, 'CONTENT_TYPE'),
            'body_length' => strlen($body),
            'posted_fields' => array_map('strval', array_keys($post)),
            // PHP keeps only the last value of a field posted more than once.
            'fields_posted_twice' => $this->getRepeatedFields($body),
            'fields_overridden_by_url' => $overridden,
        ];
    }

    /**
     * The store serving the current request.
     *
     * @return array
     */
    private function getCurrentStore(): array
    {
        $store = $this->storeManager->getStore();
        $defaultStore = $this->storeManager->getDefaultStoreView();

        return [
            'id' => (int) $store->getId(),
            'code' => (string) $store->getCode(),
            'website' => $this->getWebsiteCode((int) $store->getWebsiteId()),
            'is_default_store_view' => $defaultStore !== null
                && (int) $defaultStore->getId() === (int) $store->getId(),
            'base_url' => $this->getBaseUrl($store),
        ];
    }

    /**
     * @return array
     */
    private function getVersions(): array
    {
        $module = $this->moduleList->getOne('Cardlink_Checkout');

        return [
            'module' => $this->text($module['setup_version'] ?? ''),
            'magento' => trim($this->productMetadata->getEdition() . ' ' . $this->productMetadata->getVersion()),
            'php' => PHP_VERSION,
        ];
    }

    /**
     * @param int|string|null $storeId
     * @return array
     */
    private function describeStoreId($storeId): array
    {
        if (!is_numeric($storeId)) {
            return ['id' => null, 'code' => null];
        }

        return ['id' => (int) $storeId, 'code' => $this->getStoreCode((int) $storeId)];
    }

    /**
     * @param string $scope The scope column of core_config_data.
     * @param int $scopeId
     * @return string
     */
    private function describeScope(string $scope, int $scopeId): string
    {
        switch ($scope) {
            case ScopeConfigInterface::SCOPE_TYPE_DEFAULT:
                return 'default';

            case ScopeInterface::SCOPE_WEBSITES:
                return 'website ' . $this->getWebsiteCode($scopeId);

            case ScopeInterface::SCOPE_STORES:
                return 'store ' . ($this->getStoreCode($scopeId) ?? '#' . $scopeId);

            default:
                return $scope . ' #' . $scopeId;
        }
    }

    /**
     * @param int $storeId
     * @return string|null Null for a store that no longer exists.
     */
    private function getStoreCode(int $storeId): ?string
    {
        try {
            return (string) $this->storeManager->getStore($storeId)->getCode();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @param int $websiteId
     * @return string
     */
    private function getWebsiteCode(int $websiteId): string
    {
        try {
            return (string) $this->storeManager->getWebsite($websiteId)->getCode();
        } catch (\Throwable $e) {
            return '#' . $websiteId;
        }
    }

    /**
     * @param object $store
     * @return string
     */
    private function getBaseUrl($store): string
    {
        return method_exists($store, 'getBaseUrl')
            ? $this->text($store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true))
            : '';
    }

    /**
     * @param RequestInterface $request
     * @return array
     */
    private function getPost(RequestInterface $request): array
    {
        $post = method_exists($request, 'getPostValue') ? $request->getPostValue() : null;

        return is_array($post) ? $post : [];
    }

    /**
     * @param RequestInterface $request
     * @param string $name
     * @return string
     */
    private function getServer(RequestInterface $request, string $name): string
    {
        return method_exists($request, 'getServer') ? $this->text($request->getServer($name)) : '';
    }

    /**
     * @param string $body A URL-encoded request body.
     * @return string[]
     */
    private function getRepeatedFields(string $body): array
    {
        $counts = [];

        foreach (explode('&', $body) as $pair) {
            if ($pair !== '') {
                $name = urldecode(explode('=', $pair, 2)[0]);
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }

        $repeated = [];
        foreach ($counts as $name => $count) {
            if ($count > 1) {
                $repeated[] = (string) $name;
            }
        }

        return $repeated;
    }

    /**
     * @param string $header The Cookie request header.
     * @return string[] Cookie values keyed by name.
     */
    private function parseCookies(string $header): array
    {
        $cookies = [];

        foreach (explode(';', $header) as $pair) {
            $parts = explode('=', $pair, 2);
            $name = trim($parts[0]);

            if ($name !== '') {
                $cookies[$name] = urldecode(trim($parts[1] ?? ''));
            }
        }

        return $cookies;
    }

    /**
     * @param string $url
     * @return string The lower-cased host, or an empty string.
     */
    private function getUrlHost(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }

    /**
     * Drop the query string and fragment, which are not needed and may carry tokens.
     *
     * @param string $uri
     * @return string
     */
    private function stripQuery(string $uri): string
    {
        return (string) preg_replace('/[?#].*$/s', '', $uri);
    }

    /**
     * The digest the gateway protocol uses: Base64 of the binary SHA-256.
     *
     * @param string $data
     * @return string
     */
    private function digest(string $data): string
    {
        return base64_encode(hash('sha256', $data, true));
    }

    /**
     * @param mixed $value
     * @return string Scalars as strings, anything else as an empty string.
     */
    private function text($value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Write a titled report in the format of the module's other debug entries.
     *
     * @param string $title
     * @param array $report
     */
    private function write(string $title, array $report): void
    {
        $this->logger->debug($title);
        $this->logger->debug((string) json_encode($report, JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * @param string $subject What the diagnostics were being collected for.
     * @param \Throwable $e
     */
    private function logFailure(string $subject, \Throwable $e): void
    {
        try {
            $this->logger->warning("Debug diagnostics for {$subject} could not be collected: " . $e->getMessage());
        } catch (\Throwable $ignored) {
            // Diagnostics are best effort.
        }
    }
}
