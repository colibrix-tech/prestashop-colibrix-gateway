<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_2_0($module)
{
    if (!$module instanceof Presta_Plugin) {
        return false;
    }

    return $module->upgradeStorage();
}
