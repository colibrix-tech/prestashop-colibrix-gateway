<?php

if (!defined('_PS_VERSION_')) {
    define('_PS_VERSION_', '1.7.6.9');
}

if (!class_exists('PaymentModule', false)) {
    class PaymentModule
    {
        public $name;
        public $tab;
        public $version;
        public $author;
        public $need_instance;
        public $bootstrap;
        public $controllers;
        public $currencies;
        public $currencies_mode;
        public $ps_versions_compliancy;
        public $displayName;
        public $description;
        public $confirmUninstall;

        public function __construct()
        {
        }

        public function l($message, $specific = null)
        {
            return $message;
        }
    }
}
