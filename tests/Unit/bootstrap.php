<?php

namespace PrestaShop\PrestaShop\Core\Payment {
    class PaymentOption
    {
        public $data = array();

        public function __call($name, array $arguments)
        {
            $this->data[$name] = isset($arguments[0]) ? $arguments[0] : null;

            return $this;
        }
    }
}

namespace {
    define('_PS_VERSION_', '1.7.6.9');
    define('_DB_PREFIX_', 'ps_');
    define('_PS_MODULE_DIR_', dirname(__DIR__, 2) . '/');

    function pSQL($value)
    {
        return addslashes((string) $value);
    }

    function bqSQL($value)
    {
        return str_replace('`', '', (string) $value);
    }

    class RedirectException extends \RuntimeException
    {
    }

    final class TestState
    {
        public static $configuration = array();
        public static $request = array();
        public static $orders = array();
        public static $orderStates = array();
        public static $orderSlips = array();
        public static $orderHistory = array();
        public static $dbValues = array();
        public static $dbInserts = array();
        public static $dbAffectedRows = 1;

        public static function reset()
        {
            self::$configuration = array();
            self::$request = array();
            self::$orders = array();
            self::$orderStates = array();
            self::$orderSlips = array();
            self::$orderHistory = array();
            self::$dbValues = array();
            self::$dbInserts = array();
            self::$dbAffectedRows = 1;
        }
    }

    class Configuration
    {
        public static function get($key, $idLang = null, $idShopGroup = null, $idShop = null, $default = false)
        {
            return array_key_exists($key, TestState::$configuration) ? TestState::$configuration[$key] : $default;
        }

        public static function updateValue($key, $value)
        {
            TestState::$configuration[$key] = $value;

            return true;
        }

        public static function deleteByName($key)
        {
            unset(TestState::$configuration[$key]);

            return true;
        }
    }

    class Tools
    {
        public static function getValue($key, $default = false)
        {
            return array_key_exists($key, TestState::$request) ? TestState::$request[$key] : $default;
        }

        public static function isSubmit($key)
        {
            return array_key_exists($key, TestState::$request);
        }

        public static function redirect($url)
        {
            throw new RedirectException((string) $url);
        }

        public static function substr($value, $start, $length = null)
        {
            return $length === null ? substr((string) $value, $start) : substr((string) $value, $start, $length);
        }

        public static function strtolower($value)
        {
            return strtolower((string) $value);
        }

        public static function strtoupper($value)
        {
            return strtoupper((string) $value);
        }

        public static function getAdminTokenLite($tab)
        {
            return 'admin-token';
        }
    }

    class Validate
    {
        public static function isLoadedObject($object)
        {
            return is_object($object) && !empty($object->id);
        }

        public static function isUrl($url)
        {
            return filter_var($url, FILTER_VALIDATE_URL) !== false;
        }

        public static function isUnsignedInt($value)
        {
            return (string) (int) $value === (string) $value && (int) $value >= 0;
        }
    }

    class Db
    {
        private static $instance;

        public static function getInstance()
        {
            if (self::$instance === null) {
                self::$instance = new self();
            }

            return self::$instance;
        }

        public function insert($table, array $data)
        {
            TestState::$dbInserts[] = array($table, $data);

            return true;
        }

        public function update($table, array $data, $where = '')
        {
            return true;
        }

        public function execute($sql)
        {
            return true;
        }

        public function Affected_Rows()
        {
            return TestState::$dbAffectedRows;
        }

        public function getValue($sql)
        {
            foreach (TestState::$dbValues as $pattern => $value) {
                if (strpos($sql, $pattern) !== false) {
                    return $value;
                }
            }

            return false;
        }

        public function executeS($sql)
        {
            return array();
        }

        public function getRow($sql)
        {
            return false;
        }
    }

    class Link
    {
        public function getModuleLink($module, $controller, array $params = array(), $ssl = null)
        {
            return 'https://shop.example/module/' . $module . '/' . $controller . ($params ? '?' . http_build_query($params) : '');
        }

        public function getPageLink($controller, $ssl = null, $idLang = null, $request = null)
        {
            return 'https://shop.example/' . $controller . ($request ? '?' . http_build_query($request) : '');
        }
    }

    class Smarty
    {
        public $assigned = array();

        public function assign($values)
        {
            $this->assigned = array_merge($this->assigned, (array) $values);
        }
    }

    class Context
    {
        public $link;
        public $smarty;
        public $language;
        public $cart;
        public $currency;

        public function __construct()
        {
            $this->link = new Link();
            $this->smarty = new Smarty();
        }
    }

    class PaymentModule
    {
        public $id = 7;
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
        public $active = true;
        public $table = 'module';
        public $identifier = 'id_module';
        public $currentOrder;
        public $context;

        public function __construct()
        {
            $this->context = new Context();
        }

        public function l($message, $specific = null)
        {
            return $message;
        }

        public function displayConfirmation($message)
        {
            return '<div class="alert alert-success">' . $message . '</div>';
        }

        public function displayWarning($message)
        {
            return '<div class="alert alert-warning">' . $message . '</div>';
        }

        public function displayError($message)
        {
            return '<div class="alert alert-danger">' . $message . '</div>';
        }

        public function fetch($template)
        {
            return '';
        }

        public function getCurrency($currencyId)
        {
            return array(array('id_currency' => (int) $currencyId));
        }
    }

    class ModuleFrontController
    {
        public $module;
        public $context;
        public $template;

        public function __construct()
        {
            $this->context = new Context();
        }

        public function initContent()
        {
        }

        public function setTemplate($template)
        {
            $this->template = $template;
        }
    }

    class AdminController
    {
        public static $currentIndex = 'index.php?controller=AdminModules';
    }

    class HelperForm
    {
        public static $last;

        public $show_toolbar;
        public $table;
        public $module;
        public $default_form_language;
        public $allow_employee_form_lang;
        public $identifier;
        public $submit_action;
        public $currentIndex;
        public $token;
        public $tpl_vars = array();

        public function generateForm(array $forms)
        {
            self::$last = $forms;
            $values = isset($this->tpl_vars['fields_value']) ? $this->tpl_vars['fields_value'] : array();
            $html = '';

            foreach ($forms as $form) {
                $html .= '<fieldset><legend>' . $form['form']['legend']['title'] . '</legend>';
                foreach ($form['form']['input'] as $input) {
                    $html .= '<label>' . $input['label'] . '</label>';
                    if ($input['type'] === 'html') {
                        $html .= $input['html_content'];
                        continue;
                    }
                    $value = $input['type'] === 'password' ? '' : (isset($values[$input['name']]) ? $values[$input['name']] : '');
                    $html .= '<input type="' . $input['type'] . '" name="' . $input['name'] . '" value="' . htmlspecialchars((string) $value) . '">';
                }
                $html .= '</fieldset>';
            }

            return $html;
        }
    }

    class Customer
    {
        public $id;
        public $secure_key = 'secure-key';
        public $email = 'shopper@example.com';

        public function __construct($id = null)
        {
            $this->id = $id;
        }
    }

    class Cart
    {
        const BOTH = 3;

        public $id;
        public $id_customer = 5;
        public $id_currency = 1;
        public $id_address_delivery = 0;
        public $id_address_invoice = 0;

        public function __construct($id = null)
        {
            $this->id = $id;
        }

        public function getOrderTotal($withTaxes = true, $type = self::BOTH)
        {
            return 25.00;
        }
    }

    class Currency
    {
        public $id;
        public $iso_code = 'EUR';
        public $precision = 2;

        public function __construct($id = null)
        {
            $this->id = $id;
        }
    }

    class Address
    {
        public $id;
        public $firstname = '';
        public $lastname = '';
        public $city = '';
        public $postcode = '';
        public $address1 = '';
        public $address2 = '';
        public $phone = '';
        public $phone_mobile = '';
        public $id_country = 0;
        public $id_state = 0;

        public function __construct($id = null)
        {
            $this->id = $id;
        }
    }

    class Order
    {
        public $id;
        public $id_cart;
        public $id_currency = 1;
        public $current_state = 0;
        public $module = 'presta_plugin';
        public $reference = 'REF';

        public function __construct($id = null)
        {
            if ($id !== null && isset(TestState::$orders[(int) $id])) {
                foreach (TestState::$orders[(int) $id] as $field => $value) {
                    $this->$field = $value;
                }
                $this->id = (int) $id;
            }
        }

        public static function getIdByCartId($cartId)
        {
            foreach (TestState::$orders as $id => $row) {
                if ((int) $row['id_cart'] === (int) $cartId) {
                    return $id;
                }
            }

            return false;
        }

        public function getOrderDetailList()
        {
            return array();
        }
    }

    class OrderState
    {
        public $id;
        public $paid = false;

        public function __construct($id = null)
        {
            if ($id !== null && isset(TestState::$orderStates[(int) $id])) {
                $this->id = (int) $id;
                $this->paid = TestState::$orderStates[(int) $id];
            }
        }
    }

    class OrderHistory
    {
        public $id_order;

        public function changeIdOrderState($stateId, $order, $useExistingPayment = false)
        {
            TestState::$orderHistory[] = array((int) $order->id, (int) $stateId);
            TestState::$orders[(int) $order->id]['current_state'] = (int) $stateId;
            $order->current_state = (int) $stateId;
        }

        public function addWithemail($autoDate = true)
        {
            return true;
        }
    }

    class OrderSlip
    {
        public $id;
        public $id_order;
        public $total_products_tax_incl = 0;
        public $total_shipping_tax_incl = 0;

        public function __construct($id = null)
        {
            if ($id !== null && isset(TestState::$orderSlips[(int) $id])) {
                foreach (TestState::$orderSlips[(int) $id] as $field => $value) {
                    $this->$field = $value;
                }
                $this->id = (int) $id;
            }
        }
    }

    class PrestaShopLogger
    {
        public static function addLog($message, $severity = 1, $errorCode = null, $objectType = null, $objectId = null, $allowDuplicate = false)
        {
            return true;
        }
    }

    class Module
    {
        public static function getPaymentModules()
        {
            return array(array('name' => 'presta_plugin'));
        }
    }

    class Media
    {
        public static function getMediaPath($path)
        {
            return (string) $path;
        }
    }

    require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
    require_once dirname(__DIR__, 2) . '/presta_plugin.php';
    require_once __DIR__ . '/TestPlugin.php';
    require_once __DIR__ . '/ModuleFixture.php';
}
