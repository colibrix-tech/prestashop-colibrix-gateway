<?php

namespace PrestaShop\Module\ColibrixGateway\Payment;

use Address;
use Cart;
use Country;
use Currency;
use Customer;
use State;
use Tools;
use Validate;

class PayloadFactory
{
    /** @var \Presta_Plugin */
    private $module;

    public function __construct(\Presta_Plugin $module)
    {
        $this->module = $module;
    }

    public function buildPaymentPayload(Cart $cart, Customer $customer, Currency $currency, $method, $trackingId)
    {
        $invoiceAddress = new Address((int) $cart->id_address_invoice);
        if (!Validate::isLoadedObject($invoiceAddress)) {
            $invoiceAddress = new Address((int) $cart->id_address_delivery);
        }

        $amount = $this->module->toMinorUnitsAmount((float) $cart->getOrderTotal(true, Cart::BOTH), $currency);
        $language = $this->module->getCurrentLanguageIsoCode();
        $credentials = $this->module->getMethodCredentials($method);

        $customerPayload = array(
            'email' => (string) $customer->email,
            'first_name' => (string) $invoiceAddress->firstname,
            'last_name' => (string) $invoiceAddress->lastname,
            'country' => $this->getAddressCountryCode($invoiceAddress),
            'city' => (string) $invoiceAddress->city,
            'state' => $this->getAddressStateCode($invoiceAddress),
            'zip' => (string) $invoiceAddress->postcode,
            'address' => trim((string) $invoiceAddress->address1 . ' ' . (string) $invoiceAddress->address2),
            'phone' => (string) ($invoiceAddress->phone_mobile ?: $invoiceAddress->phone),
        );

        if ($method === \Presta_Plugin::METHOD_CARD) {
            return $this->filterEmpty(array(
                'project_id' => $credentials['project_id'],
                'transaction_type' => 'payment',
                'test' => $this->module->isTestMode(),
                'notification_url' => $this->module->getNotifyUrl(),
                'payment_method' => array(
                    'main_type' => 'bank_card',
                ),
                'order' => array(
                    'amount' => $amount,
                    'currency' => (string) $currency->iso_code,
                    'description' => sprintf('Cart #%d', (int) $cart->id),
                    'tracking_id' => (string) $trackingId,
                ),
                'settings' => array(
                    'success_url' => $this->module->buildReturnUrl((int) $cart->id, (string) $customer->secure_key, $method, 'success'),
                    'fail_url' => $this->module->buildReturnUrl((int) $cart->id, (string) $customer->secure_key, $method, 'failed'),
                    'cancel_url' => $this->module->buildReturnUrl((int) $cart->id, (string) $customer->secure_key, $method, 'cancel'),
                    'language' => Tools::substr($language, 0, 2),
                ),
                'customer' => $customerPayload,
            ));
        }

        return $this->filterEmpty(array(
            'project_id' => $credentials['project_id'],
            'transaction_type' => 'payment',
            'test' => $this->module->isTestMode(),
            'notification_url' => $this->module->getNotifyUrl(),
            'method' => array(
                'type' => 'bank_transfer',
            ),
            'amount' => $amount,
            'currency' => (string) $currency->iso_code,
            'description' => sprintf('Cart #%d', (int) $cart->id),
            'tracking_id' => (string) $trackingId,
            'return_url' => $this->module->buildReturnUrl((int) $cart->id, (string) $customer->secure_key, $method, 'success'),
            'customer' => $customerPayload,
        ));
    }

    public function normalizeGatewayResponse(array $body, $method)
    {
        if ($method === \Presta_Plugin::METHOD_CARD) {
            return array(
                'redirect_url' => isset($body['redirect_url']) ? (string) $body['redirect_url'] : '',
                'uid' => isset($body['uid']) ? (string) $body['uid'] : '',
                'status' => isset($body['status']) ? (string) $body['status'] : '',
                'message' => isset($body['message']) ? (string) $body['message'] : '',
            );
        }

        return array(
            'redirect_url' => isset($body['transaction']['form']['redirect_url']) ? (string) $body['transaction']['form']['redirect_url'] : '',
            'uid' => isset($body['transaction']['uid']) ? (string) $body['transaction']['uid'] : '',
            'status' => isset($body['transaction']['status']) ? (string) $body['transaction']['status'] : '',
            'message' => isset($body['message']) ? (string) $body['message'] : '',
        );
    }

    public function buildTrackingId(Cart $cart)
    {
        return 'ps-cart-' . (int) $cart->id;
    }

    public function normalizeWebhookPayload(array $data)
    {
        $trackingId = '';
        $uid = '';
        $status = '';

        if (!empty($data['tracking_id'])) {
            $trackingId = (string) $data['tracking_id'];
        } elseif (!empty($data['order']['tracking_id'])) {
            $trackingId = (string) $data['order']['tracking_id'];
        } elseif (!empty($data['transaction']['tracking_id'])) {
            $trackingId = (string) $data['transaction']['tracking_id'];
        }

        if (!empty($data['uid'])) {
            $uid = (string) $data['uid'];
        } elseif (!empty($data['transaction']['uid'])) {
            $uid = (string) $data['transaction']['uid'];
        }

        if (!empty($data['status'])) {
            $status = (string) $data['status'];
        } elseif (!empty($data['transaction']['status'])) {
            $status = (string) $data['transaction']['status'];
        } elseif (!empty($data['payment']['status'])) {
            $status = (string) $data['payment']['status'];
        }

        return array(
            'tracking_id' => trim($trackingId),
            'uid' => trim($uid),
            'status' => trim($status),
        );
    }

    public function extractCartIdFromTrackingId($trackingId)
    {
        if (preg_match('/^\d+$/', (string) $trackingId)) {
            return (int) $trackingId;
        }

        if (preg_match('/^ps-cart-(\d+)$/', (string) $trackingId, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    public function normalizePaymentStatus($status)
    {
        $normalized = Tools::strtolower(trim((string) $status));

        if ($normalized === 'settlement_in_progress') {
            return 'settlement in progress';
        }

        return $normalized;
    }

    public function sanitizePaymentPayloadForStorage(array $payload)
    {
        $sanitized = array(
            'project_id' => isset($payload['project_id']) ? (int) $payload['project_id'] : null,
            'transaction_type' => isset($payload['transaction_type']) ? (string) $payload['transaction_type'] : null,
            'test' => isset($payload['test']) ? (bool) $payload['test'] : null,
        );

        if (!empty($payload['payment_method']['main_type'])) {
            $sanitized['payment_method'] = array(
                'main_type' => (string) $payload['payment_method']['main_type'],
            );
        } elseif (!empty($payload['method']['type'])) {
            $sanitized['method'] = array(
                'type' => (string) $payload['method']['type'],
            );
        }

        if (isset($payload['order']) && is_array($payload['order'])) {
            $sanitized['order'] = array(
                'amount' => isset($payload['order']['amount']) ? (int) $payload['order']['amount'] : null,
                'currency' => isset($payload['order']['currency']) ? (string) $payload['order']['currency'] : null,
                'description' => isset($payload['order']['description']) ? (string) $payload['order']['description'] : null,
                'tracking_id' => isset($payload['order']['tracking_id']) ? (string) $payload['order']['tracking_id'] : null,
            );
        } else {
            $sanitized['amount'] = isset($payload['amount']) ? (int) $payload['amount'] : null;
            $sanitized['currency'] = isset($payload['currency']) ? (string) $payload['currency'] : null;
            $sanitized['description'] = isset($payload['description']) ? (string) $payload['description'] : null;
            $sanitized['tracking_id'] = isset($payload['tracking_id']) ? (string) $payload['tracking_id'] : null;
        }

        return $this->filterEmpty($sanitized);
    }

    public function sanitizeGatewayResponseForStorage(array $body)
    {
        $sanitized = array(
            'uid' => '',
            'status' => '',
            'tracking_id' => '',
            'message' => '',
            'redirect_url_host' => '',
        );

        if (!empty($body['uid'])) {
            $sanitized['uid'] = (string) $body['uid'];
        } elseif (!empty($body['transaction']['uid'])) {
            $sanitized['uid'] = (string) $body['transaction']['uid'];
        }

        if (!empty($body['status'])) {
            $sanitized['status'] = $this->normalizePaymentStatus($body['status']);
        } elseif (!empty($body['transaction']['status'])) {
            $sanitized['status'] = $this->normalizePaymentStatus($body['transaction']['status']);
        }

        if (!empty($body['tracking_id'])) {
            $sanitized['tracking_id'] = (string) $body['tracking_id'];
        } elseif (!empty($body['order']['tracking_id'])) {
            $sanitized['tracking_id'] = (string) $body['order']['tracking_id'];
        } elseif (!empty($body['transaction']['tracking_id'])) {
            $sanitized['tracking_id'] = (string) $body['transaction']['tracking_id'];
        }

        if (!empty($body['message'])) {
            $sanitized['message'] = (string) $body['message'];
        }

        $redirectUrl = '';
        if (!empty($body['redirect_url'])) {
            $redirectUrl = (string) $body['redirect_url'];
        } elseif (!empty($body['transaction']['form']['redirect_url'])) {
            $redirectUrl = (string) $body['transaction']['form']['redirect_url'];
        }

        if ($redirectUrl !== '') {
            $host = parse_url($redirectUrl, PHP_URL_HOST);
            $sanitized['redirect_url_host'] = is_string($host) ? $host : '';
        }

        return $this->filterEmpty($sanitized);
    }

    public function sanitizeWebhookPayloadForStorage(array $payload)
    {
        $normalized = $this->normalizeWebhookPayload($payload);
        $sanitized = array(
            'tracking_id' => $normalized['tracking_id'],
            'uid' => $normalized['uid'],
            'status' => $this->normalizePaymentStatus($normalized['status']),
        );

        if (!empty($payload['message'])) {
            $sanitized['message'] = (string) $payload['message'];
        }

        if (!empty($payload['event'])) {
            $sanitized['event'] = (string) $payload['event'];
        } elseif (!empty($payload['event_type'])) {
            $sanitized['event'] = (string) $payload['event_type'];
        }

        return $this->filterEmpty($sanitized);
    }

    public function encodeStorageJson(array $data)
    {
        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : '';
    }

    private function getAddressCountryCode(Address $address)
    {
        if (empty($address->id_country)) {
            return '';
        }

        $country = new Country((int) $address->id_country);

        return Validate::isLoadedObject($country) ? (string) $country->iso_code : '';
    }

    private function getAddressStateCode(Address $address)
    {
        if (empty($address->id_state)) {
            return '';
        }

        $state = new State((int) $address->id_state);

        return Validate::isLoadedObject($state) ? (string) $state->iso_code : '';
    }

    private function filterEmpty(array $value)
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $item = $this->filterEmpty($item);
                if ($item === array()) {
                    unset($value[$key]);
                    continue;
                }

                $value[$key] = $item;
                continue;
            }

            if ($item === null || $item === '') {
                unset($value[$key]);
            }
        }

        return $value;
    }
}
