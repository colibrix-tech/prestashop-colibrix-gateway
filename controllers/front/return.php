<?php

class Presta_PluginReturnModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function initContent()
    {
        parent::initContent();

        $encodedMessage = (string) Tools::getValue('message');
        if ($encodedMessage !== '') {
            $messageExpires = (int) Tools::getValue('message_expires');
            $messageToken = (string) Tools::getValue('message_token');
            $messageMethod = (string) Tools::getValue('method');

            if ($this->module->isValidSignedErrorMessage($encodedMessage, $messageExpires, $messageToken, $messageMethod)) {
                $decodedMessage = base64_decode($encodedMessage, true);
                $this->renderMessage(is_string($decodedMessage) ? $decodedMessage : $this->module->buildReturnErrorMessage('failed'), true);
            } else {
                $this->renderMessage($this->module->buildReturnErrorMessage('failed'), true);
            }

            return;
        }

        $cartId = (int) Tools::getValue('cart_id');
        $method = (string) Tools::getValue('method');
        $result = (string) Tools::getValue('result');
        $expires = (int) Tools::getValue('expires');
        $token = (string) Tools::getValue('token');

        if ($cartId <= 0) {
            $this->renderMessage($this->module->buildReturnErrorMessage($result), true);

            return;
        }

        $order = $this->module->getOrderByCartId($cartId);
        if (!$order) {
            $this->renderMessage($this->module->buildReturnErrorMessage($result), true);

            return;
        }

        $customer = new Customer((int) $order->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            $this->renderMessage($this->module->buildReturnErrorMessage($result), true);

            return;
        }

        if (!$this->module->isValidReturnRequest($cartId, (string) $customer->secure_key, $method, $expires, $token)) {
            $this->renderMessage($this->module->buildReturnErrorMessage($result), true);

            return;
        }

        Tools::redirect($this->context->link->getPageLink('order-confirmation', true, null, array(
            'id_cart' => $cartId,
            'id_module' => (int) $this->module->id,
            'id_order' => (int) $order->id,
            'key' => (string) $customer->secure_key,
        )));
    }

    private function renderMessage($message, $isError = false)
    {
        $this->context->smarty->assign(array(
            'presta_plugin_return_title' => $isError
                ? $this->module->l('Payment status', 'return')
                : $this->module->displayName,
            'presta_plugin_return_message' => (string) $message,
            'presta_plugin_return_is_error' => (bool) $isError,
            'presta_plugin_back_to_checkout_url' => $this->context->link->getPageLink('order', true, null, array('step' => 3)),
            'presta_plugin_back_to_checkout_label' => $this->module->l('Back to checkout', 'return'),
        ));

        $this->setTemplate('module:' . $this->module->name . '/views/templates/front/error.tpl');
    }
}
