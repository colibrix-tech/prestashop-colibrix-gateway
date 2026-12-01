<?php

class Presta_PluginValidationModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        $method = (string) Tools::getValue('method');
        $expires = (int) Tools::getValue('expires');
        $nonce = (string) Tools::getValue('nonce');
        $token = (string) Tools::getValue('token');

        if (!$this->isPostRequest() || !$this->isValidRequestContext() || !$this->isMethodAvailable($method)) {
            $this->redirectToOrder();
        }

        $cart = $this->context->cart;
        $customer = new Customer((int) $cart->id_customer);
        $currency = $this->context->currency;

        if (!Validate::isLoadedObject($customer) || !Validate::isLoadedObject($currency)) {
            $this->redirectToError($method, $this->module->l('Invalid customer or currency context.', 'validation'));
        }

        if (!$this->module->isValidCheckoutRequest((int) $cart->id, (string) $customer->secure_key, $method, $expires, $token, $nonce)) {
            $this->module->log('error', 'Checkout token verification failed.', array(
                'cart_id' => (int) $cart->id,
                'method' => $method,
                'nonce_present' => $nonce !== '',
            ));

            $this->redirectToOrder();
        }

        $existingOrderId = (int) Order::getIdByCartId((int) $cart->id);
        if ($existingOrderId > 0) {
            Tools::redirect($this->module->buildReturnUrl((int) $cart->id, (string) $customer->secure_key, $method, 'success'));
        }

        $trackingId = $this->module->buildTrackingId($cart);
        $payload = $this->module->buildPaymentPayload($cart, $customer, $currency, $method, $trackingId);
        $apiResponse = $this->module->createGatewayPayment($payload, $method);

        if (empty($apiResponse['success'])) {
            $this->module->log('error', 'Payment initialization failed.', array(
                'method' => $method,
                'cart_id' => (int) $cart->id,
                'message' => isset($apiResponse['message']) ? $apiResponse['message'] : 'Unknown error',
            ));

            $this->redirectToError($method, $this->module->l('Unable to initialize payment.', 'validation'));
        }

        $gatewayData = $this->module->normalizeGatewayResponse(
            isset($apiResponse['body']) ? $apiResponse['body'] : array(),
            $method
        );

        if (empty($gatewayData['redirect_url'])) {
            $this->module->log('error', 'Gateway response does not contain a redirect URL.', array(
                'method' => $method,
                'cart_id' => (int) $cart->id,
                'message' => isset($gatewayData['message']) ? (string) $gatewayData['message'] : '',
            ));

            $this->redirectToError($method, $this->module->l('Unable to continue to the payment page.', 'validation'));
        }

        $pendingState = (int) $this->module->getPendingOrderStateId();
        $orderTotal = (float) $cart->getOrderTotal(true, Cart::BOTH);

        $this->module->validateOrder(
            (int) $cart->id,
            $pendingState,
            $orderTotal,
            $this->module->getMethodTitle($method),
            null,
            array(
                'transaction_id' => !empty($gatewayData['uid']) ? (string) $gatewayData['uid'] : $trackingId,
            ),
            (int) $currency->id,
            false,
            (string) $customer->secure_key
        );

        $orderId = (int) $this->module->currentOrder;
        if ($orderId <= 0) {
            $this->redirectToError($method, $this->module->l('PrestaShop order was not created.', 'validation'));
        }

        $this->module->savePaymentRecord(array(
            'order_id' => $orderId,
            'cart_id' => (int) $cart->id,
            'payment_method' => $method,
            'tracking_id' => $trackingId,
            'payment_uid' => isset($gatewayData['uid']) ? (string) $gatewayData['uid'] : '',
            'status' => !empty($gatewayData['status']) ? $this->module->normalizePaymentStatus($gatewayData['status']) : 'new',
            'redirect_url' => (string) $gatewayData['redirect_url'],
            'payload_json' => $this->module->encodeStorageJson($this->module->sanitizePaymentPayloadForStorage($payload)),
            'response_json' => $this->module->encodeStorageJson(
                $this->module->sanitizeGatewayResponseForStorage(isset($apiResponse['body']) ? $apiResponse['body'] : array())
            ),
        ));

        Tools::redirect((string) $gatewayData['redirect_url']);
    }

    private function isPostRequest()
    {
        return isset($_SERVER['REQUEST_METHOD'])
            && Tools::strtoupper((string) $_SERVER['REQUEST_METHOD']) === 'POST';
    }

    private function isValidRequestContext()
    {
        return Validate::isLoadedObject($this->context->cart)
            && Validate::isUnsignedInt($this->context->cart->id_customer)
            && Validate::isUnsignedInt($this->context->cart->id_address_delivery)
            && Validate::isUnsignedInt($this->context->cart->id_address_invoice);
    }

    private function isMethodAvailable($method)
    {
        if (!$this->module->active || !in_array($method, array(Presta_Plugin::METHOD_CARD, Presta_Plugin::METHOD_APM), true)) {
            return false;
        }

        if (!$this->module->hasMethodCredentials($method)) {
            return false;
        }

        if (!$this->module->isMethodEnabled($method)) {
            return false;
        }

        if (!$this->module->checkCurrency($this->context->cart)) {
            return false;
        }

        $modules = Module::getPaymentModules();
        foreach ($modules as $paymentModule) {
            if (isset($paymentModule['name']) && $paymentModule['name'] === $this->module->name) {
                return true;
            }
        }

        return false;
    }

    private function redirectToOrder()
    {
        Tools::redirect($this->context->link->getPageLink('order', true, null, array('step' => 3)));
    }

    private function redirectToError($method, $message)
    {
        $signedMessage = $this->module->buildSignedErrorMessageParams($message, $method);

        Tools::redirect($this->context->link->getModuleLink($this->module->name, 'return', array(
            'result' => 'failed',
            'method' => (string) $signedMessage['method'],
            'message' => (string) $signedMessage['message'],
            'message_expires' => (int) $signedMessage['message_expires'],
            'message_token' => (string) $signedMessage['message_token'],
        ), true));
    }
}
