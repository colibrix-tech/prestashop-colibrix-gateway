<?php

namespace PrestaShop\Module\ColibrixGateway\Persistence;

use Db;
use Tools;

class PaymentRepository
{
    private $table;

    public function __construct($table)
    {
        $this->table = (string) $table;
    }

    public function save(array $data)
    {
        $record = $this->prepareRecord($data);
        $existing = null;

        if (!empty($record['order_id'])) {
            $existing = $this->findByOrderId((int) $record['order_id']);
        }

        if (!$existing && !empty($record['cart_id'])) {
            $existing = $this->findByCartId((int) $record['cart_id']);
        }

        if ($existing) {
            $record['created_at'] = isset($existing['created_at']) ? $existing['created_at'] : $record['created_at'];
            return Db::getInstance()->update($this->table, $record, 'order_id = ' . (int) $existing['order_id']);
        }

        return Db::getInstance()->insert($this->table, $record);
    }

    public function findByOrderId($orderId)
    {
        return $this->getRow('order_id = ' . (int) $orderId);
    }

    public function findByCartId($cartId)
    {
        return $this->getRow('cart_id = ' . (int) $cartId);
    }

    public function findByUid($uid)
    {
        return $this->getRow('payment_uid = "' . pSQL((string) $uid) . '"');
    }

    public function findByTrackingId($trackingId)
    {
        return $this->getRow('tracking_id = "' . pSQL((string) $trackingId) . '"');
    }

    private function getRow($where)
    {
        return Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . bqSQL($this->table) . '` WHERE ' . $where . ' ORDER BY `id_colibrix_gateway_payment` DESC'
        );
    }

    private function prepareRecord(array $data)
    {
        $now = date('Y-m-d H:i:s');
        $record = array(
            'order_id' => (int) (isset($data['order_id']) ? $data['order_id'] : 0),
            'cart_id' => (int) (isset($data['cart_id']) ? $data['cart_id'] : 0),
            'payment_method' => pSQL((string) (isset($data['payment_method']) ? $data['payment_method'] : '')),
            'tracking_id' => $this->encodeNullableString(isset($data['tracking_id']) ? $data['tracking_id'] : null, 191),
            'payment_uid' => $this->encodeNullableString(isset($data['payment_uid']) ? $data['payment_uid'] : null, 191),
            'status' => $this->encodeNullableString(isset($data['status']) ? $data['status'] : null, 64),
            'redirect_url' => $this->encodeNullableString(isset($data['redirect_url']) ? $data['redirect_url'] : null),
            'payload_json' => $this->encodeNullableString(isset($data['payload_json']) ? $data['payload_json'] : null),
            'response_json' => $this->encodeNullableString(isset($data['response_json']) ? $data['response_json'] : null),
            'updated_at' => $now,
        );

        if (empty($data['created_at'])) {
            $record['created_at'] = $now;
        } else {
            $record['created_at'] = pSQL((string) $data['created_at']);
        }

        return $record;
    }

    private function encodeNullableString($value, $maxLength = null)
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;
        if ($maxLength !== null) {
            $value = Tools::substr($value, 0, (int) $maxLength);
        }

        return pSQL($value, true);
    }
}
