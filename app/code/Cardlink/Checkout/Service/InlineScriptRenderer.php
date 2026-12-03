<?php

declare(strict_types=1);

namespace Cardlink\Checkout\Service;

use Magento\Framework\ObjectManagerInterface;

/**
 * Renders an inline <script> that is allowed by Magento's Content Security Policy.
 *
 * Magento_Csp (2.3.5+) whitelists the script by its hash in the page's CSP header, so the
 * module does not need 'unsafe-inline' in script-src. Without that module (Magento before
 * 2.3.5, or Magento_Csp disabled) no policy is sent and a plain tag is rendered.
 */
class InlineScriptRenderer
{
    const INLINE_UTIL = 'Magento\Csp\Api\InlineUtilInterface';

    /** @var ObjectManagerInterface */
    private $objectManager;

    public function __construct(ObjectManagerInterface $objectManager)
    {
        $this->objectManager = $objectManager;
    }

    /**
     * @param string $script JavaScript source, without the <script> tags.
     * @return string
     */
    public function render(string $script): string
    {
        if (interface_exists(self::INLINE_UTIL)) {
            try {
                return $this->objectManager->get(self::INLINE_UTIL)->renderTag('script', [], $script);
            } catch (\Throwable $e) {
                // Fall through to a plain tag: no CSP is enforced without a working Magento_Csp.
            }
        }

        return '<script>' . $script . '</script>';
    }
}
