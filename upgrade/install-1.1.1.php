<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_1($module)
{
    if (!$module instanceof Presta_Plugin) {
        return false;
    }

    return $module->registerModuleHooks()
        && $module->upgradeStorage();
}
