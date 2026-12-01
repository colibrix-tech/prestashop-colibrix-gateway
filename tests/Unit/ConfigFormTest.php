<?php

use PHPUnit\Framework\TestCase;

final class ConfigFormTest extends TestCase
{
    use ModuleFixture;

    const APM_WARNING = 'APM is enabled, but its Project ID, API Key or Signature Key is empty. The method is not shown at checkout.';

    public function formLayoutCases()
    {
        return array(
            'SCN-plugin-method-credentials-001-1 Settings page after the update' => array(
                array(
                    array('PRESTA_PLUGIN_API_BASE_URL', 'PRESTA_PLUGIN_TEST_MODE', 'PRESTA_PLUGIN_DEBUG_MODE'),
                    array('PRESTA_PLUGIN_CARD_ENABLED', 'PRESTA_PLUGIN_CARD_TITLE', 'PRESTA_PLUGIN_CARD_DESCRIPTION', 'PRESTA_PLUGIN_PROJECT_ID', 'PRESTA_PLUGIN_API_KEY', 'PRESTA_PLUGIN_SIGNATURE_KEY'),
                    array('PRESTA_PLUGIN_APM_ENABLED', 'PRESTA_PLUGIN_APM_TITLE', 'PRESTA_PLUGIN_APM_DESCRIPTION', 'PRESTA_PLUGIN_APM_PROJECT_ID', 'PRESTA_PLUGIN_APM_API_KEY', 'PRESTA_PLUGIN_APM_SIGNATURE_KEY'),
                ),
            ),
        );
    }

    /**
     * @dataProvider formLayoutCases
     */
    public function testFormLayout(array $expectedInputs): void
    {
        $this->createModule(self::$general + self::$card)->getContent();

        $forms = HelperForm::$last;
        $this->assertCount(3, $forms);
        foreach ($expectedInputs as $index => $names) {
            $inputs = $forms[$index]['form']['input'];
            $this->assertSame($names, array_column($inputs, 'name'));
            if ($index > 0) {
                $this->assertSame(array('Project ID', 'API Key', 'Signature Key'), array_column(array_slice($inputs, 3), 'label'));
            }
        }
    }

    public function apmLabelCases()
    {
        return array(
            'SCN-plugin-method-credentials-001-2 Label of the APM section' => array('APM'),
        );
    }

    /**
     * @dataProvider apmLabelCases
     */
    public function testApmLabel(string $expectedText): void
    {
        $this->createModule(self::$general)->getContent();

        $legend = HelperForm::$last[2]['form']['legend']['title'];
        $this->assertStringContainsString($expectedText, $legend);
        $this->assertStringNotContainsString('Open Banking', $legend);
    }

    public function secretHtmlCases()
    {
        return array(
            'SCN-plugin-method-credentials-004-1 Stored secrets' => array(
                self::$general + self::$card + self::$apm,
                array('PRESTA_PLUGIN_API_KEY' => '******', 'PRESTA_PLUGIN_SIGNATURE_KEY' => '******', 'PRESTA_PLUGIN_APM_API_KEY' => '******', 'PRESTA_PLUGIN_APM_SIGNATURE_KEY' => '******'),
            ),
            'SCN-plugin-method-credentials-004-2 Empty secrets' => array(
                self::$general + self::$card + array('PRESTA_PLUGIN_APM_API_KEY' => '', 'PRESTA_PLUGIN_APM_SIGNATURE_KEY' => ''),
                array('PRESTA_PLUGIN_API_KEY' => '******', 'PRESTA_PLUGIN_SIGNATURE_KEY' => '******', 'PRESTA_PLUGIN_APM_API_KEY' => '', 'PRESTA_PLUGIN_APM_SIGNATURE_KEY' => ''),
            ),
        );
    }

    /**
     * @dataProvider secretHtmlCases
     */
    public function testSecretsAreNotInTheHtml(array $configuration, array $expectedValues): void
    {
        $html = $this->createModule($configuration)->getContent();

        foreach (array('card-api-key', 'card-sig-key', 'apm-api-key', 'apm-sig-key') as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
        foreach ($expectedValues as $name => $value) {
            $this->assertMatchesRegularExpression('/<input type="password"[^>]* name="' . $name . '"[^>]* value="' . preg_quote($value, '/') . '"/', $html);
        }
    }

    public function saveCases()
    {
        return array(
            'SCN-plugin-method-credentials-003-1 Save the APM method credentials' => array(
                self::$general + self::$card,
                array('PRESTA_PLUGIN_APM_PROJECT_ID' => '202', 'PRESTA_PLUGIN_APM_API_KEY' => 'apm-api-key', 'PRESTA_PLUGIN_APM_SIGNATURE_KEY' => 'apm-sig-key'),
                array('project_id' => 101, 'api_key' => 'card-api-key', 'signature_key' => 'card-sig-key'),
                array('project_id' => 202, 'api_key' => 'apm-api-key', 'signature_key' => 'apm-sig-key'),
            ),
            'SCN-plugin-method-credentials-003-2 Save the Card method credentials' => array(
                self::$general + self::$card + self::$apm,
                array('PRESTA_PLUGIN_PROJECT_ID' => '303', 'PRESTA_PLUGIN_API_KEY' => 'card-api-key-2', 'PRESTA_PLUGIN_SIGNATURE_KEY' => 'card-sig-key-2'),
                array('project_id' => 303, 'api_key' => 'card-api-key-2', 'signature_key' => 'card-sig-key-2'),
                array('project_id' => 202, 'api_key' => 'apm-api-key', 'signature_key' => 'apm-sig-key'),
            ),
            'SCN-plugin-method-credentials-005-1 Save with the mask' => array(
                self::$general + self::$card + self::$apm,
                array(),
                array('project_id' => 101, 'api_key' => 'card-api-key', 'signature_key' => 'card-sig-key'),
                array('project_id' => 202, 'api_key' => 'apm-api-key', 'signature_key' => 'apm-sig-key'),
            ),
            'SCN-plugin-method-credentials-005-2 Save with a new value' => array(
                self::$general + self::$card + self::$apm,
                array('PRESTA_PLUGIN_APM_SIGNATURE_KEY' => 'apm-sig-key-2'),
                array('project_id' => 101, 'api_key' => 'card-api-key', 'signature_key' => 'card-sig-key'),
                array('project_id' => 202, 'api_key' => 'apm-api-key', 'signature_key' => 'apm-sig-key-2'),
            ),
            'SCN-plugin-method-credentials-005-3 Save with an empty field' => array(
                self::$general + self::$card + self::$apm,
                array('PRESTA_PLUGIN_APM_SIGNATURE_KEY' => ''),
                array('project_id' => 101, 'api_key' => 'card-api-key', 'signature_key' => 'card-sig-key'),
                array('project_id' => 202, 'api_key' => 'apm-api-key', 'signature_key' => ''),
            ),
            'SCN-plugin-method-credentials-005-4 Save with whitespace around a value' => array(
                self::$general + self::$card + self::$apm,
                array('PRESTA_PLUGIN_APM_API_KEY' => '  apm-api-key  '),
                array('project_id' => 101, 'api_key' => 'card-api-key', 'signature_key' => 'card-sig-key'),
                array('project_id' => 202, 'api_key' => 'apm-api-key', 'signature_key' => 'apm-sig-key'),
            ),
        );
    }

    /**
     * @dataProvider saveCases
     */
    public function testSave(array $configuration, array $posted, array $expectedCard, array $expectedApm): void
    {
        $module = $this->createModule($configuration);
        $this->submit($configuration, $posted);

        $module->getContent();

        $this->assertSame($expectedCard, $this->storedCredentials('PRESTA_PLUGIN_'));
        $this->assertSame($expectedApm, $this->storedCredentials('PRESTA_PLUGIN_APM_'));
    }

    public function testNegativeApmProjectIdIsRejected(): void
    {
        $configuration = self::$general + self::$card + self::$apm;
        $module = $this->createModule($configuration);
        $this->submit($configuration, array('PRESTA_PLUGIN_APM_PROJECT_ID' => '-1', 'PRESTA_PLUGIN_APM_TITLE' => 'Changed'));

        $output = $module->getContent();

        $this->assertStringContainsString('alert-danger', $output);
        $this->assertSame('202', Configuration::get('PRESTA_PLUGIN_APM_PROJECT_ID'));
        $this->assertSame('Alternative payment methods', Configuration::get('PRESTA_PLUGIN_APM_TITLE'));
    }

    public function warningCases()
    {
        return array(
            'SCN-plugin-method-credentials-015-1 Save after the update with APM enabled' => array(
                self::$general + self::$card,
                array('PRESTA_PLUGIN_CARD_TITLE' => 'Bank card 2'),
                array(self::APM_WARNING),
            ),
            'SCN-plugin-method-credentials-015-2 Save with APM disabled' => array(
                self::$general + self::$card,
                array('PRESTA_PLUGIN_APM_ENABLED' => '0'),
                array(),
            ),
            'SCN-plugin-method-credentials-015-3 Save with both methods complete' => array(
                self::$general + self::$card + self::$apm,
                array(),
                array(),
            ),
        );
    }

    /**
     * @dataProvider warningCases
     */
    public function testWarning(array $configuration, array $posted, array $expectedWarnings): void
    {
        $module = $this->createModule($configuration);
        $this->submit($configuration, $posted);

        $output = $module->getContent();

        preg_match_all('/<div class="alert alert-warning">([^<]*)<\/div>/', $output, $matches);
        $this->assertSame($expectedWarnings, $matches[1]);
        $this->assertStringContainsString('alert-success', $output);
        if (isset($posted['PRESTA_PLUGIN_CARD_TITLE'])) {
            $this->assertSame($posted['PRESTA_PLUGIN_CARD_TITLE'], Configuration::get('PRESTA_PLUGIN_CARD_TITLE'));
        }
    }

    private function submit(array $configuration, array $posted)
    {
        $form = array('submitpresta_plugin' => '1');
        foreach (array('PRESTA_PLUGIN_CARD_ENABLED', 'PRESTA_PLUGIN_CARD_TITLE', 'PRESTA_PLUGIN_APM_ENABLED', 'PRESTA_PLUGIN_APM_TITLE', 'PRESTA_PLUGIN_API_BASE_URL', 'PRESTA_PLUGIN_PROJECT_ID', 'PRESTA_PLUGIN_APM_PROJECT_ID') as $key) {
            $form[$key] = isset($configuration[$key]) ? (string) $configuration[$key] : '';
        }
        foreach (array('PRESTA_PLUGIN_API_KEY', 'PRESTA_PLUGIN_SIGNATURE_KEY', 'PRESTA_PLUGIN_APM_API_KEY', 'PRESTA_PLUGIN_APM_SIGNATURE_KEY') as $key) {
            $form[$key] = empty($configuration[$key]) ? '' : '******';
        }
        TestState::$request = array_merge($form, $posted);
    }

    private function storedCredentials($prefix)
    {
        return array(
            'project_id' => (int) Configuration::get($prefix . 'PROJECT_ID'),
            'api_key' => (string) Configuration::get($prefix . 'API_KEY'),
            'signature_key' => (string) Configuration::get($prefix . 'SIGNATURE_KEY'),
        );
    }
}
