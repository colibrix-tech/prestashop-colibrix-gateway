<?php

class ColibrixGatewayOrderManager
{
    /** @var Presta_Plugin */
    private $module;

    /** @var array<int, bool> */
    private $refundGatewayState = array();

    /** @var array<int, array<int, int>> */
    private $refundQuantityAccumulator = array();

    public function __construct(Presta_Plugin $module)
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
            'project_id' => $this->module->getProjectId(),
            'parent_uid' => $parentUid,
            'amount' => $amountMinor,
        );

        $reason = trim((string) $reason);
        if ($reason !== '') {
            $payload['reason'] = Tools::substr($reason, 0, Presta_Plugin::REFUND_REASON_MAX_LENGTH);
        }

        $response = $this->module->getGatewayApiClient()->post($endpoint, $payload);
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
        $order = isset($params['order']) ? $params['order'] : null;
        if (!$order instanceof Order || !Validate::isLoadedObject($order)) {
            return;
        }

        $orderId = (int) $order->id;
        $qtyList = isset($params['qtyList']) && is_array($params['qtyList']) ? $params['qtyList'] : array();

        if (!$this->shouldProcessGatewayRefund($order)) {
            return;
        }

        if (isset($this->refundGatewayState[$orderId]) && $this->refundGatewayState[$orderId] === false) {
            return;
        }

        if (!$this->isOrderFullyRefundedAfterSlip($order, $qtyList)) {
            return;
        }

        $refundStateId = (int) Configuration::get('PS_OS_REFUND');
        if ($refundStateId > 0) {
            $this->changeOrderState($order, $refundStateId);
        }

        unset($this->refundGatewayState[$orderId]);
        unset($this->refundQuantityAccumulator[$orderId]);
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
        if (!$this->module->isModuleActive() || !$this->module->hasRequiredConfiguration()) {
            return false;
        }

        if ((string) $order->module !== $this->module->getModuleTechnicalName()) {
            return false;
        }

        $payment = $this->module->getPaymentRecordByOrderId((int) $order->id);
        if (!is_array($payment) || empty($payment['payment_method'])) {
            return false;
        }

        return $this->getRefundEndpoint((string) $payment['payment_method']) !== '';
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

    private function isOrderFullyRefundedAfterSlip(Order $order, array $qtyList)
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
            $currentSlipQuantity = ($detailId > 0 && isset($qtyList[$detailId])) ? (int) $qtyList[$detailId] : 0;

            if ($orderedQuantity <= 0) {
                continue;
            }

            if (($refundedQuantity + $returnedQuantity + $currentSlipQuantity) < $orderedQuantity) {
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
        if ($method === Presta_Plugin::METHOD_CARD) {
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
