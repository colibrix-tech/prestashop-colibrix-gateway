<?php

require_once __DIR__ . '/bootstrap.php';

$root = dirname(__DIR__);
$failures = array();
$assertions = 0;

$check = function ($condition, $message) use (&$failures, &$assertions) {
    ++$assertions;

    if (!$condition) {
        $failures[] = $message;
    }
};

$entryPoint = $root . '/presta_plugin.php';
$composerFile = $root . '/composer.json';
$autoloadFile = $root . '/vendor/autoload.php';
$configFile = $root . '/config.xml';

$check(is_file($entryPoint), 'The runtime entry point must be presta_plugin.php.');
$check(!is_file($root . '/colibrixgateway.php'), 'The renamed entry point must not be shipped.');
$check(is_file($composerFile), 'composer.json must define the module package and PSR-4 autoloading.');
$check(is_file($autoloadFile), 'vendor/autoload.php must be generated before running module tests.');
$check(is_file($configFile), 'config.xml must be version-controlled module metadata.');
$check(is_file($root . '/logo.png'), 'A root logo.png must be present for the Module Manager.');

if (is_file($autoloadFile)) {
    require_once $autoloadFile;
}

if (is_file($entryPoint)) {
    require_once $entryPoint;
}

$check(class_exists('Presta_Plugin', false), 'The main module class must remain Presta_Plugin.');

if (class_exists('Presta_Plugin', false)) {
    $module = new Presta_Plugin();
    $check($module->name === 'presta_plugin', 'The module technical name must remain presta_plugin.');
    $check($module->version === '1.2.0', 'The compatible module version must be 1.2.0.');
    $check($module->controllers === array('validation', 'return', 'notify'), 'All three front controllers must be declared.');
    $check($module->ps_versions_compliancy['min'] === '1.7.6.0', 'The PrestaShop compatibility floor must remain 1.7.6.0.');
}

$entryPointSource = is_file($entryPoint) ? (string) file_get_contents($entryPoint) : '';
$check(
    strpos($entryPointSource, "const CONFIG_API_KEY = 'PRESTA_PLUGIN_API_KEY';") !== false,
    'The existing PRESTA_PLUGIN configuration keys must be retained.'
);
$check(
    strpos($entryPointSource, 'COLIBRIX_GATEWAY_') === false,
    'A compatible release must not replace customer configuration keys.'
);

$serviceClasses = array(
    'PrestaShop\\Module\\ColibrixGateway\\Api\\ApiClient',
    'PrestaShop\\Module\\ColibrixGateway\\Payment\\OrderManager',
    'PrestaShop\\Module\\ColibrixGateway\\Payment\\PayloadFactory',
    'PrestaShop\\Module\\ColibrixGateway\\Persistence\\PaymentRepository',
    'PrestaShop\\Module\\ColibrixGateway\\Security\\TokenManager',
);

foreach ($serviceClasses as $serviceClass) {
    $check(class_exists($serviceClass), 'Composer must autoload ' . $serviceClass . '.');
}

if (is_file($composerFile)) {
    $composer = json_decode((string) file_get_contents($composerFile), true);
    $check(is_array($composer), 'composer.json must contain valid JSON.');

    if (is_array($composer)) {
        $check(
            isset($composer['type']) && $composer['type'] === 'prestashop-module',
            'The Composer package type must be prestashop-module.'
        );
        $check(
            isset($composer['autoload']['psr-4']['PrestaShop\\Module\\ColibrixGateway\\'])
                && $composer['autoload']['psr-4']['PrestaShop\\Module\\ColibrixGateway\\'] === 'src/',
            'composer.json must map the module namespace to src/.'
        );
        $check(
            isset($composer['config']['prepend-autoloader'])
                && $composer['config']['prepend-autoloader'] === false,
            'Composer must not prepend the module autoloader ahead of PrestaShop.'
        );
    }
}

if (is_file($configFile)) {
    $config = simplexml_load_file($configFile);
    $check($config !== false, 'config.xml must be valid XML.');

    if ($config !== false) {
        $check((string) $config->name === 'presta_plugin', 'config.xml must retain the presta_plugin technical name.');
        $check((string) $config->version === '1.2.0', 'config.xml must match the main module version.');
    }
}

$controllerFiles = array(
    'notify' => 'Presta_PluginNotifyModuleFrontController',
    'return' => 'Presta_PluginReturnModuleFrontController',
    'validation' => 'Presta_PluginValidationModuleFrontController',
);

foreach ($controllerFiles as $controller => $expectedClass) {
    $path = $root . '/controllers/front/' . $controller . '.php';
    $source = is_file($path) ? (string) file_get_contents($path) : '';
    $check(
        strpos($source, 'class ' . $expectedClass . ' ') !== false,
        $controller . ' controller must use the legacy Presta_Plugin class prefix.'
    );
}

$upgradeScript = $root . '/upgrade/install-1.2.0.php';
$check(is_file($upgradeScript), 'The 1.2.0 upgrade hook must be packaged for in-place upgrades.');
$upgradeSource = is_file($upgradeScript) ? (string) file_get_contents($upgradeScript) : '';
$check(
    strpos($upgradeSource, 'function upgrade_module_1_2_0') !== false,
    'The upgrade hook must expose PrestaShop’s 1.2.0 upgrade function.'
);

if ($failures) {
    fwrite(STDERR, "FAILED (" . count($failures) . '/' . $assertions . " assertions)\n");
    foreach ($failures as $failure) {
        fwrite(STDERR, ' - ' . $failure . "\n");
    }
    exit(1);
}

fwrite(STDOUT, 'OK (' . $assertions . " assertions)\n");
