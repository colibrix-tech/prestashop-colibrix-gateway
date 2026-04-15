<?php

class Presta_PluginNotifyModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $display_header = false;
    public $display_footer = false;
    public $ajax = true;

    public function postProcess()
    {
        $rawBody = file_get_contents('php://input');
        $signature = $this->getRequestSignature();

        if (!is_string($rawBody) || $rawBody === '') {
            $this->respond(400);
        }

        if ($signature === '' || !hash_equals(hash('sha256', $rawBody . $this->module->getSignatureKey()), $signature)) {
            $this->module->log('error', 'Webhook signature verification failed.');
            $this->respond(403);
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            $this->respond(400);
        }

        $normalized = $this->module->normalizeWebhookPayload($payload);
        $order = $this->module->findOrderForWebhook($normalized);

        if (!$order) {
            $this->module->log('debug', 'Webhook order not found.', $normalized);
            $this->respond(200, 'ok');
        }

        $existing = $this->module->getPaymentRecordByOrderId((int) $order->id);
        $effectiveStatus = $this->module->applyPaymentStatus($order, array(
            'status' => isset($normalized['status']) ? $normalized['status'] : '',
            'uid' => isset($normalized['uid']) ? $normalized['uid'] : '',
        ));

        $this->module->savePaymentRecord(array(
            'order_id' => (int) $order->id,
            'cart_id' => (int) $order->id_cart,
            'payment_method' => isset($existing['payment_method']) ? $existing['payment_method'] : '',
            'tracking_id' => !empty($normalized['tracking_id']) ? $normalized['tracking_id'] : (isset($existing['tracking_id']) ? $existing['tracking_id'] : ''),
            'payment_uid' => !empty($normalized['uid']) ? $normalized['uid'] : (isset($existing['payment_uid']) ? $existing['payment_uid'] : ''),
            'status' => $effectiveStatus !== '' ? $effectiveStatus : (isset($existing['status']) ? $existing['status'] : ''),
            'redirect_url' => isset($existing['redirect_url']) ? $existing['redirect_url'] : '',
            'payload_json' => isset($existing['payload_json']) ? $existing['payload_json'] : '',
            'response_json' => $this->module->encodeStorageJson($this->module->sanitizeWebhookPayloadForStorage($payload)),
            'created_at' => isset($existing['created_at']) ? $existing['created_at'] : null,
        ));

        $this->respond(200, 'ok');
    }

    private function getRequestSignature()
    {
        $candidates = array(
            isset($_SERVER['HTTP_X_SIGNATURE']) ? $_SERVER['HTTP_X_SIGNATURE'] : null,
            isset($_SERVER['X-Signature']) ? $_SERVER['X-Signature'] : null,
            isset($_SERVER['X_SIGNATURE']) ? $_SERVER['X_SIGNATURE'] : null,
        );

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    private function respond($statusCode, $body = '')
    {
        http_response_code((int) $statusCode);
        header('Content-Type: text/plain; charset=utf-8');
        exit((string) $body);
    }
}
