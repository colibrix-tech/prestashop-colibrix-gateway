<?php

namespace PrestaShop\Module\ColibrixGateway\Payment;

use Configuration;
use Currency;
use Db;
use Order;
use OrderDetail;
use OrderHistory;
use OrderSlip;
use OrderState;
use Tools;
use Validate;

class OrderManager
{
    /** @var \Presta_Plugin */
    private $module;

    /** @var array<int, bool> */
    private $refundGatewayState = array();

    /** @var array<int, array<int, int>> */
    private $refundQuantityAccumulator = array();

    /** @var array<int, bool> True once the credit-slip path issued a gateway refund for the order in this request. */
    private $slipRefundedThisRequest = array();

    public function __construct(\Presta_Plugin $module)
    {
        $this->module = $module;
    }

    public function getPaymentReturnMessage(Order $order)
    {
        if ($this->isOrderPaid($order)) {
            return $this->module->l('Payment confirmation received by Colibrix Gateway.');
        }

        if ((int) $order->current_state === $this->module->getPendingOrderStateId()) {
            return $this->module->l('Your payment is being processed. The order will update automatically after the gateway confirmation.');
        }

        return $this->module->l('Order was created, but payment confirmation is still pending.');
    }

    public function buildReturnErrorMessage($result)
    {
        if ($result === 'cancel') {
            return $this->module->l('Payment was canceled. You can try again from the checkout.');
        }

        if ($result === 'failed') {
            return $this->module->l('Payment failed. Please try another payment attempt.');
        }

        return $this->module->l('Unable to confirm the payment return.');
    }

    public function getOrderByCartId($cartId)
    {
        $orderId = (int) Order::getIdByCartId((int) $cartId);

        if ($orderId <= 0) {
            return null;
        }

        return $this->loadOrder($orderId);
    }

    public function loadOrder($orderId)
    {
        $order = new Order((int) $orderId);

        if (!Validate::isLoadedObject($order)) {
            return null;
        }

        return $order;
    }

    public function checkCurrency($cart)
    {
        $currencyOrder = new Currency((int) $cart->id_currency);
        $currenciesModule = $this->module->getCurrency((int) $cart->id_currency);

        if (empty($currenciesModule)) {
            return false;
        }

        foreach ($currenciesModule as $currencyModule) {
            if ((int) $currencyOrder->id === (int) $currencyModule['id_currency']) {
                return true;
            }
        }

        return false;
    }

    public function findOrderForWebhook(array $normalized)
    {
        if (!empty($normalized['tracking_id'])) {
            $cartId = $this->module->extractCartIdFromTrackingId($normalized['tracking_id']);
            if ($cartId > 0) {
                $order = $this->getOrderByCartId($cartId);
                if ($order) {
                    return $order;
                }
            }

            $record = $this->module->getPaymentRecordByTrackingId($normalized['tracking_id']);
            if (!empty($record['order_id'])) {
                return $this->loadOrder((int) $record['order_id']);
            }
        }

        if (!empty($normalized['uid'])) {
            $record = $this->module->getPaymentRecordByUid($normalized['uid']);
            if (!empty($record['order_id'])) {
                return $this->loadOrder((int) $record['order_id']);
            }
        }

        return null;
    }

    public function handleWebhook($rawBody, $signature)
    {
        if (!is_string($rawBody) || $rawBody === '') {
            return array(400, '');
        }

        if ($signature === '') {
            $this->module->log('error', 'Webhook signature verification failed (missing header).');

            return array(403, '');
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return array(400, '');
        }

        $normalized = $this->module->normalizeWebhookPayload($payload);
        $order = $this->module->findOrderForWebhook($normalized);
        $existing = $order ? $this->module->getPaymentRecordByOrderId((int) $order->id) : false;
        $method = is_array($existing) && isset($existing['payment_method']) ? (string) $existing['payment_method'] : '';

        if (!$order || $method === '') {
            $this->module->log('debug', 'Webhook order not found.', $normalized);

            return array(200, 'ok');
        }

        $signatureKey = $this->module->getMethodCredentials($method)['signature_key'];
        if ($signatureKey === '' || !hash_equals(hash('sha256', $rawBody . $signatureKey), $signature)) {
            $this->module->log('error', 'Webhook signature verification failed.', array(
                'order_id' => (int) $order->id,
                'method' => $method,
            ));

            return array(403, '');
        }

        $effectiveStatus = $this->module->applyPaymentStatus($order, array(
            'status' => $normalized['status'],
            'uid' => $normalized['uid'],
        ));

        $this->module->savePaymentRecord(array(
            'order_id' => (int) $order->id,
            'cart_id' => (int) $order->id_cart,
            'payment_method' => $method,
            'tracking_id' => $normalized['tracking_id'] !== '' ? $normalized['tracking_id'] : (isset($existing['tracking_id']) ? $existing['tracking_id'] : ''),
            'payment_uid' => $normalized['uid'] !== '' ? $normalized['uid'] : (isset($existing['payment_uid']) ? $existing['payment_uid'] : ''),
            'status' => $effectiveStatus !== '' ? $effectiveStatus : (isset($existing['status']) ? $existing['status'] : ''),
            'redirect_url' => isset($existing['redirect_url']) ? $existing['redirect_url'] : '',
            'payload_json' => isset($existing['payload_json']) ? $existing['payload_json'] : '',
            'response_json' => $this->module->encodeStorageJson($this->module->sanitizeWebhookPayloadForStorage($payload)),
            'created_at' => isset($existing['created_at']) ? $existing['created_at'] : null,
        ));

        return array(200, 'ok');
    }

    public function applyPaymentStatus(Order $order, array $data)
    {
        $status = $this->module->normalizePaymentStatus(isset($data['status']) ? $data['status'] : '');
        $uid = isset($data['uid']) ? (string) $data['uid'] : '';
        $currentStatus = '';
        $existing = $this->module->getPaymentRecordByOrderId((int) $order->id);
        if (is_array($existing) && isset($existing['status'])) {
            $currentStatus = $this->module->normalizePaymentStatus($existing['status']);
        }

        $effectiveStatus = $this->resolvePaymentStatusTransition($order, $currentStatus, $status);

        if ($uid !== '') {
            $this->updateOrderPaymentTransactionId($order, $uid);
        }

        if ($effectiveStatus === '' || $effectiveStatus === $currentStatus) {
            if ($status !== '' && $status !== $currentStatus) {
                $this->module->log('debug', 'Ignored non-monotonic payment status transition.', array(
                    'order_id' => (int) $order->id,
                    'current_status' => $currentStatus,
                    'incoming_status' => $status,
                ));
            }

            return $effectiveStatus;
        }

        if (in_array($effectiveStatus, array('success', 'settlement in progress'), true)) {
            if (!$this->isOrderPaid($order)) {
                $this->changeOrderState($order, (int) Configuration::get('PS_OS_PAYMENT'));
            }

            return $effectiveStatus;
        }

        if ($effectiveStatus === 'failed') {
            if ($this->isOrderPaid($order)) {
                $this->module->log('debug', 'Ignored failed webhook for already paid order.', array(
                    'order_id' => (int) $order->id,
                ));

                return $currentStatus;
            }

            $this->changeOrderState($order, (int) Configuration::get('PS_OS_ERROR'));

            return $effectiveStatus;
        }

        if (in_array($effectiveStatus, array('pending', 'new'), true)) {
            $this->changeOrderState($order, $this->module->getPendingOrderStateId());
        }

        return $effectiveStatus;
    }

    public function createGatewayRefund(array $payment, $amountMinor, $reason = '')
    {
        $method = isset($payment['payment_method']) ? (string) $payment['payment_method'] : '';
        $endpoint = $this->getRefundEndpoint($method);

        if ($endpoint === '') {
            return array(
                'success' => false,
                'message' => 'Refund is not supported for this payment method.',
            );
        }

        $parentUid = isset($payment['payment_uid']) ? trim((string) $payment['payment_uid']) : '';
        if ($parentUid === '') {
            return array(
                'success' => false,
                'message' => 'Cannot refund because payment UID is missing.',
            );
        }

        $amountMinor = (int) $amountMinor;
        if ($amountMinor <= 0) {
            return array(
                'success' => false,
                'message' => 'Refund amount in minor units must be greater than zero.',
            );
        }

        $payload = array(
            'project_id' => $this->module->getMethodCredentials($method)['project_id'],
            'parent_uid' => $parentUid,
            'amount' => $amountMinor,
        );

        $reason = trim((string) $reason);
        if ($reason !== '') {
            $payload['reason'] = Tools::substr($reason, 0, \Presta_Plugin::REFUND_REASON_MAX_LENGTH);
        }

        $response = $this->module->getGatewayApiClient($method)->post($endpoint, $payload);
        if (empty($response['success'])) {
            return $response;
        }

        $body = isset($response['body']) && is_array($response['body']) ? $response['body'] : array();
        if ($body === array()) {
            return array(
                'success' => false,
                'message' => 'Invalid refund response from payment API.',
            );
        }

        $status = !empty($body['status']) ? $this->module->normalizePaymentStatus($body['status']) : '';
        if ($status === 'failed') {
            return array(
                'success' => false,
                'message' => !empty($body['message']) ? (string) $body['message'] : 'Refund was rejected by payment API.',
                'body' => $body,
            );
        }

        return array(
            'success' => true,
            'body' => $body,
        );
    }

    public function handleProductCancel(array $params)
    {
        static $processedRefunds = array();

        $order = isset($params['order']) ? $params['order'] : null;
        if ((!$order instanceof Order || !Validate::isLoadedObject($order)) && !empty($params['id_order'])) {
            $order = new Order((int) $params['id_order']);
        }

        $orderDetailId = isset($params['id_order_detail']) ? (int) $params['id_order_detail'] : 0;
        $refundQuantity = isset($params['cancel_quantity']) ? (int) $params['cancel_quantity'] : 0;
        if ($refundQuantity <= 0 && isset($params['quantity'])) {
            $refundQuantity = (int) $params['quantity'];
        }
        $action = isset($params['action']) ? (string) $params['action'] : '';
        $reason = isset($params['cancel_reason']) ? (string) $params['cancel_reason'] : '';

        // On PrestaShop 8.x both actionProductCancel and actionOrderSlipAdd fire for a
        // refund. If the credit-slip path already refunded this order in this request,
        // skip here so the gateway is never charged twice.
        if ($order instanceof Order && Validate::isLoadedObject($order)
            && !empty($this->slipRefundedThisRequest[(int) $order->id])) {
            return;
        }

        if (!$order instanceof Order || !Validate::isLoadedObject($order) || $orderDetailId <= 0 || $refundQuantity <= 0) {
            return;
        }

        $requestKey = implode(':', array(
            (int) $order->id,
            $orderDetailId,
            $refundQuantity,
            $action,
        ));
        if (isset($processedRefunds[$requestKey])) {
            return;
        }
        $processedRefunds[$requestKey] = true;

        if (!$this->shouldProcessGatewayRefund($order)) {
            return;
        }

        $orderDetail = new OrderDetail($orderDetailId);
        if (!Validate::isLoadedObject($orderDetail) || (int) $orderDetail->id_order !== (int) $order->id) {
            $this->module->log('error', 'Refund skipped because order detail is invalid.', array(
                'order_id' => (int) $order->id,
                'order_detail_id' => $orderDetailId,
            ));

            return;
        }

        $refundAmountMinor = $this->calculateRefundAmountMinor($order, $orderDetail, $refundQuantity);
        if ($refundAmountMinor <= 0) {
            $this->module->log('error', 'Refund skipped because calculated amount is invalid.', array(
                'order_id' => (int) $order->id,
                'order_detail_id' => $orderDetailId,
                'cancel_quantity' => $refundQuantity,
            ));

            return;
        }

        $payment = $this->module->getPaymentRecordByOrderId((int) $order->id);
        $refundResponse = $this->createGatewayRefund(is_array($payment) ? $payment : array(), $refundAmountMinor, $reason);
        if (empty($refundResponse['success'])) {
            $this->refundGatewayState[(int) $order->id] = false;
            $this->module->log('error', 'Gateway refund failed after PrestaShop refund action.', array(
                'order_id' => (int) $order->id,
                'order_detail_id' => $orderDetailId,
                'cancel_quantity' => $refundQuantity,
                'amount_minor' => $refundAmountMinor,
                'message' => isset($refundResponse['message']) ? (string) $refundResponse['message'] : 'Unknown refund error',
                'action' => $action,
            ));

            return;
        }

        $refundBody = isset($refundResponse['body']) && is_array($refundResponse['body']) ? $refundResponse['body'] : array();
        $refundStatus = !empty($refundBody['status']) ? $this->module->normalizePaymentStatus($refundBody['status']) : 'unknown';
        $refundUid = isset($refundBody['uid']) ? (string) $refundBody['uid'] : '';

        if (!isset($this->refundGatewayState[(int) $order->id]) || $this->refundGatewayState[(int) $order->id] !== false) {
            $this->refundGatewayState[(int) $order->id] = true;
        }

        if (!isset($this->refundQuantityAccumulator[(int) $order->id])) {
            $this->refundQuantityAccumulator[(int) $order->id] = array();
        }
        if (!isset($this->refundQuantityAccumulator[(int) $order->id][$orderDetailId])) {
            $this->refundQuantityAccumulator[(int) $order->id][$orderDetailId] = 0;
        }
        $this->refundQuantityAccumulator[(int) $order->id][$orderDetailId] += $refundQuantity;

        $this->module->log('info', 'Gateway refund requested from PrestaShop Back Office.', array(
            'order_id' => (int) $order->id,
            'order_detail_id' => $orderDetailId,
            'cancel_quantity' => $refundQuantity,
            'amount_minor' => $refundAmountMinor,
            'parent_uid' => is_array($payment) && isset($payment['payment_uid']) ? (string) $payment['payment_uid'] : '',
            'refund_uid' => $refundUid,
            'refund_status' => $refundStatus,
            'action' => $action,
        ));

        if ($this->isOrderFullyRefundedWithPendingQuantities($order, $this->refundQuantityAccumulator[(int) $order->id])) {
            $refundStateId = (int) Configuration::get('PS_OS_REFUND');
            if ($refundStateId > 0) {
                $this->changeOrderState($order, $refundStateId);
            }
        }
    }

    public function handleOrderSlipAdd(array $params)
    {
        static $processedSlips = array();

        $order = isset($params['order']) ? $params['order'] : null;
        if (!$order instanceof Order || !Validate::isLoadedObject($order)) {
            return;
        }

        $orderId = (int) $order->id;

        if (!$this->shouldProcessGatewayRefund($order)) {
            return;
        }

        // A prior gateway refund in this request already failed — do not proceed.
        if (isset($this->refundGatewayState[$orderId]) && $this->refundGatewayState[$orderId] === false) {
            return;
        }

        // The credit slip is the canonical "money returned" event on every PrestaShop
        // version (1.7.6 -> 8.x). On 1.7.6 the legacy Back Office fires ONLY this hook
        // for both partial refunds and cancel-with-credit-slip, so this is where the
        // gateway /card/refund has to be issued. Skip only if the product-cancel path
        // already refunded this order in this same request (PrestaShop 8.x fires both).
        $alreadyRefundedByCancel = isset($this->refundGatewayState[$orderId]) && $this->refundGatewayState[$orderId] === true;

        if (!$alreadyRefundedByCancel) {
            $slipId = (int) Db::getInstance()->getValue(
                'SELECT MAX(`id_order_slip`) FROM `' . _DB_PREFIX_ . 'order_slip` WHERE `id_order` = ' . $orderId
            );

            if ($slipId > 0 && !isset($processedSlips[$slipId])) {
                $processedSlips[$slipId] = true;
                $refundAmountMinor = $this->calculateSlipRefundAmountMinor($order, $slipId);

                if ($refundAmountMinor > 0) {
                    $payment = $this->module->getPaymentRecordByOrderId($orderId);
                    $refundResponse = $this->createGatewayRefund(is_array($payment) ? $payment : array(), $refundAmountMinor);

                    if (empty($refundResponse['success'])) {
                        $this->refundGatewayState[$orderId] = false;
                        $this->module->log('error', 'Gateway refund failed after credit slip creation.', array(
                            'order_id' => $orderId,
                            'order_slip_id' => $slipId,
                            'amount_minor' => $refundAmountMinor,
                            'message' => isset($refundResponse['message']) ? (string) $refundResponse['message'] : 'Unknown refund error',
                        ));

                        return;
                    }

                    $refundBody = isset($refundResponse['body']) && is_array($refundResponse['body']) ? $refundResponse['body'] : array();
                    $this->refundGatewayState[$orderId] = true;
                    $this->slipRefundedThisRequest[$orderId] = true;

                    $this->module->log('info', 'Gateway refund requested from PrestaShop Back Office.', array(
                        'order_id' => $orderId,
                        'order_slip_id' => $slipId,
                        'amount_minor' => $refundAmountMinor,
                        'parent_uid' => is_array($payment) && isset($payment['payment_uid']) ? (string) $payment['payment_uid'] : '',
                        'refund_uid' => isset($refundBody['uid']) ? (string) $refundBody['uid'] : '',
                        'refund_status' => !empty($refundBody['status']) ? $this->module->normalizePaymentStatus($refundBody['status']) : 'unknown',
                    ));
                } else {
                    $this->module->log('debug', 'Credit slip carries no refundable amount; gateway refund skipped.', array(
                        'order_id' => $orderId,
                        'order_slip_id' => $slipId,
                    ));
                }
            }
        }

        // Flip to the Refunded state only after a gateway refund actually succeeded for this
        // order (via this slip or the product-cancel path) AND every line is fully refunded.
        // Never mark an order Refunded without a matching gateway refund.
        $gatewayRefunded = isset($this->refundGatewayState[$orderId]) && $this->refundGatewayState[$orderId] === true;
        if ($gatewayRefunded && $this->isOrderFullyRefunded($order)) {
            $refundStateId = (int) Configuration::get('PS_OS_REFUND');
            if ($refundStateId > 0) {
                $this->changeOrderState($order, $refundStateId);
            }
        }
    }

    private function resolvePaymentStatusTransition(Order $order, $currentStatus, $incomingStatus)
    {
        $currentStatus = $this->module->normalizePaymentStatus($currentStatus);
        $incomingStatus = $this->module->normalizePaymentStatus($incomingStatus);

        if ($incomingStatus === '') {
            return $currentStatus;
        }

        if ($this->isOrderPaid($order)) {
            if (!$this->isPaymentStatusSuccessful($incomingStatus)) {
                return $currentStatus;
            }

            if ($currentStatus !== '' && $this->getPaymentStatusRank($incomingStatus) < $this->getPaymentStatusRank($currentStatus)) {
                return $currentStatus;
            }

            return $incomingStatus;
        }

        if ($currentStatus === '') {
            return $incomingStatus;
        }

        if ($this->isPaymentStatusSuccessful($currentStatus)) {
            if (!$this->isPaymentStatusSuccessful($incomingStatus)) {
                return $currentStatus;
            }

            return $this->getPaymentStatusRank($incomingStatus) < $this->getPaymentStatusRank($currentStatus)
                ? $currentStatus
                : $incomingStatus;
        }

        if ($currentStatus === 'failed' && in_array($incomingStatus, array('new', 'pending'), true)) {
            return $currentStatus;
        }

        $currentRank = $this->getPaymentStatusRank($currentStatus);
        $incomingRank = $this->getPaymentStatusRank($incomingStatus);

        if ($currentRank > 0 && $incomingRank > 0 && $incomingRank < $currentRank) {
            return $currentStatus;
        }

        return $incomingStatus;
    }

    private function shouldProcessGatewayRefund(Order $order)
    {
        if (!$this->module->isModuleActive()) {
            return false;
        }

        if ((string) $order->module !== $this->module->getModuleTechnicalName()) {
            return false;
        }

        $payment = $this->module->getPaymentRecordByOrderId((int) $order->id);
        if (!is_array($payment) || empty($payment['payment_method'])) {
            return false;
        }

        $method = (string) $payment['payment_method'];

        return $this->getRefundEndpoint($method) !== '' && $this->module->hasMethodCredentials($method);
    }

    private function calculateRefundAmountMinor(Order $order, OrderDetail $orderDetail, $refundQuantity)
    {
        $refundQuantity = (int) $refundQuantity;
        $orderedQuantity = (int) $orderDetail->product_quantity;

        if ($refundQuantity <= 0 || $orderedQuantity <= 0) {
            return 0;
        }

        $currency = new Currency((int) $order->id_currency);
        if (!Validate::isLoadedObject($currency)) {
            return 0;
        }

        $lineTotalMinor = $this->module->toMinorUnitsAmount((float) $orderDetail->total_price_tax_incl, $currency);
        if ($lineTotalMinor <= 0) {
            return 0;
        }

        return (int) round(($lineTotalMinor * $refundQuantity) / $orderedQuantity);
    }

    private function calculateSlipRefundAmountMinor(Order $order, $slipId)
    {
        $slip = new OrderSlip((int) $slipId);
        if (!Validate::isLoadedObject($slip) || (int) $slip->id_order !== (int) $order->id) {
            return 0;
        }

        $currency = new Currency((int) $order->id_currency);
        if (!Validate::isLoadedObject($currency)) {
            return 0;
        }

        // Amount-based refund (Back Office "Partial refund"): the slip carries the totals.
        $amount = (float) $slip->total_products_tax_incl + (float) $slip->total_shipping_tax_incl;

        // Quantity-based refund (Back Office "Refund products" / cancel): the slip and its
        // detail rows carry no monetary total on 1.7.6 — only product_quantity_refunded on the
        // order line is set — so value the slip from its line quantities x the order-line unit price.
        if ($amount <= 0) {
            $rows = Db::getInstance()->executeS(
                'SELECT sd.`product_quantity`, od.`unit_price_tax_incl`
                FROM `' . _DB_PREFIX_ . 'order_slip_detail` sd
                INNER JOIN `' . _DB_PREFIX_ . 'order_detail` od ON od.`id_order_detail` = sd.`id_order_detail`
                WHERE sd.`id_order_slip` = ' . (int) $slipId
            );
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $amount += (int) $row['product_quantity'] * (float) $row['unit_price_tax_incl'];
                }
            }
            $amount += (float) $slip->total_shipping_tax_incl;
        }

        return (int) $this->module->toMinorUnitsAmount($amount, $currency);
    }

    private function isOrderFullyRefunded(Order $order)
    {
        // Read the stored refunded/returned quantities directly. On 1.7.6 OrderSlip::create()
        // persists product_quantity_refunded BEFORE this hook fires, so the DB already reflects
        // the current slip — adding the slip's qtyList on top would double-count and flip the
        // order to Refunded after a partial refund.
        $orderDetails = $order->getOrderDetailList();
        if (!is_array($orderDetails) || $orderDetails === array()) {
            return false;
        }

        foreach ($orderDetails as $detail) {
            $orderedQuantity = isset($detail['product_quantity']) ? (int) $detail['product_quantity'] : 0;
            $refundedQuantity = isset($detail['product_quantity_refunded']) ? (int) $detail['product_quantity_refunded'] : 0;
            $returnedQuantity = isset($detail['product_quantity_return']) ? (int) $detail['product_quantity_return'] : 0;

            if ($orderedQuantity <= 0) {
                continue;
            }

            if (($refundedQuantity + $returnedQuantity) < $orderedQuantity) {
                return false;
            }
        }

        return true;
    }

    private function isOrderFullyRefundedWithPendingQuantities(Order $order, array $pendingQtyList)
    {
        $orderDetails = $order->getOrderDetailList();
        if (!is_array($orderDetails) || $orderDetails === array()) {
            return false;
        }

        foreach ($orderDetails as $detail) {
            $detailId = isset($detail['id_order_detail']) ? (int) $detail['id_order_detail'] : 0;
            $orderedQuantity = isset($detail['product_quantity']) ? (int) $detail['product_quantity'] : 0;
            $refundedQuantity = isset($detail['product_quantity_refunded']) ? (int) $detail['product_quantity_refunded'] : 0;
            $returnedQuantity = isset($detail['product_quantity_return']) ? (int) $detail['product_quantity_return'] : 0;
            $pendingQuantity = ($detailId > 0 && isset($pendingQtyList[$detailId])) ? (int) $pendingQtyList[$detailId] : 0;

            if ($orderedQuantity <= 0) {
                continue;
            }

            if (($refundedQuantity + $returnedQuantity + $pendingQuantity) < $orderedQuantity) {
                return false;
            }
        }

        return true;
    }

    private function getRefundEndpoint($method)
    {
        if ($method === \Presta_Plugin::METHOD_CARD) {
            return '/card/refund';
        }

        return '';
    }

    private function getPaymentStatusRank($status)
    {
        static $ranks = array(
            'new' => 10,
            'pending' => 20,
            'settlement in progress' => 30,
            'success' => 40,
        );

        return isset($ranks[$status]) ? $ranks[$status] : 0;
    }

    private function isPaymentStatusSuccessful($status)
    {
        return in_array($status, array('settlement in progress', 'success'), true);
    }

    private function changeOrderState(Order $order, $newStateId)
    {
        $newStateId = (int) $newStateId;

        if ($newStateId <= 0 || (int) $order->current_state === $newStateId) {
            return;
        }

        $history = new OrderHistory();
        $history->id_order = (int) $order->id;
        $history->changeIdOrderState($newStateId, $order, true);
        $history->addWithemail(true);
    }

    private function isOrderPaid(Order $order)
    {
        $state = new OrderState((int) $order->current_state);

        return Validate::isLoadedObject($state) && (bool) $state->paid;
    }

    private function updateOrderPaymentTransactionId(Order $order, $transactionId)
    {
        if ($transactionId === '') {
            return;
        }

        Db::getInstance()->update(
            'order_payment',
            array('transaction_id' => pSQL((string) $transactionId)),
            'order_reference = "' . pSQL((string) $order->reference) . '"'
        );
    }
}
