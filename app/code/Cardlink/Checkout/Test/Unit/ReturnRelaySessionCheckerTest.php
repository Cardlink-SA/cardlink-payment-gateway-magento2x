<?php
declare(strict_types=1);

namespace Cardlink\Checkout\Test\Unit;

use Cardlink\Checkout\Plugin\ReturnRelaySessionChecker;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Session\SessionStartChecker;
use PHPUnit\Framework\TestCase;

final class ReturnRelaySessionCheckerTest extends TestCase
{
    /** @dataProvider paths */
    public function testSessionStart(string $path, bool $coreAllows, bool $expected): void
    {
        $request = $this->createMock(Http::class);
        $request->method('getPathInfo')->willReturn($path);

        $plugin = new ReturnRelaySessionChecker($request);

        self::assertSame($expected, $plugin->afterCheck(new SessionStartChecker(), $coreAllows));
    }

    public static function paths(): array
    {
        return [
            'relay' => ['/cardlink_checkout/payment/returnrelay', true, false],
            'relay with trailing slash' => ['/cardlink_checkout/payment/returnrelay/', true, false],
            'processor' => ['/cardlink_checkout/payment/response/', true, true],
            'route with common prefix' => ['/cardlink_checkout/payment/returnrelayprocessor', true, true],
            'core refusal' => ['/cardlink_checkout/payment/response/', false, false],
        ];
    }
}
