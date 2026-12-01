<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/controllers/front/return.php';

final class TokenManagerTest extends TestCase
{
    use ModuleFixture;

    public function returnLinkCases()
    {
        $cardKeyChanged = array('PRESTA_PLUGIN_SIGNATURE_KEY' => 'card-sig-key-2') + self::$card;

        return array(
            'SCN-plugin-method-credentials-013-1 APM return link' => array(self::$card, 'apm', 0, true),
            'SCN-plugin-method-credentials-013-2 Card key change does not break an APM return link' => array($cardKeyChanged, 'apm', 0, true),
            'SCN-plugin-method-credentials-013-3 Link with a changed method' => array(self::$card, 'card', 0, false),
            'SCN-plugin-method-credentials-013-4 Expired link' => array(self::$card, 'apm', -(Presta_Plugin::RETURN_TOKEN_TTL + 1), false),
        );
    }

    /**
     * @dataProvider returnLinkCases
     */
    public function testReturnLink(array $cardOnOpen, string $openMethod, int $shiftExpires, bool $expectedValid): void
    {
        $url = $this->createModule(self::$general + self::$card + self::$apm)->buildReturnUrl(20, 'secure-key', 'apm', 'success');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $expires = (int) $query['expires'] + $shiftExpires;
        $token = $shiftExpires === 0 ? $query['token'] : hash_hmac('sha256', "return|20|secure-key|apm|$expires", 'apm-sig-key');

        $this->assertSame('apm', $query['method']);
        $this->assertSame(hash_hmac('sha256', 'return|20|secure-key|apm|' . $query['expires'], 'apm-sig-key'), $query['token']);
        $this->assertSame(
            $expectedValid,
            $this->createModule(self::$general + $cardOnOpen + self::$apm)->isValidReturnRequest(20, 'secure-key', $openMethod, $expires, $token)
        );
    }

    public function errorMessageCases()
    {
        return array(
            'SCN-plugin-method-credentials-013-5 Error-message link of an APM payment' => array(
                'Unable to initialize payment.', 'apm', true, 'Unable to initialize payment.',
            ),
            'SCN-plugin-method-credentials-013-6 Error-message link without a method' => array(
                'Pay elsewhere', 'card', false, 'Payment failed. Please try another payment attempt.',
            ),
        );
    }

    /**
     * @dataProvider errorMessageCases
     */
    public function testErrorMessageLink(string $message, string $linkMethod, bool $keepMethod, string $expectedText): void
    {
        $module = $this->createModule(self::$general + self::$card + self::$apm);
        $params = $module->buildSignedErrorMessageParams($message, $linkMethod);

        $this->assertSame($linkMethod, $params['method']);
        $this->assertSame(
            hash_hmac('sha256', implode('|', array('error_message', $linkMethod, $params['message'], $params['message_expires'])), $linkMethod . '-sig-key'),
            $params['message_token']
        );

        if (!$keepMethod) {
            unset($params['method']);
        }
        TestState::$request = $params + array('result' => 'failed');
        $controller = new Presta_PluginReturnModuleFrontController();
        $controller->module = $module;
        $controller->initContent();

        $this->assertSame($expectedText, $controller->context->smarty->assigned['presta_plugin_return_message']);
        $this->assertStringNotContainsString('Pay elsewhere', $controller->context->smarty->assigned['presta_plugin_return_message']);
    }
}
