<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/controllers/front/validation.php';

final class PaymentOptionsTest extends TestCase
{
    use ModuleFixture;

    public function optionCases()
    {
        $apmWithoutSignature = array('PRESTA_PLUGIN_APM_SIGNATURE_KEY' => '') + self::$apm;
        $apmProjectZero = array('PRESTA_PLUGIN_APM_PROJECT_ID' => '0') + self::$apm;

        return array(
            'SCN-plugin-method-credentials-006-1 APM method credentials empty after the update' => array(
                self::$general + self::$card, array('card'),
            ),
            'SCN-plugin-method-credentials-006-2 Both method credentials complete' => array(
                self::$general + self::$card + self::$apm, array('card', 'apm'),
            ),
            'SCN-plugin-method-credentials-006-3 Incomplete APM method credentials' => array(
                self::$general + self::$card + $apmWithoutSignature, array('card'),
            ),
            'SCN-plugin-method-credentials-006-4 Only the APM method credentials complete' => array(
                self::$general + self::$apm, array('apm'),
            ),
            'SCN-plugin-method-credentials-006-5 Project ID zero' => array(
                self::$general + self::$card + $apmProjectZero, array('card'),
            ),
            'SCN-plugin-method-credentials-006-6 Disabled method with complete method credentials' => array(
                array('PRESTA_PLUGIN_APM_ENABLED' => 0) + self::$general + self::$card + self::$apm, array('card'),
            ),
        );
    }

    /**
     * @dataProvider optionCases
     */
    public function testPaymentOptions(array $configuration, array $expectedMethods): void
    {
        $options = $this->createModule($configuration)->hookPaymentOptions(array('cart' => new Cart(10)));

        $methods = array();
        foreach ($options as $option) {
            $methods[] = $option->data['setInputs']['method']['value'];
        }
        $this->assertSame($expectedMethods, $methods);
    }

    public function startCases()
    {
        return array(
            'SCN-plugin-method-credentials-007-1 Direct start of an APM payment' => array(self::$general + self::$card, 'apm'),
        );
    }

    /**
     * @dataProvider startCases
     */
    public function testNoRequestForIncompleteMethodCredentials(array $configuration, string $method): void
    {
        $module = $this->createModule($configuration);
        TestState::$request = array('method' => $method, 'expires' => time() + 900, 'nonce' => 'nonce', 'token' => 'token');
        $controller = new Presta_PluginValidationModuleFrontController();
        $controller->module = $module;
        $cart = new Cart(1001);
        $cart->id_address_delivery = 1;
        $cart->id_address_invoice = 1;
        $controller->context->cart = $cart;

        try {
            $controller->postProcess();
            $this->fail('The controller did not redirect.');
        } catch (RedirectException $redirect) {
            $this->assertSame('https://shop.example/order?step=3', $redirect->getMessage());
        }

        $this->assertSame(array(), TestPlugin::$requests);
        $this->assertSame(array(), TestPlugin::$savedPaymentRecords);
    }
}
