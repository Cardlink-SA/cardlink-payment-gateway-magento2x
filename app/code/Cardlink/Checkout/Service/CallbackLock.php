<?php

declare(strict_types=1);

namespace Cardlink\Checkout\Service;

use Cardlink\Checkout\Logger\Logger;
use Magento\Framework\App\ResourceConnection;

/**
 * Serialises the processing of gateway callbacks that refer to the same order or quote.
 *
 * The payment response is posted back through the customer's browser and the background
 * confirmation arrives from the gateway at about the same time, and either can be resent.
 * Without a lock, two requests can both pass the "already processed?" check and each
 * create an order from the quote, or each invoice the same order.
 *
 * A MySQL named lock is used directly rather than Magento's LockManagerInterface: its
 * database backend allows a single lock per connection, so holding one here could make a
 * lock taken inside QuoteManagement::submit() fail after the payment has been captured.
 * A named lock is shared by every web node using the database and is released by the
 * server if the PHP process dies.
 */
class CallbackLock
{
    /**
     * Seconds to wait for a callback that is already being processed.
     */
    const TIMEOUT = 20;

    /** @var ResourceConnection */
    private $resourceConnection;

    /** @var GatewayOrderId */
    private $gatewayOrderId;

    /** @var Logger */
    private $logger;

    /** @var string|null */
    private $namespace;

    public function __construct(
        ResourceConnection $resourceConnection,
        GatewayOrderId $gatewayOrderId,
        Logger $logger
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->gatewayOrderId = $gatewayOrderId;
        $this->logger = $logger;
    }

    /**
     * Acquire the lock for the order or quote a gateway orderid refers to.
     *
     * A failure of the locking itself must not stop a captured payment from being recorded,
     * so it is reported as an empty name and the callback carries on unlocked, as before.
     *
     * @param string $gatewayOrderId The orderid received from the gateway.
     * @return string|null The lock name to pass to release(); '' when no lock could be used;
     *                     null when another request still holds it after the timeout.
     */
    public function acquire(string $gatewayOrderId): ?string
    {
        $name = $this->getLockName($gatewayOrderId);
        if ($name === null) {
            return '';
        }

        try {
            $acquired = $this->resourceConnection->getConnection()
                ->fetchOne('SELECT GET_LOCK(?, ?)', [$name, self::TIMEOUT]);
        } catch (\Exception $e) {
            $this->logger->error('Callback lock: GET_LOCK failed for ' . $gatewayOrderId . ': ' . $e->getMessage());
            return '';
        }

        // GET_LOCK returns 1 when acquired, 0 on timeout and NULL on an error.
        if ($acquired === null || $acquired === false) {
            $this->logger->error('Callback lock: GET_LOCK returned no result for ' . $gatewayOrderId);
            return '';
        }

        return (int) $acquired === 1 ? $name : null;
    }

    /**
     * Release a lock returned by acquire().
     *
     * @param string|null $name
     * @return void
     */
    public function release(?string $name): void
    {
        if ($name === null || $name === '') {
            return;
        }

        try {
            $this->resourceConnection->getConnection()->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
        } catch (\Exception $e) {
            $this->logger->error('Callback lock: RELEASE_LOCK failed: ' . $e->getMessage());
        }
    }

    /**
     * Build the lock name: the order when the orderid names one, otherwise the quote.
     *
     * Named locks are global to the database server, so the name also carries the schema,
     * keeping two stores that share a server apart. MySQL limits names to 64 characters.
     *
     * @param string $gatewayOrderId
     * @return string|null
     */
    private function getLockName(string $gatewayOrderId): ?string
    {
        $parsed = $this->gatewayOrderId->parse($gatewayOrderId);

        if ($parsed['increment_id'] !== '') {
            $entity = 'order:' . $parsed['increment_id'];
        } elseif ($parsed['quote_id']) {
            $entity = 'quote:' . $parsed['quote_id'];
        } else {
            return null;
        }

        return 'cardlink_cb_' . md5($this->getNamespace() . '|' . $entity);
    }

    /**
     * @return string
     */
    private function getNamespace(): string
    {
        if ($this->namespace === null) {
            try {
                $this->namespace = (string) $this->resourceConnection->getConnection()->fetchOne('SELECT DATABASE()');
            } catch (\Exception $e) {
                $this->namespace = '';
            }
        }

        return $this->namespace;
    }
}
