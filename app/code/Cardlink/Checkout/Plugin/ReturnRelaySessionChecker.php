<?php
declare(strict_types=1);

namespace Cardlink\Checkout\Plugin;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Session\SessionStartChecker;

/**
 * Keeps the session from starting on the payment return relay.
 *
 * The relay is reached by a cross-site POST that carries no SameSite=Lax session cookie.
 * Starting a session there would send a new cookie and log the customer out. The path is
 * compared after Magento has removed any store code from it.
 */
final class ReturnRelaySessionChecker
{
    private const RELAY_PATH = '/cardlink_checkout/payment/returnrelay';

    /** @var Http */
    private $request;

    public function __construct(Http $request)
    {
        $this->request = $request;
    }

    public function afterCheck(SessionStartChecker $subject, bool $result): bool
    {
        return $result && rtrim(strtolower((string) $this->request->getPathInfo()), '/') !== self::RELAY_PATH;
    }
}
