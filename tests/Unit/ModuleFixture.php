<?php

trait ModuleFixture
{
    private static $general = array(
        'PRESTA_PLUGIN_API_BASE_URL' => 'https://mapi.example',
        'PRESTA_PLUGIN_CARD_ENABLED' => 1,
        'PRESTA_PLUGIN_CARD_TITLE' => 'Bank card',
        'PRESTA_PLUGIN_APM_ENABLED' => 1,
        'PRESTA_PLUGIN_APM_TITLE' => 'Alternative payment methods',
        'PS_OS_PAYMENT' => 2,
        'PS_OS_REFUND' => 7,
        'PRESTA_PLUGIN_OS_PENDING' => 3,
    );

    private static $card = array(
        'PRESTA_PLUGIN_PROJECT_ID' => '101',
        'PRESTA_PLUGIN_API_KEY' => 'card-api-key',
        'PRESTA_PLUGIN_SIGNATURE_KEY' => 'card-sig-key',
    );

    private static $apm = array(
        'PRESTA_PLUGIN_APM_PROJECT_ID' => '202',
        'PRESTA_PLUGIN_APM_API_KEY' => 'apm-api-key',
        'PRESTA_PLUGIN_APM_SIGNATURE_KEY' => 'apm-sig-key',
    );

    protected function setUp(): void
    {
        TestState::reset();
        TestPlugin::resetState();
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    private function createModule(array $configuration)
    {
        TestState::$configuration = $configuration;

        return new TestPlugin();
    }
}
