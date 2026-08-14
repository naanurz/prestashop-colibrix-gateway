<?php
/**
 * Colibrix Gateway payment module for PrestaShop.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';

use PrestaShop\Module\ColibrixGateway\Api\ApiClient;
use PrestaShop\Module\ColibrixGateway\Payment\OrderManager;
use PrestaShop\Module\ColibrixGateway\Payment\PayloadFactory;
use PrestaShop\Module\ColibrixGateway\Persistence\PaymentRepository;
use PrestaShop\Module\ColibrixGateway\Security\TokenManager;

class Presta_Plugin extends PaymentModule
{
    const VERSION = '1.2.0';

    const METHOD_CARD = 'card';
    const METHOD_APM = 'apm';

    const REFUND_REASON_MAX_LENGTH = 255;
    const TABLE_PAYMENT = 'colibrix_gateway_payment';
    const TABLE_TOKEN = 'colibrix_gateway_token';
    const CHECKOUT_TOKEN_TTL = 900;
    const RETURN_TOKEN_TTL = 86400;
    const ERROR_MESSAGE_TOKEN_TTL = 300;
    const DEFAULT_API_BASE_URL = 'https://mapi.new.acq.mellifera.dev';

    const CONFIG_CARD_ENABLED = 'PRESTA_PLUGIN_CARD_ENABLED';
    const CONFIG_CARD_TITLE = 'PRESTA_PLUGIN_CARD_TITLE';
    const CONFIG_CARD_DESCRIPTION = 'PRESTA_PLUGIN_CARD_DESCRIPTION';
    const CONFIG_APM_ENABLED = 'PRESTA_PLUGIN_APM_ENABLED';
    const CONFIG_APM_TITLE = 'PRESTA_PLUGIN_APM_TITLE';
    const CONFIG_APM_DESCRIPTION = 'PRESTA_PLUGIN_APM_DESCRIPTION';
    const CONFIG_API_BASE_URL = 'PRESTA_PLUGIN_API_BASE_URL';
    const CONFIG_PROJECT_ID = 'PRESTA_PLUGIN_PROJECT_ID';
    const CONFIG_API_KEY = 'PRESTA_PLUGIN_API_KEY';
    const CONFIG_SIGNATURE_KEY = 'PRESTA_PLUGIN_SIGNATURE_KEY';
    const CONFIG_TEST_MODE = 'PRESTA_PLUGIN_TEST_MODE';
    const CONFIG_DEBUG_MODE = 'PRESTA_PLUGIN_DEBUG_MODE';
    const CONFIG_OS_PENDING = 'PRESTA_PLUGIN_OS_PENDING';
    const CONFIG_NOTIFY_BASE_URL = 'PRESTA_PLUGIN_NOTIFY_BASE_URL';

    /** @var ApiClient|null */
    private $apiClient;

    /** @var OrderManager|null */
    private $orderManager;

    /** @var PayloadFactory|null */
    private $payloadFactory;

    /** @var PaymentRepository|null */
    private $repository;

    /** @var TokenManager|null */
    private $tokenManager;

    public function __construct()
    {
        $this->name = 'presta_plugin';
        $this->tab = 'payments_gateways';
        $this->version = self::VERSION;
        $this->author = 'Colibrix Gateway';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->controllers = array('validation', 'return', 'notify');
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->ps_versions_compliancy = array(
            'min' => '1.7.6.0',
            'max' => _PS_VERSION_,
        );

        parent::__construct();

        $this->displayName = $this->l('Colibrix Gateway Payment');
        $this->description = $this->l('External payment methods for Colibrix Gateway: card and APM.');
        $this->confirmUninstall = $this->l('Are you sure you want to remove Colibrix Gateway settings and data?');
    }

    public function install()
    {
        return parent::install()
            && $this->registerModuleHooks()
            && $this->installDatabase()
            && $this->installConfiguration()
            && $this->installOrderState();
    }

    public function uninstall()
    {
        return $this->uninstallConfiguration()
            && $this->uninstallOrderState()
            && $this->uninstallDatabase()
            && parent::uninstall();
    }

    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submit' . $this->name)) {
            $errors = $this->postProcessConfiguration();

            if (empty($errors)) {
                $output .= $this->displayConfirmation($this->l('Settings updated.'));
            } else {
                foreach ($errors as $error) {
                    $output .= $this->displayError($error);
                }
            }
        }

        return $output . $this->renderForm();
    }

    public function registerModuleHooks()
    {
        foreach (array('paymentOptions', 'paymentReturn', 'actionProductCancel', 'actionOrderSlipAdd') as $hookName) {
            if ($this->isRegisteredInHook($hookName)) {
                continue;
            }

            if (!$this->registerHook($hookName)) {
                return false;
            }
        }

        return true;
    }

    public function hookPaymentOptions($params)
    {
        if (!$this->active || !$this->hasRequiredConfiguration()) {
            return array();
        }

        if (empty($params['cart']) || !Validate::isLoadedObject($params['cart'])) {
            return array();
        }

        if (!$this->checkCurrency($params['cart'])) {
            return array();
        }

        $options = array();

        if ($this->isMethodEnabled(self::METHOD_CARD)) {
            $option = $this->buildPaymentOption(self::METHOD_CARD, $params['cart']);
            if ($option) {
                $options[] = $option;
            }
        }

        if ($this->isMethodEnabled(self::METHOD_APM)) {
            $option = $this->buildPaymentOption(self::METHOD_APM, $params['cart']);
            if ($option) {
                $options[] = $option;
            }
        }

        return $options;
    }

    public function hookPaymentReturn($params)
    {
        if (empty($params['order']) || !Validate::isLoadedObject($params['order'])) {
            return '';
        }

        /** @var Order $order */
        $order = $params['order'];
        $payment = $this->getPaymentRecordByOrderId((int) $order->id);

        $this->context->smarty->assign(array(
            'presta_plugin_message' => $this->getPaymentReturnMessage($order),
            'presta_plugin_method_label' => $this->l('Payment method'),
            'presta_plugin_method_value' => isset($payment['payment_method']) ? $this->getMethodTitle($payment['payment_method']) : $this->displayName,
            'presta_plugin_tracking_label' => $this->l('Tracking ID'),
            'presta_plugin_tracking_value' => isset($payment['tracking_id']) ? $payment['tracking_id'] : '',
            'presta_plugin_uid_label' => $this->l('Payment UID'),
            'presta_plugin_uid_value' => isset($payment['payment_uid']) ? $payment['payment_uid'] : '',
            'presta_plugin_status_label' => $this->l('Gateway status'),
            'presta_plugin_status_value' => isset($payment['status']) ? $payment['status'] : '',
        ));

        return $this->fetch('module:' . $this->name . '/views/templates/hook/payment_return.tpl');
    }

    public function hookActionProductCancel($params)
    {
        $this->getOrderManager()->handleProductCancel((array) $params);
    }

    public function hookActionOrderSlipAdd($params)
    {
        $this->getOrderManager()->handleOrderSlipAdd((array) $params);
    }

    public function buildPaymentPayload(Cart $cart, Customer $customer, Currency $currency, $method, $trackingId)
    {
        return $this->getPayloadFactory()->buildPaymentPayload($cart, $customer, $currency, $method, $trackingId);
    }

    public function createGatewayPayment(array $payload, $method)
    {
        $path = $method === self::METHOD_CARD ? '/payment_page' : '/apm/payment';

        return $this->getGatewayApiClient()->post($path, $payload);
    }

    public function normalizeGatewayResponse(array $body, $method)
    {
        return $this->getPayloadFactory()->normalizeGatewayResponse($body, $method);
    }

    public function buildTrackingId(Cart $cart)
    {
        return $this->getPayloadFactory()->buildTrackingId($cart);
    }

    public function buildReturnUrl($cartId, $secureKey, $method, $result)
    {
        return $this->getTokenManager()->buildReturnUrl($cartId, $secureKey, $method, $result);
    }

    public function isValidReturnRequest($cartId, $secureKey, $method, $expires, $token)
    {
        return $this->getTokenManager()->isValidReturnRequest($cartId, $secureKey, $method, $expires, $token);
    }

    public function buildCheckoutRequestData($cartId, $secureKey, $method)
    {
        return $this->getTokenManager()->buildCheckoutRequestData($cartId, $secureKey, $method);
    }

    public function isValidCheckoutRequest($cartId, $secureKey, $method, $expires, $token, $nonce)
    {
        return $this->getTokenManager()->isValidCheckoutRequest($cartId, $secureKey, $method, $expires, $token, $nonce);
    }

    public function generateSignedToken($purpose, array $parts)
    {
        return $this->getTokenManager()->generateSignedToken($purpose, $parts);
    }

    public function buildSignedErrorMessageParams($message)
    {
        return $this->getTokenManager()->buildSignedErrorMessageParams($message);
    }

    public function isValidSignedErrorMessage($message, $expires, $token)
    {
        return $this->getTokenManager()->isValidSignedErrorMessage($message, $expires, $token);
    }

    public function getNotifyUrl()
    {
        return $this->rewriteGatewayPublicUrl(
            $this->context->link->getModuleLink($this->name, 'notify', array(), true)
        );
    }

    /**
     * Replace scheme+host on URLs sent to the gateway.
     *
     * CloudFront WAF blocks request bodies that contain localhost / private hosts.
     * Browser redirects inside PrestaShop stay on the shop domain; only payload
     * URLs (notify, success, fail, cancel) are rewritten.
     */
    public function rewriteGatewayPublicUrl($url)
    {
        $override = trim((string) Configuration::get(self::CONFIG_NOTIFY_BASE_URL));
        if ($override === '') {
            return (string) $url;
        }

        $rewritten = preg_replace('#^https?://[^/]+#', rtrim($override, '/'), (string) $url);

        return is_string($rewritten) ? $rewritten : (string) $url;
    }

    public function buildModuleLink($controller, array $params = array(), $ssl = true)
    {
        return $this->context->link->getModuleLink($this->name, (string) $controller, $params, (bool) $ssl);
    }

    public function getCurrentLanguageIsoCode()
    {
        if ($this->context->language && !empty($this->context->language->iso_code)) {
            return Tools::strtolower((string) $this->context->language->iso_code);
        }

        return 'en';
    }

    public function isModuleActive()
    {
        return (bool) $this->active;
    }

    public function getModuleTechnicalName()
    {
        return (string) $this->name;
    }

    public function savePaymentRecord(array $data)
    {
        return $this->getRepository()->save($data);
    }

    public function upgradeStorage()
    {
        return $this->installDatabase();
    }

    public function getPaymentRecordByOrderId($orderId)
    {
        return $this->getRepository()->findByOrderId((int) $orderId);
    }

    public function getPaymentRecordByUid($uid)
    {
        return $this->getRepository()->findByUid((string) $uid);
    }

    public function getPaymentRecordByTrackingId($trackingId)
    {
        return $this->getRepository()->findByTrackingId((string) $trackingId);
    }

    public function normalizeWebhookPayload(array $data)
    {
        return $this->getPayloadFactory()->normalizeWebhookPayload($data);
    }

    public function findOrderForWebhook(array $normalized)
    {
        return $this->getOrderManager()->findOrderForWebhook($normalized);
    }

    public function applyPaymentStatus(Order $order, array $data)
    {
        return $this->getOrderManager()->applyPaymentStatus($order, $data);
    }

    public function extractCartIdFromTrackingId($trackingId)
    {
        return $this->getPayloadFactory()->extractCartIdFromTrackingId($trackingId);
    }

    public function getMethodTitle($method)
    {
        if ($method === self::METHOD_CARD) {
            return (string) Configuration::get(self::CONFIG_CARD_TITLE);
        }

        if ($method === self::METHOD_APM) {
            return (string) Configuration::get(self::CONFIG_APM_TITLE);
        }

        return $this->displayName;
    }

    public function getMethodDescription($method)
    {
        if ($method === self::METHOD_CARD) {
            return (string) Configuration::get(self::CONFIG_CARD_DESCRIPTION);
        }

        if ($method === self::METHOD_APM) {
            return (string) Configuration::get(self::CONFIG_APM_DESCRIPTION);
        }

        return '';
    }

    public function isMethodEnabled($method)
    {
        if ($method === self::METHOD_CARD) {
            return (bool) Configuration::get(self::CONFIG_CARD_ENABLED);
        }

        if ($method === self::METHOD_APM) {
            return (bool) Configuration::get(self::CONFIG_APM_ENABLED);
        }

        return false;
    }

    public function hasRequiredConfiguration()
    {
        return $this->getProjectId() > 0
            && $this->getApiKey() !== ''
            && $this->getSignatureKey() !== ''
            && $this->getApiBaseUrl() !== '';
    }

    public function getApiBaseUrl()
    {
        $baseUrl = trim((string) Configuration::get(self::CONFIG_API_BASE_URL));

        if ($baseUrl === '') {
            return self::DEFAULT_API_BASE_URL;
        }

        return rtrim($baseUrl, '/');
    }

    public function getProjectId()
    {
        return (int) Configuration::get(self::CONFIG_PROJECT_ID);
    }

    public function getApiKey()
    {
        return trim((string) Configuration::get(self::CONFIG_API_KEY));
    }

    public function getSignatureKey()
    {
        return trim((string) Configuration::get(self::CONFIG_SIGNATURE_KEY));
    }

    public function isTestMode()
    {
        return (bool) Configuration::get(self::CONFIG_TEST_MODE);
    }

    public function isDebugMode()
    {
        return (bool) Configuration::get(self::CONFIG_DEBUG_MODE);
    }

    public function getPendingOrderStateId()
    {
        return (int) Configuration::get(self::CONFIG_OS_PENDING);
    }

    public function log($level, $message, array $context = array())
    {
        if ($level === 'debug' && !$this->isDebugMode()) {
            return;
        }

        $severity = $level === 'error' ? 3 : 1;
        $encodedContext = empty($context) ? '' : ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $cartId = isset($this->context->cart) && Validate::isLoadedObject($this->context->cart)
            ? (int) $this->context->cart->id
            : 0;

        PrestaShopLogger::addLog(
            '[' . $this->name . '][' . $level . '] ' . $message . $encodedContext,
            $severity,
            null,
            'Cart',
            $cartId
        );
    }

    public function buildReturnErrorMessage($result)
    {
        return $this->getOrderManager()->buildReturnErrorMessage($result);
    }

    public function getOrderByCartId($cartId)
    {
        return $this->getOrderManager()->getOrderByCartId($cartId);
    }

    public function loadOrder($orderId)
    {
        return $this->getOrderManager()->loadOrder($orderId);
    }

    public function checkCurrency($cart)
    {
        return $this->getOrderManager()->checkCurrency($cart);
    }

    public function normalizePaymentStatus($status)
    {
        return $this->getPayloadFactory()->normalizePaymentStatus($status);
    }

    public function sanitizePaymentPayloadForStorage(array $payload)
    {
        return $this->getPayloadFactory()->sanitizePaymentPayloadForStorage($payload);
    }

    public function sanitizeGatewayResponseForStorage(array $body)
    {
        return $this->getPayloadFactory()->sanitizeGatewayResponseForStorage($body);
    }

    public function sanitizeWebhookPayloadForStorage(array $payload)
    {
        return $this->getPayloadFactory()->sanitizeWebhookPayloadForStorage($payload);
    }

    public function encodeStorageJson(array $data)
    {
        return $this->getPayloadFactory()->encodeStorageJson($data);
    }

    public function createGatewayRefund(array $payment, $amountMinor, $reason = '')
    {
        return $this->getOrderManager()->createGatewayRefund($payment, $amountMinor, $reason);
    }

    public function getGatewayApiClient()
    {
        if ($this->apiClient === null) {
            $this->apiClient = new ApiClient(
                $this->getApiBaseUrl(),
                $this->getApiKey(),
                $this->getSignatureKey(),
                $this->isDebugMode(),
                array($this, 'log'),
                'ColibrixGatewayPrestaShop/' . self::VERSION
            );
        }

        return $this->apiClient;
    }

    public function toMinorUnitsAmount($amount, Currency $currency)
    {
        $precision = property_exists($currency, 'precision') ? (int) $currency->precision : 2;
        if ($precision < 0) {
            $precision = 2;
        }

        return (int) round((float) $amount * pow(10, $precision));
    }

    protected function buildPaymentOption($method, Cart $cart)
    {
        $description = $this->getMethodDescription($method);
        $assetName = $method === self::METHOD_CARD ? 'card.svg' : 'apm.svg';
        $logoPath = _PS_MODULE_DIR_ . $this->name . '/views/img/' . $assetName;
        $customer = new Customer((int) $cart->id_customer);

        if (!Validate::isLoadedObject($customer)) {
            return null;
        }

        $checkoutRequest = $this->buildCheckoutRequestData((int) $cart->id, (string) $customer->secure_key, $method);
        if (empty($checkoutRequest['token']) || empty($checkoutRequest['nonce']) || empty($checkoutRequest['expires'])) {
            $this->log('error', 'Payment option was hidden because checkout token storage is unavailable.', array(
                'method' => (string) $method,
                'cart_id' => (int) $cart->id,
            ));

            return null;
        }

        $this->context->smarty->assign(array(
            'presta_plugin_description' => $description,
        ));

        $option = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $option->setModuleName($this->name);
        $option->setCallToActionText($this->getMethodTitle($method));
        $option->setAction($this->context->link->getModuleLink($this->name, 'validation', array(), true));
        $option->setInputs(array(
            'method' => array(
                'name' => 'method',
                'type' => 'hidden',
                'value' => (string) $checkoutRequest['method'],
            ),
            'expires' => array(
                'name' => 'expires',
                'type' => 'hidden',
                'value' => (string) $checkoutRequest['expires'],
            ),
            'nonce' => array(
                'name' => 'nonce',
                'type' => 'hidden',
                'value' => (string) $checkoutRequest['nonce'],
            ),
            'token' => array(
                'name' => 'token',
                'type' => 'hidden',
                'value' => (string) $checkoutRequest['token'],
            ),
        ));
        $option->setAdditionalInformation($this->fetch('module:' . $this->name . '/views/templates/hook/payment_info.tpl'));

        if (file_exists($logoPath)) {
            $option->setLogo(Media::getMediaPath($logoPath));
        }

        return $option;
    }

    protected function getPaymentReturnMessage(Order $order)
    {
        return $this->getOrderManager()->getPaymentReturnMessage($order);
    }

    protected function installDatabase()
    {
        $paymentSql = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::TABLE_PAYMENT . '` (
            `id_colibrix_gateway_payment` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `order_id` INT UNSIGNED NOT NULL,
            `cart_id` INT UNSIGNED NOT NULL,
            `payment_method` VARCHAR(32) NOT NULL,
            `tracking_id` VARCHAR(191) DEFAULT NULL,
            `payment_uid` VARCHAR(191) DEFAULT NULL,
            `status` VARCHAR(64) DEFAULT NULL,
            `redirect_url` TEXT DEFAULT NULL,
            `payload_json` MEDIUMTEXT DEFAULT NULL,
            `response_json` MEDIUMTEXT DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id_colibrix_gateway_payment`),
            UNIQUE KEY `uniq_order_id` (`order_id`),
            KEY `idx_cart_id` (`cart_id`),
            KEY `idx_tracking_id` (`tracking_id`),
            KEY `idx_payment_uid` (`payment_uid`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4;';

        $tokenSql = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::TABLE_TOKEN . '` (
            `id_colibrix_gateway_token` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `purpose` VARCHAR(32) NOT NULL,
            `token_hash` CHAR(64) NOT NULL,
            `cart_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `expires_at` DATETIME NOT NULL,
            `consumed_at` DATETIME DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id_colibrix_gateway_token`),
            UNIQUE KEY `uniq_token_hash` (`token_hash`),
            KEY `idx_purpose_expires_at` (`purpose`, `expires_at`),
            KEY `idx_cart_id` (`cart_id`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4;';

        return Db::getInstance()->execute($paymentSql)
            && Db::getInstance()->execute($tokenSql);
    }

    protected function uninstallDatabase()
    {
        $tokenSql = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . self::TABLE_TOKEN . '`';
        $paymentSql = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . self::TABLE_PAYMENT . '`';

        return Db::getInstance()->execute($tokenSql)
            && Db::getInstance()->execute($paymentSql);
    }

    protected function installConfiguration()
    {
        return Configuration::updateValue(self::CONFIG_CARD_ENABLED, 1)
            && Configuration::updateValue(self::CONFIG_CARD_TITLE, 'Bank card')
            && Configuration::updateValue(self::CONFIG_CARD_DESCRIPTION, 'Visa, Mastercard and other cards supported by Colibrix Gateway.')
            && Configuration::updateValue(self::CONFIG_APM_ENABLED, 1)
            && Configuration::updateValue(self::CONFIG_APM_TITLE, 'Alternative payment methods')
            && Configuration::updateValue(self::CONFIG_APM_DESCRIPTION, 'Alternative payment methods via Colibrix Gateway.')
            && Configuration::updateValue(self::CONFIG_API_BASE_URL, self::DEFAULT_API_BASE_URL)
            && Configuration::updateValue(self::CONFIG_PROJECT_ID, '')
            && Configuration::updateValue(self::CONFIG_API_KEY, '')
            && Configuration::updateValue(self::CONFIG_SIGNATURE_KEY, '')
            && Configuration::updateValue(self::CONFIG_TEST_MODE, 0)
            && Configuration::updateValue(self::CONFIG_DEBUG_MODE, 0)
            && Configuration::updateValue(self::CONFIG_NOTIFY_BASE_URL, '');
    }

    protected function uninstallConfiguration()
    {
        return Configuration::deleteByName(self::CONFIG_CARD_ENABLED)
            && Configuration::deleteByName(self::CONFIG_CARD_TITLE)
            && Configuration::deleteByName(self::CONFIG_CARD_DESCRIPTION)
            && Configuration::deleteByName(self::CONFIG_APM_ENABLED)
            && Configuration::deleteByName(self::CONFIG_APM_TITLE)
            && Configuration::deleteByName(self::CONFIG_APM_DESCRIPTION)
            && Configuration::deleteByName(self::CONFIG_API_BASE_URL)
            && Configuration::deleteByName(self::CONFIG_PROJECT_ID)
            && Configuration::deleteByName(self::CONFIG_API_KEY)
            && Configuration::deleteByName(self::CONFIG_SIGNATURE_KEY)
            && Configuration::deleteByName(self::CONFIG_TEST_MODE)
            && Configuration::deleteByName(self::CONFIG_DEBUG_MODE)
            && Configuration::deleteByName(self::CONFIG_NOTIFY_BASE_URL);
    }

    protected function installOrderState()
    {
        $existingStateId = (int) Configuration::get(self::CONFIG_OS_PENDING);
        if ($existingStateId > 0) {
            return true;
        }

        $orderState = new OrderState();
        foreach (Language::getLanguages(false) as $language) {
            $orderState->name[(int) $language['id_lang']] = 'Awaiting Colibrix payment';
        }

        $orderState->send_email = false;
        $orderState->color = '#4169e1';
        $orderState->hidden = false;
        $orderState->delivery = false;
        $orderState->paid = false;
        $orderState->module_name = $this->name;

        if (!$orderState->add()) {
            return false;
        }

        return Configuration::updateValue(self::CONFIG_OS_PENDING, (int) $orderState->id);
    }

    protected function uninstallOrderState()
    {
        $stateId = (int) Configuration::get(self::CONFIG_OS_PENDING);
        if ($stateId > 0) {
            $orderState = new OrderState($stateId);
            if (Validate::isLoadedObject($orderState)) {
                $orderState->delete();
            }
        }

        return Configuration::deleteByName(self::CONFIG_OS_PENDING);
    }

    protected function postProcessConfiguration()
    {
        $errors = array();

        $projectId = (int) Tools::getValue(self::CONFIG_PROJECT_ID);
        $apiBaseUrl = trim((string) Tools::getValue(self::CONFIG_API_BASE_URL));
        $publicBaseUrl = rtrim(trim((string) Tools::getValue(self::CONFIG_NOTIFY_BASE_URL)), '/');

        if ($projectId < 0) {
            $errors[] = $this->l('Project ID must be a positive number.');
        }

        if ($apiBaseUrl !== '' && !Validate::isUrl($apiBaseUrl)) {
            $errors[] = $this->l('API Base URL must be a valid URL.');
        }

        if ($publicBaseUrl !== '' && !Validate::isUrl($publicBaseUrl)) {
            $errors[] = $this->l('Public base URL must be a valid URL.');
        } elseif ($publicBaseUrl !== '' && preg_match('/^https?:\/\/(localhost|127\.0\.0\.1|\[::1\])(:|\/|$)/i', $publicBaseUrl)) {
            $errors[] = $this->l('Public base URL cannot be localhost. Use a tunnel host such as https://xxxx.ngrok-free.app');
        }

        if (!empty($errors)) {
            return $errors;
        }

        Configuration::updateValue(self::CONFIG_CARD_ENABLED, (int) Tools::getValue(self::CONFIG_CARD_ENABLED));
        Configuration::updateValue(self::CONFIG_CARD_TITLE, trim((string) Tools::getValue(self::CONFIG_CARD_TITLE)));
        Configuration::updateValue(self::CONFIG_CARD_DESCRIPTION, trim((string) Tools::getValue(self::CONFIG_CARD_DESCRIPTION)));
        Configuration::updateValue(self::CONFIG_APM_ENABLED, (int) Tools::getValue(self::CONFIG_APM_ENABLED));
        Configuration::updateValue(self::CONFIG_APM_TITLE, trim((string) Tools::getValue(self::CONFIG_APM_TITLE)));
        Configuration::updateValue(self::CONFIG_APM_DESCRIPTION, trim((string) Tools::getValue(self::CONFIG_APM_DESCRIPTION)));
        Configuration::updateValue(self::CONFIG_API_BASE_URL, $apiBaseUrl);
        Configuration::updateValue(self::CONFIG_PROJECT_ID, $projectId);
        $this->updateSecretConfiguration(self::CONFIG_API_KEY, Tools::getValue(self::CONFIG_API_KEY));
        $this->updateSecretConfiguration(self::CONFIG_SIGNATURE_KEY, Tools::getValue(self::CONFIG_SIGNATURE_KEY));
        Configuration::updateValue(self::CONFIG_TEST_MODE, (int) Tools::getValue(self::CONFIG_TEST_MODE));
        Configuration::updateValue(self::CONFIG_DEBUG_MODE, (int) Tools::getValue(self::CONFIG_DEBUG_MODE));
        Configuration::updateValue(self::CONFIG_NOTIFY_BASE_URL, $publicBaseUrl);

        $this->apiClient = null;
        $this->payloadFactory = null;
        $this->tokenManager = null;

        return $errors;
    }

    protected function renderForm()
    {
        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submit' . $this->name;
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = array(
            'fields_value' => $this->getConfigFormValues(),
        );

        return $helper->generateForm(array(
            array(
                'form' => array(
                    'legend' => array(
                        'title' => $this->l('Colibrix Gateway settings'),
                        'icon' => 'icon-cogs',
                    ),
                    'input' => array(
                        array(
                            'type' => 'switch',
                            'label' => $this->l('Enable card payment'),
                            'name' => self::CONFIG_CARD_ENABLED,
                            'is_bool' => true,
                            'values' => $this->getBooleanChoices(),
                        ),
                        array(
                            'type' => 'text',
                            'label' => $this->l('Card title'),
                            'name' => self::CONFIG_CARD_TITLE,
                        ),
                        array(
                            'type' => 'textarea',
                            'label' => $this->l('Card description'),
                            'name' => self::CONFIG_CARD_DESCRIPTION,
                            'autoload_rte' => false,
                        ),
                        array(
                            'type' => 'switch',
                            'label' => $this->l('Enable APM'),
                            'name' => self::CONFIG_APM_ENABLED,
                            'is_bool' => true,
                            'values' => $this->getBooleanChoices(),
                        ),
                        array(
                            'type' => 'text',
                            'label' => $this->l('APM title'),
                            'name' => self::CONFIG_APM_TITLE,
                        ),
                        array(
                            'type' => 'textarea',
                            'label' => $this->l('APM description'),
                            'name' => self::CONFIG_APM_DESCRIPTION,
                            'autoload_rte' => false,
                        ),
                        array(
                            'type' => 'text',
                            'label' => $this->l('API Base URL'),
                            'name' => self::CONFIG_API_BASE_URL,
                            'desc' => $this->l('Example: https://mapi.example.com'),
                        ),
                        array(
                            'type' => 'text',
                            'label' => $this->l('Public base URL'),
                            'name' => self::CONFIG_NOTIFY_BASE_URL,
                            'desc' => $this->l('Replaces localhost in notify/return URLs sent to the gateway. Example: https://xxxx.ngrok-free.app. Leave empty on a public shop.'),
                        ),
                        array(
                            'type' => 'text',
                            'label' => $this->l('Project ID'),
                            'name' => self::CONFIG_PROJECT_ID,
                        ),
                        array(
                            'type' => 'password',
                            'label' => $this->l('API Key'),
                            'name' => self::CONFIG_API_KEY,
                            'autocomplete' => false,
                            'desc' => $this->getSecretFieldDescription(self::CONFIG_API_KEY),
                        ),
                        array(
                            'type' => 'password',
                            'label' => $this->l('Signature Key'),
                            'name' => self::CONFIG_SIGNATURE_KEY,
                            'autocomplete' => false,
                            'desc' => $this->getSecretFieldDescription(self::CONFIG_SIGNATURE_KEY),
                        ),
                        array(
                            'type' => 'switch',
                            'label' => $this->l('Test mode'),
                            'name' => self::CONFIG_TEST_MODE,
                            'is_bool' => true,
                            'values' => $this->getBooleanChoices(),
                        ),
                        array(
                            'type' => 'switch',
                            'label' => $this->l('Debug logging'),
                            'name' => self::CONFIG_DEBUG_MODE,
                            'is_bool' => true,
                            'values' => $this->getBooleanChoices(),
                        ),
                    ),
                    'submit' => array(
                        'title' => $this->l('Save'),
                    ),
                ),
            ),
        ));
    }

    protected function getConfigFormValues()
    {
        return array(
            self::CONFIG_CARD_ENABLED => (int) Configuration::get(self::CONFIG_CARD_ENABLED),
            self::CONFIG_CARD_TITLE => (string) Configuration::get(self::CONFIG_CARD_TITLE),
            self::CONFIG_CARD_DESCRIPTION => (string) Configuration::get(self::CONFIG_CARD_DESCRIPTION),
            self::CONFIG_APM_ENABLED => (int) Configuration::get(self::CONFIG_APM_ENABLED),
            self::CONFIG_APM_TITLE => (string) Configuration::get(self::CONFIG_APM_TITLE),
            self::CONFIG_APM_DESCRIPTION => (string) Configuration::get(self::CONFIG_APM_DESCRIPTION),
            self::CONFIG_API_BASE_URL => (string) Configuration::get(self::CONFIG_API_BASE_URL),
            self::CONFIG_PROJECT_ID => (string) Configuration::get(self::CONFIG_PROJECT_ID),
            self::CONFIG_API_KEY => '',
            self::CONFIG_SIGNATURE_KEY => '',
            self::CONFIG_TEST_MODE => (int) Configuration::get(self::CONFIG_TEST_MODE),
            self::CONFIG_DEBUG_MODE => (int) Configuration::get(self::CONFIG_DEBUG_MODE),
            self::CONFIG_NOTIFY_BASE_URL => (string) Configuration::get(self::CONFIG_NOTIFY_BASE_URL),
        );
    }

    protected function updateSecretConfiguration($name, $value)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return;
        }

        Configuration::updateValue($name, $value);
    }

    protected function getSecretFieldDescription($name)
    {
        if (trim((string) Configuration::get($name)) === '') {
            return $this->l('Required. The value is hidden after save.');
        }

        return $this->l('A key is already saved. Leave empty to keep it, or enter a new value to replace it.');
    }

    protected function getBooleanChoices()
    {
        return array(
            array(
                'id' => 'active_on',
                'value' => 1,
                'label' => $this->l('Yes'),
            ),
            array(
                'id' => 'active_off',
                'value' => 0,
                'label' => $this->l('No'),
            ),
        );
    }

    protected function getRepository()
    {
        if ($this->repository === null) {
            $this->repository = new PaymentRepository(self::TABLE_PAYMENT);
        }

        return $this->repository;
    }

    protected function getOrderManager()
    {
        if ($this->orderManager === null) {
            $this->orderManager = new OrderManager($this);
        }

        return $this->orderManager;
    }

    protected function getPayloadFactory()
    {
        if ($this->payloadFactory === null) {
            $this->payloadFactory = new PayloadFactory($this);
        }

        return $this->payloadFactory;
    }

    protected function getTokenManager()
    {
        if ($this->tokenManager === null) {
            $this->tokenManager = new TokenManager($this);
        }

        return $this->tokenManager;
    }
}
