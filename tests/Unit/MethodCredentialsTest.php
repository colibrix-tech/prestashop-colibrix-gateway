<?php

use PHPUnit\Framework\TestCase;

final class MethodCredentialsTest extends TestCase
{
    use ModuleFixture;

    public function credentialCases()
    {
        $empty = array('project_id' => 0, 'api_key' => '', 'signature_key' => '');

        return array(
            'SCN-plugin-method-credentials-002-1 Update of a configured shop' => array(
                self::$general + self::$card,
                array('project_id' => 101, 'api_key' => 'card-api-key', 'signature_key' => 'card-sig-key'),
                $empty,
            ),
            'SCN-plugin-method-credentials-002-2 Update of a shop without credentials' => array(
                self::$general,
                $empty,
                $empty,
            ),
            'Values with whitespace are trimmed' => array(
                self::$general + self::$card + array(
                    'PRESTA_PLUGIN_APM_PROJECT_ID' => ' 202 ',
                    'PRESTA_PLUGIN_APM_API_KEY' => '  apm-api-key  ',
                    'PRESTA_PLUGIN_APM_SIGNATURE_KEY' => "apm-sig-key\n",
                ),
                array('project_id' => 101, 'api_key' => 'card-api-key', 'signature_key' => 'card-sig-key'),
                array('project_id' => 202, 'api_key' => 'apm-api-key', 'signature_key' => 'apm-sig-key'),
            ),
        );
    }

    /**
     * @dataProvider credentialCases
     */
    public function testMethodCredentials(array $configuration, array $expectedCard, array $expectedApm): void
    {
        $module = $this->createModule($configuration);

        $this->assertSame($expectedCard, $module->getMethodCredentials('card'));
        $this->assertSame($expectedApm, $module->getMethodCredentials('apm'));
    }

    public function noCopyCases()
    {
        return array(
            'SCN-plugin-method-credentials-002-3 No copy into the APM fields' => array(self::$general + self::$card),
        );
    }

    /**
     * @dataProvider noCopyCases
     */
    public function testNoCopyIntoTheApmFields(array $configuration): void
    {
        $module = $this->createModule($configuration);

        $apm = $module->getMethodCredentials('apm');

        $this->assertNotContains('card-api-key', $apm);
        $this->assertNotContains('card-sig-key', $apm);
        $this->assertNotSame(101, $apm['project_id']);
        $this->assertFalse($module->hasMethodCredentials('apm'));
        $this->assertTrue($module->hasMethodCredentials('card'));
    }

    public function testUnknownMethodHasNoCredentials(): void
    {
        $module = $this->createModule(self::$general + self::$card + self::$apm);

        $this->assertSame(array('project_id' => 0, 'api_key' => '', 'signature_key' => ''), $module->getMethodCredentials('paypal'));
        $this->assertFalse($module->hasMethodCredentials('paypal'));
    }
}
