<?php

namespace Cardlink\Checkout\Helper;

use Cardlink\Checkout\Logger\Logger;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\FlagManager;
use Magento\Framework\Module\ResourceInterface;

/**
 * Helper class containing methods to handle version checking functionalities.
 *
 * @author Cardlink S.A.
 */
class Version extends AbstractHelper
{
    const VERSION_DOWNLOAD_URL = 'https://github.com/Cardlink-SA/cardlink-payment-gateway-magento2x';
    const PUBLISHED_MODULE_CONFIGURATION_XML_URL = 'https://raw.githubusercontent.com/Cardlink-SA/cardlink-payment-gateway-magento2x/main/app/code/Cardlink/Checkout/etc/module.xml';

    /**
     * Flag holding the last version an admin notification was posted for. A flag, not a config value: config reads
     * are cached, so a value written by one cron run would not be seen by the next and the notice would repeat.
     */
    const FLAG_LAST_NOTIFIED_VERSION = 'cardlink_checkout_last_notified_version';

    /**
     * Seconds allowed for the request, so a slow or blocked connection cannot stall the cron group.
     */
    const CONNECT_TIMEOUT = 5;
    const REQUEST_TIMEOUT = 10;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var ResourceInterface
     */
    protected $moduleResource;

    /**
     * @var FlagManager
     */
    protected $flagManager;

    /**
     * Constructor.
     *
     * @param Logger $logger
     * @param ResourceInterface $moduleResource
     * @param FlagManager $flagManager
     */
    public function __construct(
        Logger $logger,
        ResourceInterface $moduleResource,
        FlagManager $flagManager
    ) {
        $this->logger = $logger;
        $this->moduleResource = $moduleResource;
        $this->flagManager = $flagManager;
    }

    /**
     * Returns the version to compare a published version against: the installed version, or the last version a
     * notification was posted for if that is newer.
     *
     * @return string
     */
    public function getLastSeenVersion()
    {
        $installed = (string)$this->getCurrentlyInstalledVersion();
        $notified = $this->flagManager->getFlagData(self::FLAG_LAST_NOTIFIED_VERSION);

        if (is_string($notified) && $notified !== '' && version_compare($notified, $installed, '>')) {
            return $notified;
        }

        return $installed;
    }

    /**
     * Records the version a notification was posted for.
     *
     * @param string $version
     */
    public function setLastSeenVersion($version)
    {
        $this->flagManager->saveFlag(self::FLAG_LAST_NOTIFIED_VERSION, (string)$version);
    }

    /**
     * Retrieves the currently installed version of the module.
     *
     * @return string|false
     */
    public function getCurrentlyInstalledVersion()
    {
        return $this->moduleResource->getDbVersion('Cardlink_Checkout');
    }

    /**
     * Contacts the module's code repository and retrieves the currently published version.
     *
     * @return string|null The published version, or null when it could not be determined (the reason is logged).
     */
    public function getLatestPublishedVersion()
    {
        if (!function_exists('curl_init')) {
            $this->logger->warning('Update check skipped: the PHP curl extension is not available.');
            return null;
        }

        $ch = curl_init(self::PUBLISHED_MODULE_CONFIGURATION_XML_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT,
        ]);

        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        // No curl_close(): it does nothing since PHP 8.0 and is deprecated in PHP 8.5; the handle is freed with $ch.

        if ($body === false || $status !== 200) {
            $this->logger->warning(sprintf(
                'Update check failed: could not fetch %s (HTTP %d%s).',
                self::PUBLISHED_MODULE_CONFIGURATION_XML_URL,
                $status,
                $error !== '' ? ', ' . $error : ''
            ));
            return null;
        }

        $useInternalErrors = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($useInternalErrors);

        $version = ($xml !== false && isset($xml->module['setup_version'])) ? (string)$xml->module['setup_version'] : '';

        if (!preg_match('/^\d+(\.\d+){1,3}$/', $version)) {
            $this->logger->warning('Update check failed: the published module.xml has no valid setup_version.');
            return null;
        }

        return $version;
    }
}
