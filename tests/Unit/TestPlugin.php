<?php

use PrestaShop\Module\ColibrixGateway\Api\ApiClient;
use PrestaShop\Module\ColibrixGateway\Persistence\PaymentRepository;

class TestPlugin extends Presta_Plugin
{
    public static $paymentRecords = array();
    public static $savedPaymentRecords = array();
    public static $requests = array();
    public static $response = array('success' => true, 'body' => array());

    public static function resetState()
    {
        self::$paymentRecords = array();
        self::$savedPaymentRecords = array();
        self::$requests = array();
        self::$response = array('success' => true, 'body' => array());
    }

    public function getGatewayApiClient($method)
    {
        return new RecordingApiClient(parent::getGatewayApiClient($method));
    }

    protected function getRepository()
    {
        return new InMemoryPaymentRepository();
    }
}

class InMemoryPaymentRepository extends PaymentRepository
{
    public function __construct()
    {
        parent::__construct(Presta_Plugin::TABLE_PAYMENT);
    }

    public function save(array $data)
    {
        TestPlugin::$savedPaymentRecords[] = $data;
        $orderId = (int) $data['order_id'];
        TestPlugin::$paymentRecords[$orderId] = array_merge(
            isset(TestPlugin::$paymentRecords[$orderId]) ? TestPlugin::$paymentRecords[$orderId] : array(),
            $data
        );

        return true;
    }

    public function findByOrderId($orderId)
    {
        return isset(TestPlugin::$paymentRecords[(int) $orderId]) ? TestPlugin::$paymentRecords[(int) $orderId] : false;
    }

    public function findByCartId($cartId)
    {
        return $this->findBy('cart_id', (int) $cartId);
    }

    public function findByUid($uid)
    {
        return $this->findBy('payment_uid', (string) $uid);
    }

    public function findByTrackingId($trackingId)
    {
        return $this->findBy('tracking_id', (string) $trackingId);
    }

    private function findBy($field, $value)
    {
        foreach (TestPlugin::$paymentRecords as $record) {
            if (isset($record[$field]) && $record[$field] === $value) {
                return $record;
            }
        }

        return false;
    }
}

class RecordingApiClient extends ApiClient
{
    private $client;

    public function __construct(ApiClient $client)
    {
        $this->client = $client;
    }

    public function post($path, array $payload)
    {
        $json = $this->callClient('encodePayload', array($payload));
        $signatureKey = $this->readClient('signatureKey');
        TestPlugin::$requests[] = array(
            'url' => $this->callClient('buildUrl', array($path)),
            'body' => $json,
            'headers' => $this->callClient('buildHeaders', array(hash('sha256', $json . $signatureKey))),
        );

        return TestPlugin::$response;
    }

    private function callClient($method, array $arguments)
    {
        $reflection = new ReflectionMethod(ApiClient::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($this->client, $arguments);
    }

    private function readClient($property)
    {
        $reflection = new ReflectionProperty(ApiClient::class, $property);
        $reflection->setAccessible(true);

        return $reflection->getValue($this->client);
    }
}
