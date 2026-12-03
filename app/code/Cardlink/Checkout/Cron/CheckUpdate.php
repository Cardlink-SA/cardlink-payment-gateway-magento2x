<?php

namespace Cardlink\Checkout\Cron;

use Cardlink\Checkout\Helper\Version;
use Cardlink\Checkout\Logger\Logger;
use Magento\Framework\Notification\NotifierInterface as NotifierPool;

/**
 * Cronjob used to poll the module's code repository for available new versions in order to notify the administrators.
 *
 * @author Cardlink S.A.
 */
class CheckUpdate
{
    /**
     * Notifier Pool
     *
     * @var NotifierPool
     */
    protected $notifierPool;

    /**
     * @var Version
     */
    private $versionHelper;

    /**
     * @var Logger
     */
    private $logger;

    /**
     * Constructor.
     *
     * @param NotifierPool $notifierPool
     * @param Version $versionHelper
     * @param Logger $logger
     */
    public function __construct(
        NotifierPool $notifierPool,
        Version $versionHelper,
        Logger $logger
    ) {
        $this->notifierPool = $notifierPool;
        $this->versionHelper = $versionHelper;
        $this->logger = $logger;
    }

    /**
     * Action execution method.
     */
    public function execute()
    {
        try {
            // Retrieve the currently published version from the code repository. Null means the check failed and
            // the reason has already been logged.
            $publishedVersion = $this->versionHelper->getLatestPublishedVersion();
            if ($publishedVersion === null) {
                return $this;
            }

            // The installed version, or the last version a notification was posted for if that is newer.
            $knownVersion = $this->versionHelper->getLastSeenVersion();

            if (version_compare($publishedVersion, $knownVersion, '>')) {

                // Add an admin notification for the new version.
                $this->notifierPool->addMajor(
                    "Cardlink Payment Gateway - New version {$publishedVersion} now available for download!",
                    'Read the details on how to install the new version.',
                    Version::VERSION_DOWNLOAD_URL
                );

                // Remember the version so the notification is posted only once.
                $this->versionHelper->setLastSeenVersion($publishedVersion);

                $this->logger->info(sprintf(
                    'Update check: version %s is available (installed: %s); admin notification added.',
                    $publishedVersion,
                    (string)$this->versionHelper->getCurrentlyInstalledVersion()
                ));
            }
        } catch (\Throwable $ex) {
            $this->logger->error('Update check failed: ' . $ex->getMessage());
        }
        return $this;
    }
}
