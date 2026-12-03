<?php

namespace Cardlink\Checkout\Setup\Patch\Data;

use Cardlink\Checkout\Logger\Logger;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Removes any stored digital-wallet (Google Pay / Apple Pay) configuration on the 1.3
 * series, which does not ship those payment methods. Leftover wallet configuration - for
 * example a wallet Merchant ID left equal to the card Merchant ID - can otherwise cause
 * card payment responses to be validated against the wrong shared secret.
 *
 * Scoped to the 1.3.x series: on 1.4.0 and later (where the wallet methods are real) this
 * patch is a no-op, so it is safe even if the file is ever carried onto a later branch.
 * Runs once, and never aborts the upgrade - the cleanup is best effort.
 *
 * @author Cardlink S.A.
 */
class RemoveLeftoverWalletConfig implements DataPatchInterface
{
    /**
     * core_config_data path patterns removed on the 1.3 series.
     */
    const WALLET_CONFIG_PATHS = [
        'payment/cardlink_checkout_googlepay/%',
        'payment/cardlink_checkout_applepay/%',
    ];

    /**
     * @var ModuleDataSetupInterface
     */
    private $moduleDataSetup;

    /**
     * @var ModuleListInterface
     */
    private $moduleList;

    /**
     * @var Logger
     */
    private $logger;

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param ModuleListInterface $moduleList
     * @param Logger $logger
     */
    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        ModuleListInterface $moduleList,
        Logger $logger
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->moduleList = $moduleList;
        $this->logger = $logger;
    }

    /**
     * {@inheritdoc}
     */
    public function apply()
    {
        // Only clean up on the 1.3 series; the wallet methods are a real feature later on.
        if (!$this->isThirteenSeries()) {
            return $this;
        }

        $this->moduleDataSetup->startSetup();

        try {
            $connection = $this->moduleDataSetup->getConnection();
            $configTable = $this->moduleDataSetup->getTable('core_config_data');

            $deleted = 0;
            foreach (self::WALLET_CONFIG_PATHS as $pathPattern) {
                $deleted += (int) $connection->delete($configTable, ['path LIKE ?' => $pathPattern]);
            }

            if ($deleted > 0) {
                $this->logger->info(sprintf(
                    'Cardlink: removed %d leftover digital-wallet configuration row(s) on the 1.3 series.',
                    $deleted
                ));
            }
        } catch (\Throwable $e) {
            // Cleanup is best effort and must never block the module upgrade.
            $this->logger->error(
                'Cardlink: failed to remove leftover digital-wallet configuration: ' . $e->getMessage()
            );
        } finally {
            $this->moduleDataSetup->endSetup();
        }

        return $this;
    }

    /**
     * True when the installed module version belongs to the 1.3.x series.
     *
     * Fails closed: if the version cannot be read, no configuration is removed.
     *
     * @return bool
     */
    private function isThirteenSeries()
    {
        try {
            $module = $this->moduleList->getOne('Cardlink_Checkout');
            $version = isset($module['setup_version']) ? (string) $module['setup_version'] : '';
        } catch (\Throwable $e) {
            $version = '';
        }

        if ($version === '') {
            return false;
        }

        return version_compare($version, '1.3.0', '>=') && version_compare($version, '1.4.0', '<');
    }

    /**
     * {@inheritdoc}
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * {@inheritdoc}
     */
    public function getAliases()
    {
        return [];
    }
}
