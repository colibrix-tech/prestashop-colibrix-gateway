<?php

use PHPUnit\Framework\TestCase;

final class ApiRequestTest extends TestCase
{
    use ModuleFixture;

    private static $slipId = 100;

    public function paymentCases()
    {
        $apmSameAsCard = array(
            'PRESTA_PLUGIN_APM_PROJECT_ID' => '101',
            'PRESTA_PLUGIN_APM_API_KEY' => 'card-api-key',
            'PRESTA_PLUGIN_APM_SIGNATURE_KEY' => 'card-sig-key',
        );

        return array(
            'SCN-plugin-method-credentials-008-1 Card payment with both method credentials stored' => array(
                self::$general + self::$card + self::$apm, 'card', '/payment_page', 'card-api-key', 101, 'card-sig-key', array('apm-api-key', 'apm-sig-key', '"project_id":202'),
            ),
            'SCN-plugin-method-credentials-008-2 Card payment with the APM method credentials empty' => array(
                self::$general + self::$card, 'card', '/payment_page', 'card-api-key', 101, 'card-sig-key', array(),
            ),
            'SCN-plugin-method-credentials-009-1 APM payment with both method credentials stored' => array(
                self::$general + self::$card + self::$apm, 'apm', '/apm/payment', 'apm-api-key', 202, 'apm-sig-key', array('card-api-key', 'card-sig-key', '"project_id":101'),
            ),
            'SCN-plugin-method-credentials-009-2 APM payment with the same values in both method credentials' => array(
                self::$general + self::$card + $apmSameAsCard, 'apm', '/apm/payment', 'card-api-key', 101, 'card-sig-key', array(),
            ),
        );
    }

    /**
     * @dataProvider paymentCases
     */
    public function testPaymentRequest(array $configuration, string $method, string $path, string $apiKey, int $projectId, string $signatureKey, array $forbidden): void
    {
        $module = $this->createModule($configuration);
        $cart = new Cart(1001);

        $payload = $module->buildPaymentPayload($cart, new Customer(5), new Currency(1), $method, 'ps-cart-1001');
        $module->createGatewayPayment($payload, $method);

        $this->assertCount(1, TestPlugin::$requests);
        $request = TestPlugin::$requests[0];
        $this->assertSame('https://mapi.example' . $path, $request['url']);
        $this->assertContains('X-API-KEY: ' . $apiKey, $request['headers']);
        $this->assertContains('X-Signature: ' . hash('sha256', $request['body'] . $signatureKey), $request['headers']);
        $this->assertSame($projectId, json_decode($request['body'], true)['project_id']);
        foreach ($forbidden as $value) {
            $this->assertStringNotContainsString($value, $request['body'] . implode("\n", $request['headers']));
        }
    }

    public function refundCases()
    {
        return array(
            'SCN-plugin-method-credentials-010-1 Refund of a Card payment' => array(
                self::$general + self::$card + self::$apm, 'card', 'uid-card-1', true,
            ),
            'SCN-plugin-method-credentials-010-2 Refund with incomplete Card method credentials' => array(
                array('PRESTA_PLUGIN_SIGNATURE_KEY' => '') + self::$general + self::$card + self::$apm, 'card', 'uid-card-1', false,
            ),
            'SCN-plugin-method-credentials-010-3 Credit slip for an APM order' => array(
                self::$general + self::$card + self::$apm, 'apm', 'uid-apm-1', false,
            ),
        );
    }

    /**
     * @dataProvider refundCases
     */
    public function testRefundRequest(array $configuration, string $method, string $paymentUid, bool $expectRefund): void
    {
        $module = $this->createModule($configuration);
        $slipId = ++self::$slipId;
        TestState::$orders[1001] = array('id_cart' => 1001, 'current_state' => 2);
        TestState::$orderSlips[$slipId] = array('id_order' => 1001, 'total_products_tax_incl' => 10.00);
        TestState::$dbValues['order_slip'] = $slipId;
        TestPlugin::$paymentRecords[1001] = array('order_id' => 1001, 'payment_method' => $method, 'payment_uid' => $paymentUid, 'status' => 'success');
        TestPlugin::$response = array('success' => true, 'body' => array('uid' => 'refund-1', 'status' => 'success'));

        $module->hookActionOrderSlipAdd(array('order' => new Order(1001)));

        $this->assertSame(array(), TestState::$orderHistory);
        if (!$expectRefund) {
            $this->assertSame(array(), TestPlugin::$requests);

            return;
        }
        $this->assertCount(1, TestPlugin::$requests);
        $request = TestPlugin::$requests[0];
        $body = json_decode($request['body'], true);
        $this->assertSame('https://mapi.example/card/refund', $request['url']);
        $this->assertContains('X-API-KEY: card-api-key', $request['headers']);
        $this->assertContains('X-Signature: ' . hash('sha256', $request['body'] . 'card-sig-key'), $request['headers']);
        $this->assertSame(101, $body['project_id']);
        $this->assertSame($paymentUid, $body['parent_uid']);
        $this->assertSame(1000, $body['amount']);
    }
}
