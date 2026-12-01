<?php

class Presta_PluginNotifyModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $display_header = false;
    public $display_footer = false;
    public $ajax = true;

    public function postProcess()
    {
        list($statusCode, $body) = $this->module->handleWebhook(file_get_contents('php://input'), $this->getRequestSignature());

        $this->respond($statusCode, $body);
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
