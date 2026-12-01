<?php

use PHPUnit\Framework\TestCase;

final class NotifyTest extends TestCase
{
    use ModuleFixture;

    const APM_BODY = '{"tracking_id":"ps-cart-20","status":"success","uid":"uid-apm-1"}';
    const CARD_BODY = '{"uid":"uid-card-1","status":"success"}';

    public function callbackCases()
    {
        $all = self::$general + self::$card + self::$apm;

        return array(
            'SCN-plugin-method-credentials-011-1 APM callback signed with the APM key' => array(
                $all, self::APM_BODY, 'apm-sig-key', array(200, 'ok'), array(array(1002, 2)),
            ),
            'SCN-plugin-method-credentials-011-2 APM callback signed with the Card key' => array(
                $all, self::APM_BODY, 'card-sig-key', array(403, ''), array(),
            ),
            'SCN-plugin-method-credentials-011-3 Card callback signed with the Card key' => array(
                $all, self::CARD_BODY, 'card-sig-key', array(200, 'ok'), array(array(1001, 2)),
            ),
            'SCN-plugin-method-credentials-011-4 Card callback signed with the APM key' => array(
                $all, '{"tracking_id":"ps-cart-10","status":"success"}', 'apm-sig-key', array(403, ''), array(),
            ),
            'SCN-plugin-method-credentials-011-5 APM callback for an order from before the update' => array(
                self::$general + self::$card, self::APM_BODY, 'card-sig-key', array(403, ''), array(),
            ),
            'SCN-plugin-method-credentials-011-6 Callback without a signature' => array(
                $all, self::APM_BODY, null, array(403, ''), array(),
            ),
            'SCN-plugin-method-credentials-012-1 Unknown tracking_id and uid' => array(
                $all, '{"tracking_id":"unknown-1","uid":"uid-unknown-1","status":"success"}', 'any', array(200, 'ok'), array(),
            ),
            'SCN-plugin-method-credentials-012-2 Order of another payment module' => array(
                $all, '{"tracking_id":"ps-cart-30","status":"success"}', 'card-sig-key', array(200, 'ok'), array(),
            ),
            'SCN-plugin-method-credentials-012-3 Body that is not JSON' => array(
                $all, 'not-json', 'apm-sig-key', array(400, ''), array(),
            ),
        );
    }

    /**
     * @dataProvider callbackCases
     */
    public function testCallback(array $configuration, string $body, $key, array $expectedResponse, array $expectedHistory): void
    {
        $module = $this->createOrders($configuration);
        $signature = $key === null ? '' : ($key === 'any' ? 'any' : hash('sha256', $body . $key));

        $this->assertSame($expectedResponse, $module->handleWebhook($body, $signature));
        $this->assertSame($expectedHistory, TestState::$orderHistory);
        $this->assertSame($expectedHistory === array() ? 0 : 1, count(TestPlugin::$savedPaymentRecords));
    }

    public function replayCases()
    {
        return array(
            'SCN-plugin-method-credentials-011-7 Replayed callback' => array(self::APM_BODY, 'apm-sig-key'),
        );
    }

    /**
     * @dataProvider replayCases
     */
    public function testReplayedCallbackIsAppliedOnce(string $body, string $key): void
    {
        $module = $this->createOrders(self::$general + self::$card + self::$apm);
        $signature = hash('sha256', $body . $key);

        $this->assertSame(array(200, 'ok'), $module->handleWebhook($body, $signature));
        $this->assertSame(array(200, 'ok'), $module->handleWebhook($body, $signature));
        $this->assertSame(array(array(1002, 2)), TestState::$orderHistory);
    }

    private function createOrders(array $configuration)
    {
        $module = $this->createModule($configuration);
        TestState::$orderStates = array(2 => true, 3 => false);
        TestState::$orders[1001] = array('id_cart' => 10, 'current_state' => 3);
        TestState::$orders[1002] = array('id_cart' => 20, 'current_state' => 3);
        TestState::$orders[1003] = array('id_cart' => 30, 'current_state' => 3, 'module' => 'ps_wirepayment');
        TestPlugin::$paymentRecords[1001] = array('order_id' => 1001, 'cart_id' => 10, 'payment_method' => 'card', 'tracking_id' => 'ps-cart-10', 'payment_uid' => 'uid-card-1', 'status' => 'new');
        TestPlugin::$paymentRecords[1002] = array('order_id' => 1002, 'cart_id' => 20, 'payment_method' => 'apm', 'tracking_id' => 'ps-cart-20', 'payment_uid' => '', 'status' => 'new');

        return $module;
    }
}
