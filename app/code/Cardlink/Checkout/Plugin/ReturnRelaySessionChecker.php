<?php
declare(strict_types=1);

namespace Cardlink\Checkout\Plugin;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Session\SessionStartChecker;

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
        return $result && rtrim(strtolower($this->request->getPathInfo()), '/') !== self::RELAY_PATH;
    }
}
