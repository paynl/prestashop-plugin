<?php

/**
 * @phpcs:disable Squiz.Commenting.FunctionComment.TypeHintMissing
 */

if (!class_exists('\Paynl\Paymentmethods')) {
    $autoload_location = __DIR__ . '/vendor/autoload.php';
    if (file_exists($autoload_location)) {
        require_once $autoload_location;
    }
}

use PayNL\Sdk\Model\Request\OrderCaptureRequest;
use PayNL\Sdk\Model\Request\TransactionRefundRequest;
use PayNL\Sdk\Model\Product as PayProduct;
use PayNL\Sdk\Util\ExchangeResponse;
use PaynlPaymentMethods\PrestaShop\PayHelper;
use PaynlPaymentMethods\PrestaShop\Helpers\FormHelper;
use PaynlPaymentMethods\PrestaShop\Model\PayConnection;
use PaynlPaymentMethods\PrestaShop\Helpers\PaymentMethodsHelper;
use PaynlPaymentMethods\PrestaShop\Helpers\ProcessingHelper;
use PaynlPaymentMethods\PrestaShop\Helpers\AddressHelper;
use PaynlPaymentMethods\PrestaShop\Helpers\InstallHelper;
use PaynlPaymentMethods\PrestaShop\Helpers\LogoHelper;
use PaynlPaymentMethods\PrestaShop\Transaction;
use PaynlPaymentMethods\PrestaShop\PaymentMethod;

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaynlPaymentMethods extends PaymentModule
{
    private $statusPending;
    private $statusPaid;
    private $statusRefund;
    private $statusCanceled;

    private PayHelper $helper;
    private FormHelper $formHelper;
    private ProcessingHelper $processingHelper;
    private AddressHelper $addressHelper;
    private InstallHelper $installHelper;
    private PaymentMethodsHelper $paymentMethodsHelper;
    private LogoHelper $logoHelper;

    public array $avMethods = [];
    public PayConnection $payConnection;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->payConnection = new PayConnection();
        $this->name = 'paynlpaymentmethods';
        $this->tab = 'payments_gateways';
        $this->version = '5.5.1';
        $this->ps_versions_compliancy = array('min' => '8.0.0', 'max' => _PS_VERSION_);
        $this->author = 'Pay.';
        $this->controllers = array('startPayment', 'finish', 'exchange', 'payparts');
        if (property_exists($this, 'is_eu_compatible')) {
            $this->is_eu_compatible = 1;
        }

        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->bootstrap = true;
        $this->helper = new PayHelper();
        $this->processingHelper = new ProcessingHelper();
        $this->formHelper = new FormHelper();
        $this->addressHelper = new AddressHelper();
        $this->installHelper = new InstallHelper();
        $this->paymentMethodsHelper = new PaymentMethodsHelper();
        $this->logoHelper = new LogoHelper();

        parent::__construct();
        $this->statusPending = Configuration::get('PS_OS_CHEQUE');
        $this->statusPaid = Configuration::get('PS_OS_PAYMENT');
        $this->statusCanceled = Configuration::get('PS_OS_CANCELED');
        $this->statusRefund = Configuration::get('PS_OS_REFUND');
        $this->displayName = $this->l('Pay.');
        $this->description = $this->l('Pay. Payment Methods for PrestaShop');
        if (!count(Currency::checkPaymentCurrencies($this->id))) {
            $this->warning = $this->l('No currency has been set for this module.');
        }

        if (!$this->isRegisteredInHook('displayAdminOrder')) {
            $this->registerHook('displayAdminOrder');
        }

        if (!$this->isRegisteredInHook('displayPaymentReturn')) {
            $this->registerHook('displayPaymentReturn');
        }

        if (!$this->isRegisteredInHook('displayHeader')) {
            $this->registerHook('displayHeader');
        }

        if (!$this->isRegisteredInHook('actionAdminControllerSetMedia')) {
            $this->registerHook('actionAdminControllerSetMedia');
        }

        if (!$this->isRegisteredInHook('actionOrderStatusPostUpdate')) {
            $this->registerHook('actionOrderStatusPostUpdate');
        }

        if ($this->isRegisteredInHook('actionProductCancel')) {
            $this->unregisterHook('actionProductCancel');
        }

        if (!$this->isRegisteredInHook('actionOrderSlipAdd')) {
            $this->registerHook('actionOrderSlipAdd');
        }

        if (!$this->isRegisteredInHook('displayProductActions')) {
            $this->registerHook('displayProductActions');
        }

        if (!$this->isRegisteredInHook('displayCartModalContent')) {
            $this->registerHook('displayCartModalContent');
        }

        if (!$this->isRegisteredInHook('displayExpressCheckout')) {
            $this->registerHook('displayExpressCheckout');
        }
    }

    /**
     * Mandetory for prestashop9
     * @param string|null $version
     * @return void
     */
    public function onUpgrade(?string $version): void {
        // Leave empty
    }

    /**
     * @param array $params
     * @return void
     */
    public function hookDisplayHeader(array $params)
    {


        $this->context->controller->addJs($this->_path . 'views/js/PAY_checkout.js');
        if (Configuration::get('PAYNL_SHOW_IMAGE')) {
            $this->context->controller->addCSS($this->_path . 'views/css/PAY_logos.css');
        }
        if (Configuration::get('PAYNL_STANDARD_STYLE', null, null, null, 1)) {
            $this->context->controller->addCSS($this->_path . 'views/css/PAY_checkout.css');
        }
        $this->context->controller->addJs($this->_path . 'views/js/fastcheckout.js');
        $this->context->controller->addCSS($this->_path . 'views/css/fastcheckout.css');

        if (PaymentMethod::isPayPartsEnabled()) {
            $phpSelf = $this->context->controller->php_self ?? '';
            if ($phpSelf === 'order') {
                $this->context->controller->addCSS($this->_path . 'views/css/payparts.css');
                $apiUrl = 'https://parts.pay.nl';
                $languageIso = $this->context->language->iso_code ?? 'nl';
                $language = in_array($languageIso, ['nl', 'en', 'de', 'fr'], true) ? $languageIso : 'nl';
                $countryIso = 'NL';
                if (!empty($this->context->cart->id_address_invoice)) {
                    $invoiceAddress = new Address((int)$this->context->cart->id_address_invoice);
                    $country = new Country((int)$invoiceAddress->id_country);
                    if (!empty($country->iso_code)) {
                        $countryIso = strtoupper($country->iso_code);
                    }
                }

                Media::addJsDef([
                    'paynlPayParts' => [
                        'paymentOptionId' => PaymentMethod::METHOD_CREDITCARDS_GROUPED,
                        'csrfToken' => PayHelper::getPayPartsCsrfToken(),
                        'sessionUrl' => $this->context->link->getModuleLink($this->name, 'payparts', ['action' => 'session'], true),
                        'orderUrl' => $this->context->link->getModuleLink($this->name, 'payparts', ['action' => 'createOrder'], true),
                        'linkUrl' => $this->context->link->getModuleLink($this->name, 'payparts', ['action' => 'linkTransaction'], true),
                        'apiUrl' => $apiUrl,
                        'language' => $language,
                        'country' => in_array($countryIso, ['NL', 'BE'], true) ? $countryIso : 'DEFAULT',
                        'debugMode' => (bool)PayHelper::isTestMode(),
                        'sdkUrl' => $apiUrl . '/sdk/payparts-sdk.js',
                    ],
                ]);

                $this->context->controller->registerJavascript('paynl-payparts', $this->_path . 'views/js/payparts.js', [
                    'position' => 'bottom',
                    'priority' => 80,
                    'attributes' => 'defer',
                    'version' => (string)filemtime(__DIR__ . '/views/js/payparts.js')]);
            }
        }

        $paymentMethodSettings = PaymentMethod::getPaymentMethodSettings(PaymentMethod::METHOD_IDEAL);
        if (isset($paymentMethodSettings->fastcheckout_modal) && $paymentMethodSettings->fastcheckout_modal == 1) {
            $this->smarty->assign([
                'fastcheckout_url' => $this->context->link->getModuleLink($this->name, 'fastcheckout', ['action' => 'startTransaction']),
                'checkoutUrl' => $this->context->link->getPageLink('order'),
            ]);
            return $this->fetch('module:paynlpaymentmethods/views/templates/front/fastcheckout/modal.tpl');
        }
    }

    /**
     * @param array $params
     * @return void
     */
    public function hookDisplayPaymentReturn(array $params)
    {
        return '';
    }

    /**
     * @return boolean
     */
    public function install(): bool
    {
        if (!parent::install() || !$this->registerHook('paymentOptions') || !$this->registerHook('displayPaymentReturn') || !$this->registerHook('displayAdminOrder') || !$this->registerHook(
            'actionAdminControllerSetMedia'
          ) || !$this->registerHook('displayHeader') || !$this->registerHook('actionOrderStatusPostUpdate')) {
            return false;
        }

        $this->createPaymentFeeProduct();
        $this->createDatabaseTable();
        return true;
    }

    /**
     * @return boolean
     */
    public function createDatabaseTable(): bool
    {
        Db::getInstance()->execute(
          'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'pay_transactions` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
				        `transaction_id` varchar(255) DEFAULT NULL,
                `cart_id` int(11) DEFAULT NULL,
                `customer_id` int(11) DEFAULT NULL,
                `payment_option_id` int(11) DEFAULT NULL,
                `amount` decimal(20,6) DEFAULT NULL,
                `hash` varchar(255) DEFAULT NULL,
                `order_reference` varchar(255) DEFAULT NULL,
                `status` varchar(255) DEFAULT NULL,
                `created_at` datetime NOT NULL DEFAULT current_timestamp(),
                `updated_at` datetime NOT NULL DEFAULT current_timestamp(),
				PRIMARY KEY (`id`),
                INDEX (`transaction_id`),
                INDEX `idx_cart_id` (`cart_id`)
			) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8 ;'
        );
        Db::getInstance()->execute(
          'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'pay_processing` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `payOrderId` varchar(255) DEFAULT NULL,
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            UNIQUE KEY `payOrderId` (`payOrderId`) USING BTREE
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8 ;'
        );
        return true;
    }

    /**
     * This hook allow additional action button, near the add to cart button on the product page
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayExpressCheckout(array $params)
    {
        $paymentMethodSettings = PaymentMethod::getPaymentMethodSettings(PaymentMethod::METHOD_IDEAL);

        $customer = $this->context->customer;
        if (Validate::isLoadedObject($customer) && $customer->id > 0 && !$customer->is_guest && isset($paymentMethodSettings->fastcheckout_guest_only) && $paymentMethodSettings->fastcheckout_guest_only == 1) {
            return false;
        }

        if (isset($paymentMethodSettings->fastcheckout_cart_page) && $paymentMethodSettings->fastcheckout_cart_page == 1) {
            $this->smarty->assign([
                'fastcheckout_url' => $this->context->link->getModuleLink($this->name, 'fastcheckout', ['action' => 'startTransaction']),
                'show_modal' => isset($paymentMethodSettings->fastcheckout_modal) ? $paymentMethodSettings->fastcheckout_modal : 0,
            ]);
            return $this->fetch('module:paynlpaymentmethods/views/templates/front/fastcheckout/checkout.tpl');
        }
    }

    /**
     * This hook allow additional action button, near the add to cart button on the product page
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayCartModalContent(array $params)
    {
        $paymentMethodSettings = PaymentMethod::getPaymentMethodSettings(PaymentMethod::METHOD_IDEAL);

        $customer = $this->context->customer;
        if (Validate::isLoadedObject($customer) && $customer->id > 0 && !$customer->is_guest && isset($paymentMethodSettings->fastcheckout_guest_only) && $paymentMethodSettings->fastcheckout_guest_only == 1) {
            return false;
        }

        if (isset($paymentMethodSettings->fastcheckout_minicart) && $paymentMethodSettings->fastcheckout_minicart == 1) {
            $this->smarty->assign([
                'fastcheckout_url' => $this->context->link->getModuleLink($this->name, 'fastcheckout', ['action' => 'startTransaction']),
                'show_modal' => isset($paymentMethodSettings->fastcheckout_modal) ? $paymentMethodSettings->fastcheckout_modal : 0,
            ]);
            return $this->fetch('module:paynlpaymentmethods/views/templates/front/fastcheckout/minicart.tpl');
        }
    }

    /**
     * This hook allow additional action button, near the add to cart button on the product page
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayProductActions(array $params)
    {
        $paymentMethodSettings = PaymentMethod::getPaymentMethodSettings(PaymentMethod::METHOD_IDEAL);

        $customer = $this->context->customer;
        if (Validate::isLoadedObject($customer) && $customer->id > 0 && !$customer->is_guest && isset($paymentMethodSettings->fastcheckout_guest_only) && $paymentMethodSettings->fastcheckout_guest_only == 1) {
            return false;
        }

        if (isset($paymentMethodSettings->fastcheckout_product_page) && $paymentMethodSettings->fastcheckout_product_page == 1) {
            $this->smarty->assign([
                'fastcheckout_url' => $this->context->link->getModuleLink($this->name, 'fastcheckout', ['action' => 'startTransaction'])
            ]);
            return $this->fetch('module:paynlpaymentmethods/views/templates/front/fastcheckout/product.tpl');
        }
    }

    /**
     * @return void
     */
    public function hookActionAdminControllerSetMedia()
    {
        $this->context->controller->addCSS($this->_path . 'views/css/PAY_v510.css');
        $this->context->controller->addJS($this->_path . 'views/js/PAY_v510.js');
    }

    /**
     * @param array $params
     * @return boolean|string|void
     */
    public function hookDisplayAdminOrder(array $params)
    {
        try {
            $cartId = Cart::getCartIdByOrderId((int)$params['id_order']);
            $orderId = Order::getIdByCartId($cartId);
            $order = new Order($orderId);
        } catch (Exception $e) {
            return;
        }

        if (!Validate::isLoadedObject($order)) {
            return;
        }

        # Check if the order is processed by Pay.
        if ($order->module !== 'paynlpaymentmethods') {
            return;
        }

        $orderPayments = $order->getOrderPayments();
        $orderPayment = reset($orderPayments);

        if (!$orderPayment || empty($orderPayment->id_currency)) {
            return;
        }

        $currency = new Currency($orderPayment->id_currency);
        $transactionId = Transaction::getPayOrderId($order, $orderPayment);
        $payOrderAmount = 0;
        $refundCents = null;
        $prestaOrderStatusId = $order->getCurrentState();

        $showRefundButton = false;
        $showPinRefundButton = false;
        $showCaptureButton = false;
        $showCaptureRemainingButton = false;
        $showStartPinButton = false;

        if (!$transactionId) {
            if ($transactionId === '' && in_array($order->payment, ['PIN', 'InStore payment'])) {
                $showStartPinButton = true;
            } else {
                $this->helper->payLog('hookDisplayAdminOrder', 'Transaction ID is empty or null for order: ' . $orderId);
                return '';
            }
        }

        if (!$showStartPinButton)
        {
            try {
                try {
                    $payOrder = $this->getPayOrder($transactionId);
                } catch (Exception $e) {
                    $payOrder = null;
                }

                if ($payOrder === null || $payOrder->isPaid() || $payOrder->isAuthorized() || $payOrder->isRefundedPartial()) {
                    $payGmsOrder = $this->getPayRefundOrder($transactionId);
                    $this->helper->payLog('hookDisplayAdminOrder', 'gms: ' . $payGmsOrder->getStatusName());
                    $refundCents = PayHelper::getRemainingRefundCents($payGmsOrder, $currency->iso_code);

                    if ($payGmsOrder->isRefunded() || $payOrder === null) {
                        $payOrder = $payGmsOrder;
                    }
                }

                $payOrderAmount = $payOrder->getAmount();
                $status = $payOrder->getStatusName();
                $profileId = $payOrder->getPaymentMethod();
                $methodName = PaymentMethod::getName($transactionId, $profileId);
                $showCaptureButton = $payOrder->isAuthorized();
                $showCaptureRemainingButton = $payOrder->getStatusCode() == 97;
                $showRefundButton = ($payOrder->isPaid() || $payOrder->isRefundedPartial()) && ($profileId != PaymentMethod::METHOD_INSTORE_PROFILE_ID && $profileId != PaymentMethod::METHOD_INSTORE && $prestaOrderStatusId != $this->statusRefund); // phpcs:ignore
                $showPinRefundButton = ($payOrder->isPaid() || $payOrder->isRefundedPartial()) && ($profileId == PaymentMethod::METHOD_PIN && $prestaOrderStatusId != $this->statusRefund);

            } catch (\Throwable $exception) {
                $this->helper->payLog('hookDisplayAdminOrder', 'exception: ' . $exception->getMessage());
                $showRefundButton = false;
                $showCaptureButton = false;
                $showCaptureRemainingButton = false;
            }
        }

        $terminals = [];
        if ($showPinRefundButton || $showStartPinButton) {
            try {
                $terminalsFromCache = json_decode(Configuration::get('PAYNL_TERMINALS'), true);
                $allTerminals = $terminalsFromCache['terminals'] ?? [];

                foreach ($allTerminals as $terminal) {
                    $terminals[] = ['id' => $terminal['code'], 'name' => $terminal['name']];
                }
            } catch (Exception $e) {
                $this->helper->payLog('hookDisplayAdminOrder', 'Could get terminals: ' . $e->getMessage());
            }
        }

        $amountFormatted = number_format($order->total_paid, 2, ',', '.');
        $amountPayFormatted = number_format($payOrderAmount, 2, ',', '.');

        $this->context->smarty->assign(array(
          'paynl_ajax_csrf_token' => PayHelper::getAdminAjaxCsrfToken($this->context->cookie),
          'lang' => $this->getMultiLang(),
          'this_version' => $this->version,
          'PrestaOrderId' => $orderId,
          'amountCart' => number_format(($order->getOrdersTotalPaid() ?? 0), 2, ',', '.'),
          'amountFormatted' => $amountFormatted,
          'refundAmountFormatted' => $refundCents === null ? '' : number_format($refundCents / 100, 2, ',', ''),
          'amountPayFormatted' => $amountPayFormatted,
          'currency' => $currency->iso_code,
          'pay_orderid' => $transactionId,
          'status' => $status ?? 'unavailable',
          'method' => $methodName ?? 'Pay.',
          'ajaxURL' => $this->context->link->getModuleLink($this->name, 'ajax', array(), true),
          'showRefundButton' => $showRefundButton,
          'showPinRefundButton' => $showPinRefundButton,
          'showCaptureButton' => $showCaptureButton,
          'showCaptureRemainingButton' => $showCaptureRemainingButton,
          'showStartPinButton' => $showStartPinButton,
          'terminals' => $terminals,
        ));
        return $this->display(__FILE__, 'payorder.tpl');
    }

    /**
     * @param $params
     * @return void
     * @throws \PayNL\Sdk\Exception\PayException
     */
    public function hookActionOrderStatusPostUpdate($params)
    {
        try {
            $orderId = (int)$params['id_order'];
            $cartId = Cart::getCartIdByOrderId($orderId);
            $order = new Order($orderId);
        } catch (Exception $e) {
            return;
        }

        # Check if the order is processed by Pay.
        if ($order->module !== 'paynlpaymentmethods') {
            return;
        }

        $bShouldCapture = ($params['newOrderStatus']->shipped == 1 && Configuration::get('PAYNL_AUTO_CAPTURE'));
        $bShouldVoid = ($params['newOrderStatus']->template == "order_canceled" && Configuration::get('PAYNL_AUTO_VOID'));

        if ($bShouldCapture || $bShouldVoid) {
            $action = $bShouldCapture ? 'capture' : 'void';
            $orderPayments = $order->getOrderPayments();
            $orderPayment = reset($orderPayments);
            $transactionId = Transaction::getPayOrderId($order, $orderPayment);

            # Check if transaction ID is valid
            if (empty($transactionId)) {
                $this->helper->payLog('Auto-' . $action, 'Transaction ID is empty or null for order: ' . $orderId . '. Skipping auto-' . $action, $cartId);
                return;
            }

            $transaction = $this->getPayOrder($transactionId);

            # Check if status is Authorized
            if ($transaction->isAuthorized()) {
                $this->helper->payLog('Auto-' . $action, 'Starting auto-' . $action, $cartId, $transactionId);
                try {
                    if ($action == 'capture') {
                        $request = new OrderCaptureRequest($transactionId);
                    } else {
                        $request = new \PayNL\Sdk\Model\Request\OrderVoidRequest($transactionId);
                    }
                    $request->setConfig($this->helper->getConfig())->start();

                    $this->helper->payLog('Auto-' . $action, ucfirst($action) . ' success ', $transactionId);
                } catch (Exception $e) {
                    $this->helper->payLog('Auto-' . $action, $action . ' failed (' . $e->getMessage() . ') ', $cartId, $transactionId);
                }
            }
        }
    }

    /**
     * @return array
     */
    private function getMultiLang(): array
    {
        $lang['title'] = $this->l('Pay.');
        $lang['are_you_sure'] = $this->l('Are you sure you want to refund this amount');
        $lang['are_you_sure_pin'] = $this->l('Are you sure you want to start a pin transaction for this amount');
        $lang['are_you_sure_capture'] = $this->l('Are you sure you want to capture this transaction for this amount');
        $lang['are_you_sure_capture_remaining'] = $this->l('Are you sure you want to capture the remaining amount of this transaction?');
        $lang['refund_button'] = $this->l('REFUND');
        $lang['pin_refund_button'] = $this->l('RETOURPIN');
        $lang['pin_button'] = $this->l('START PIN');
        $lang['pin_button_text'] = $this->l('Start a pin transaction to complete this order');
        $lang['select_pin'] = $this->l('Please select a pin-terminal to use the pin button');
        $lang['select_pin_refund'] = $this->l('Please select a pin-terminal to use the retourpin button');
        $lang['capture_button'] = $this->l('CAPTURE');
        $lang['capture_remaining_button'] = $this->l('CAPTURE REMAINING');
        $lang['my_text'] = $this->l('Are you sure?');
        $lang['refund_not_possible'] = $this->l('Refund is not possible');
        $lang['amount_to_refund'] = $this->l('Amount to refund');
        $lang['amount_to_capture'] = $this->l('Amount to capture');
        $lang['refunding'] = $this->l('Processing');
        $lang['capturing'] = $this->l('Processing');
        $lang['currency'] = $this->l('Currency');
        $lang['amount'] = $this->l('Amount');
        $lang['invalidamount'] = $this->l('Invalid amount');
        $lang['successfully_refunded'] = $this->l('Succesfully refunded');
        $lang['successfully_pin'] = $this->l('Succesfully paid via pin');
        $lang['successfully_captured'] = $this->l('Succesfully captured');
        $lang['successfully_captured_remaining'] = $this->l('Succesfully captured the remaining amount.');
        $lang['paymentmethod'] = $this->l('Paymentmethod');
        $lang['could_not_process_refund'] = $this->l('Could not process refund. Refund might be too fast or amount is invalid');
        $lang['could_not_process_pintransaction'] = $this->l('Could not process pin transaction.');
        $lang['could_not_process_capture'] = $this->l('Could not process this capture.');
        $lang['could_not_process_retourpin'] = $this->l('Could not process the retourpin transaction.');
        $lang['info_refund_title'] = $this->l('Refund');
        $lang['info_refund_text'] = $this->l('The orderstatus will only change to `Refunded` when the full amount is refunded. Stock wont be updated.');
        $lang['info_log_title'] = $this->l('Logs');
        $lang['info_log_text'] = $this->l('For log information see `Advanced settings` and then `Logs`. Then filter on `Pay.`.');
        $lang['info_capture_title'] = $this->l('Capture');
        $lang['info_capture_text'] = $this->l('The order will be captured via Pay. and the customer will receive the invoice of the order from the payment method they ordered with.');
        $lang['info_capture_remaining_text'] = $this->l(
          'This order has already been partially captured, therefore you can only capture the remaining amount. The order will be captured via Pay. and the customer will receive the invoice of the order from the payment method they ordered with.'
        ); // phpcs:ignore
        return $lang;
    }

    /**
     * Update order status
     *
     * @param $orderId
     * @param $orderState
     * @param $cartId
     * @param $transactionId
     * @return void
     */
    public function updateOrderHistory($orderId, $orderState, $cartId = '', $transactionId = '')
    {
        $this->helper->payLog('updateOrderHistory', 'Update status. orderId: ' . $orderId . '. orderState: ' . $orderState, $cartId, $transactionId);
        $history = new OrderHistory();
        $history->id_order = $orderId;
        $history->changeIdOrderState($orderState, $orderId, true);
        $history->addWs();
    }

    /**
     * @return bool
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function createPaymentFeeProduct(): bool
    {
        $id_product = Configuration::get('PAYNL_FEE_PRODUCT_ID');
        $feeProduct = new Product(Configuration::get('PAYNL_FEE_PRODUCT_ID'), true);

        # Check if payment fee product exists
        if (!$id_product || !$feeProduct->id) {
            $objProduct = new Product();
            $objProduct->price = 0;
            $objProduct->is_virtual = 1;
            $objProduct->out_of_stock = 2;
            $objProduct->visibility = 'none';
            foreach (Language::getLanguages() as $language) {
                $objProduct->name[$language['id_lang']] = $this->l('Payment fee');
                $objProduct->link_rewrite[$language['id_lang']] = Tools::str2url($objProduct->name[$language['id_lang']]);
            }

            if ($objProduct->add()) {
                # Allow buy product out of stock
                if (method_exists(StockAvailable::class, 'setProductDependsOnStock')) {
                    StockAvailable::setProductDependsOnStock($objProduct->id, false);
                } else {
                    $objProduct->depends_on_stock = false;
                    $objProduct->save();
                }

                StockAvailable::setQuantity($objProduct->id, $objProduct->getDefaultIdProductAttribute(), 9999999);
                StockAvailable::setProductOutOfStock($objProduct->id, true);
                # Update product id
                $id_product = $objProduct->id;
                Configuration::updateValue('PAYNL_FEE_PRODUCT_ID', $id_product);
            }
        }

        return true;
    }

    /**
     * @return boolean
     */
    public function installOverrides()
    {
        // This version doesn't have overrides anymode, but prestashop still keeps them around.
        // By overriding this method we can prevent prestashop from reinstalling the old overrides
        return true;
    }

    /**
     * @return boolean
     */
    public function uninstall()
    {
        if (parent::uninstall()) {
            // Delete configuration values
            $paynlKeys = [
                'FEE_PRODUCT_ID', 'API_TOKEN', 'SERVICE_ID', 'SERVICE_SECRET', 'TOKEN_CODE', 'TEST_MODE',
                'FAILOVER_GATEWAY', 'CUSTOM_FAILOVER_GATEWAY', 'VALIDATION_DELAY',
                'PAYLOGGER', 'DESCRIPTION_PREFIX', 'CORE', 'PAYMENTMETHODS', 'LANGUAGE',
                'SHOW_IMAGE', 'STANDARD_STYLE', 'AUTO_CAPTURE', 'TEST_IPADDRESS',
                'AUTO_VOID', 'AUTO_FOLLOW_PAYMENT_METHOD', 'SDK_CACHING', 'CORES',
                'TERMINALS', 'EXCHANGE_URL'
            ];

            foreach ($paynlKeys as $key) {
                Configuration::deleteByName('PAYNL_' . $key);
            }

            Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'pay_processing`');
            Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'pay_transactions`');

            return true;
        }
        return false;
    }

    /**
     * @param array $params
     * @return void
     * @throws Exception
     */
    public function hookActionOrderSlipAdd(array $params)
    {
        if ($params['order']->module == 'paynlpaymentmethods') {
            try {
                $order = $params['order'];
                $productList = $params['productList'];
                $orderPayments = $order->getOrderPayments();
                $orderPayment = reset($orderPayments);
                if (!empty($orderPayment)) {
                    $refundAmount = 0;
                    foreach ($productList as $key => $product) {
                        if (!empty($product['total_refunded_tax_incl']) && $product['total_refunded_tax_incl'] > 0) {
                            $refundAmount += $product['total_refunded_tax_incl'];
                        } elseif (!empty($product['amount']) && $product['amount'] > 0) {
                            $refundAmount += $product['amount'];
                        }
                    }
                    $cancelProduct = Tools::getValue('cancel_product');
                    $partialRefundShipping = Tools::getValue('partialRefundShippingCost');
                    if (isset($cancelProduct['shipping']) && $cancelProduct['shipping'] === '1') {
                        $refundAmount += $order->total_shipping;
                    } elseif (isset($cancelProduct['shipping_amount']) && $cancelProduct['shipping_amount'] !== '0') {
                        $refundAmount += $cancelProduct['shipping_amount'];
                    } elseif ($partialRefundShipping && $partialRefundShipping !== '0') {
                        $refundAmount += $partialRefundShipping;
                    }

                    $currencyId = $orderPayment->id_currency;
                    $currency = new Currency($currencyId);
                    $strCurrency = $currency->iso_code;
                    $transactionId = Transaction::getPayOrderId($order, $orderPayment);
                    if (!$transactionId) {
                        throw new Exception('No matching PAY transaction for this order');
                    }
                    if (!empty($refundAmount) && $refundAmount > 0) {
                        $payRefundRequest = new TransactionRefundRequest($transactionId, $refundAmount, $strCurrency);
                        $payRefundRequest->setConfig($this->helper->getConfig())->start();

                        $this->helper->payLog('Partial Refund', 'Partial Refund (' . $refundAmount . ') success ', $transactionId);
                        $this->get('session')->getFlashBag()->add('success', $this->l('Pay. successfully refunded ') . '(' . $refundAmount . ').');
                    } else {
                        $this->helper->payLog('Partial Refund', 'Partial Refund failed (refund amount is empty)', $transactionId);
                    }
                } else {
                    throw new Exception('Order has no Payments.');
                }
            } catch (\Throwable $e) {
                $this->helper->payLog('Partial Refund', 'Partial Refund failed (' . $e->getMessage() . ') ');
                $friendlyMessage = null;
                if ($e->getMessage() == 'PAY-14 - Refund too fast ') {
                    $friendlyMessage = $this->l('(Refunds can\'t be done in quick succession)');
                }
                $this->get('session')->getFlashBag()->add('error', $this->l('Pay. could not process partial refund, please check the status of your order in the Pay. admin. ') . $friendlyMessage);
            }
        }
    }

    /**
     * @param $params
     * @return array|false
     */
    public function hookPaymentOptions($params)
    {
        if (!$this->active) {
            return false;
        }
        if (isset($params['cart']) && !$this->processingHelper->checkCurrency($params['cart'], $this)) {
            return false;
        }
        $cart = null;
        if (isset($params['cart'])) {
            $cart = $params['cart'];
        }

        return $this->paymentMethodsHelper->getPaymentMethodsForCheckout($this, $cart);
    }

    /**
     * @return string|null
     */
    public function getPath()
    {
        return $this->_path;
    }

    /**
     * @return array
     */
    public function payTranslations(): array
    {
        $trans['renewCartOnDuplicate'] = $this->l('Use unique cartId per payment');
        $trans['renewCartOnDuplicateDesc'] = $this->l('If enabled, each payment will use a unique cart ID to prevent duplicate or fraudulent transactions.');
        $trans['renewCartOnDuplicateTooltip'] = $this->l('Enabling this option assigns a unique cart ID to every payment attempt in order to prevent duplicate or seemingly fraudulent transactions. Note: This may affect modules that rely on the original cart, and in rare cases, it could impact stock management.');
        $trans['register'] = $this->l('register');
        $trans['advancedSettings'] = $this->l('Advanced settings');
        $trans['Version'] = $this->l('Version');
        $trans['accSettings'] = $this->l('Pay.');
        $trans['versionButton'] = $this->l('Check version');
        $trans['Status'] = $this->l('Status');
        $trans['tokenCode'] = $this->l('Token code');
        $trans['findTokenCode'] = $this->l('You can find your AT-code ');
        $trans['here'] = $this->l('here');
        $trans['signUp'] = $this->l(', not registered at Pay.? Sign up ');
        $trans['apiToken'] = $this->l('API token');
        $trans['findApiToken'] = $this->l('You can find your API token');
        $trans['salesLocation'] = $this->l('Sales location');
        $trans['findSalesLocation'] = $this->l('You can find the SL-code of your Sales location ');
        $trans['multicore'] = $this->l('Multicore');
        $trans['multicoreSettings'] = $this->l('Select the core to be used for processing payments');
        $trans['multicoreTooltip'] = $this->l('This setting allows you to adjust the connection used to initiate payments. We recommend changing it only if advised, or in the event of a service outage.');
        $trans['customMulticore'] = $this->l('Custom multicore');
        $trans['customMulticoreWarning'] = $this->l('Leave this empty unless Pay. advised otherwise');
        $trans['prefix'] = $this->l('Transaction description prefix');
        $trans['prefixSettings'] = $this->l('A prefix added to the transaction description');
        $trans['validationDelay'] = $this->l('Validation delay');
        $trans['validationDelaySettings'] = $this->l('When payment is done, wait for Pay.nl to validate payment before redirecting to success page');
        $trans['validationDelayTooltip'] = $this->l('When a transaction is completed the customer is normally redirected to a finish page, with validation delay enabled they are instead redirected to an intermediate screen where the transaction is being validated. Only when Pay. confirms the transaction is complete will the end customer see the finish page.');
        $trans['enabled'] = $this->l('Enabled');
        $trans['disabled'] = $this->l('Disabled');
        $trans['logging'] = $this->l('Pay. logging');
        $trans['sdkCaching'] = $this->l('SDK Caching');
        $trans['sdkCachingSettings'] = $this->l('Caches connection data to reduce API calls.');
        $trans['sdkCachingTooltip'] = $this->l('Caches the connection information (API token, AT token, and SL code) for a short time so that every call made already has this information. This reduces the number of API calls and speeds up the checkout process.');
        $trans['loggingSettings'] = $this->l('Enable logging for internal Pay. processing.');
        $trans['loggingTooltip'] = $this->l('Enable logging of internal Pay. processing information. Logs can be found under Advanced Parameters > Logs. All Pay. log entries are prefixed with Pay. for easy identification.');
        $trans['testMode'] = $this->l('Test mode');
        $trans['testModeSettings'] = $this->l('Start transactions in sandbox mode for testing.');
        $trans['showImage'] = $this->l('Show images');
        $trans['showImageSetting'] = $this->l('Show the images of the payment methods in checkout.');
        $trans['payStyle'] = $this->l('Standard Pay. style');
        $trans['payStyleSettings'] = $this->l('Enable this if you want to use the standard Pay. style in the checkout');
        $trans['autoCapture'] = $this->l('Auto-capture');
        $trans['autoCaptureSettings'] = $this->l('Capture authorized transactions automatically when order is shipped.');
        $trans['autoVoid'] = $this->l('Auto-void');
        $trans['autoVoidSettings'] = $this->l('Void authorized transactions automatically when order is cancelled.');
        $trans['followPayment'] = $this->l('Follow payment method');
        $trans['followPaymentSettings'] = $this->l('This will ensure the order is updated with the actual payment method used to complete the order. This can differ from the payment method initially selected.');
        $trans['language'] = $this->l('Payment-screen language');
        $trans['languageSettings'] = $this->l('Select the language to show the payment screen in, automatic uses the browser preference');
        $trans['testIp'] = $this->l('Test IP address');
        $trans['testIpSettings'] = $this->l('Forces test-mode on these IP addresses. Separate IP\'s by comma\'s for multiple IP\'s. ');
        $trans['testIpTooltip'] = $this->l('This option forces every transaction from specific IP addresses to start in test mode. This can be useful in case test mode has to be enabled for development purposes, while keeping the store live for customers. Make sure to enter valid IP addresses, separated by commas if there are multiple.');
        $trans['currentIp'] = $this->l('Current user IP address: ');
        $trans['suggestions'] = $this->l('Suggestions?');
        $trans['save'] = $this->l('Save');
        $trans['dutch'] = $this->l('Dutch');
        $trans['english'] = $this->l('English');
        $trans['spanish'] = $this->l('Spanish');
        $trans['italian'] = $this->l('Italian');
        $trans['french'] = $this->l('French');
        $trans['german'] = $this->l('German');
        $trans['webshopLanguage'] = $this->l('Webshop language');
        $trans['browserLanguage'] = $this->l('Automatic (Browser language)');
        $trans['selectPin'] = $this->l('Please select a pin-terminal');
        $trans['pin'] = $this->l('Pay safely via pin');
        $trans['selectIssuer'] = $this->l('Please select your bank');
        $trans['selectIssuerText'] = $this->l('Pay safely via your bank');
        $trans['payConnected'] = $this->l('Pay. successfully connected');
        $trans['payNotConnected'] = $this->l('Pay. not connected');
        $trans['expireTime'] = $this->l('Expire time');
        $trans['expireTimeSettings'] = $this->l('The expiration time (in minutes) that determines when a transaction will expire after being created.');
        $trans['expireTimeTooltip'] = $this->l('Specify how long a transaction remains valid until the pending transaction is canceled. Pay. normally automatically cancels the transaction after 4 hours. By specifying a time (in minutes) this can be customized and once expired, the system will automatically trigger a cancel exchange process. This applies to all payment methods.');

        return $trans;
    }

    public function getContext()
    {
        return $this->context;
    }

    /**
     * @param $objPaymentMethod
     * @param $cartTotal
     * @return float|int
     */
    public function getPaymentFee($objPaymentMethod, $cartTotal)
    {
        $iFee = 0;
        if (isset($objPaymentMethod->fee_value)) {
            if (isset($objPaymentMethod->fee_percentage) && $objPaymentMethod->fee_percentage === true) {
                $iFee = (float)($cartTotal * $objPaymentMethod->fee_value / 100);
            } else {
                $iFee = (float)$objPaymentMethod->fee_value;
            }
        }

        return $iFee;
    }

    /**
     * @param $cart
     * @return mixed
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    private function getCartTotalPrice($cart)
    {
        $summary = $cart->getSummaryDetails();
        $id_order = (int)Order::getIdByCartId($this->id);
        $order = new Order($id_order);
        if (Validate::isLoadedObject($order)) {
            $taxCalculationMethod = $order->getTaxCalculationMethod();
        } else {
            $taxCalculationMethod = Group::getPriceDisplayMethod(Group::getCurrent()->id);
        }

        return $taxCalculationMethod == PS_TAX_EXC ? $summary['total_price_without_tax'] : $summary['total_price'];
    }

    /**
     * Determine new order state
     *
     * @param $payOrder
     * @return array
     */
    private function getNewOrderState($payOrder): array
    {
        $iOrderState = $this->statusPending;
        if ($payOrder->isPaid() || $payOrder->isAuthorized()) {
            $iOrderState = $this->statusPaid;
        } elseif ($payOrder->isCancelled()) {
            $iOrderState = $this->statusCanceled;
        }
        if ($payOrder->isRefundedFully()) {
            $iOrderState = $this->statusRefund;
        }

        try {
            $orderState = new OrderState($iOrderState);
        } catch (Exception $e) {
        }

        $orderStateName = $orderState->name ?? '';
        if (is_array($orderStateName)) {
            $orderStateName = array_pop($orderStateName);
        }

        return ['id' => $iOrderState, 'name' => $orderStateName];
    }

    /**
     * @param string $transactionId
     * @param \PayNL\Sdk\Model\Pay\PayOrder $payOrder
     * @return ExchangeResponse
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Exception
     */
    public function processPayment(string $transactionId, \PayNL\Sdk\Model\Pay\PayOrder $payOrder): ExchangeResponse
    {
        $message = '';
        $arrOrderState = $this->getNewOrderState($payOrder);

        $cartId = $payOrder->getReference();
        $this->helper->payLog('processPayment', 'orderStateName:' . $arrOrderState['name'] . '. iOrderState: ' . $arrOrderState['id'], $cartId, $transactionId);
        try {
            $orderId = Order::getIdByCartId($cartId);
        } catch (Exception $e) {
            $orderId = null;
            $this->helper->payLog('Exception retrieving order', $e->getMessage(), $cartId, $transactionId);
        }

        $profileId = $payOrder->getPaymentMethod();
        $paymentMethodName = PaymentMethod::getName($transactionId, $profileId);
        $cart = new Cart((int)$cartId);
        $this->context->cart = $cart;
        $this->context->customer = new Customer($cart->id_customer);
        $this->context->currency = new Currency($cart->id_currency);
        $this->context->language = new Language($cart->id_lang);

        if ($cart->id_address_delivery) {
            $address = new Address($cart->id_address_delivery);
            $this->context->country = new Country($address->id_country);
        }

        $customer = new Customer($cart->id_customer);
        if ($payOrder->isFastCheckout() && !empty($payOrder->getFastCheckoutData()) && (empty($customer) || !Validate::isLoadedObject($customer))) {
            $cart = $this->setCustomerAddress($payOrder, $cart);
        }

        $amountPaid = $this->determineAmount($payOrder, $cart);
        $payPayments = $payOrder->getPayments() ?? [];

        if ($profileId == PaymentMethod::METHOD_RETOURPIN && $payOrder->isPaid()) {
            $orderId = $payOrder->getReference();
        }

        if ($orderId) {
            # Order exists
            $order = new Order($orderId);
            $this->helper->payLog(
                'processPayment (order)',
                'orderStateName: ' . $arrOrderState['name'] . ' ' .
                'iOrderState: ' . $arrOrderState['id'] . '. ' .
                'orderRef: ' . $order->reference . ' ' .
                'orderModule:' . $order->module,
                $cartId,
                $transactionId
            );

            # Check if the order is processed by Pay.
            if ($order->module !== 'paynlpaymentmethods') {
                return new ExchangeResponse(true, 'Not a Pay. order. Customer seemed to used different provider. Not updating the order.');
            }

            if ($profileId == PaymentMethod::METHOD_RETOURPIN && $payOrder->isPaid()) {
                $transactionId = $payOrder->getOrderId();
                $order = new Order($orderId);

                if ((int) $order->current_state === (int) $this->statusRefund) {
                    return new ExchangeResponse(true, 'Order already refunded | OrderReference: ' . $order->reference);
                }

                $this->updateOrderHistory($order->id, $this->statusRefund);
                $this->helper->payLog('processRetourpin', $transactionId . ' - Connected to prestashop order: ' . $orderId);

                return new ExchangeResponse(true, 'Processing retourpin, order refunded' . $order->reference);
            }

            if ($payOrder->isRefundedPartial()) {
                return new ExchangeResponse(true, 'Partial refund received | OrderReference: ' . $order->reference);
            }

            if ($payOrder->isRefundedFully() && (int) $order->current_state === (int) $this->statusRefund) {
                return new ExchangeResponse(true, 'Order already refunded | OrderReference: ' . $order->reference);
            }

            if ($order->hasBeenPaid() && !$payOrder->isRefundedFully()) {
                return new ExchangeResponse(true, 'Ignoring ' . $payOrder->getStatusName() . '. Order is already paid | OrderReference: ' . $order->reference);
            }

            if (!$payOrder->isRefundedFully() && ($payOrder->isPaid() || $payOrder->isAuthorized())) {
                $transactionId = $payOrder->getOrderId();
                $orderCurrency = new Currency($order->id_currency);
                $payAmount = $payOrder->getAmount();
                $orderPaymentIds = array_map(static fn($payment) => Transaction::getPayOrderId($order, $payment), $order->getOrderPayments());
                if (!in_array(null, $orderPaymentIds, true)) {
                    $orderPaymentIds[] = Transaction::getOrderTransactionId($order->reference, (int) $order->id_cart);
                }

                if (!in_array($transactionId, array_filter($orderPaymentIds), true) || round($payAmount * 100) !== round($order->total_paid * 100)|| $payOrder->getCurrency() !== $orderCurrency->iso_code) {
                    PrestaShopLogger::addLog('PAY payment reconciliation failed for ' . $transactionId, 3, null, 'Order', (int) $order->id);
                    return new ExchangeResponse(false, 'PAY payment does not match the order');
                }

                $dbTransaction = Transaction::get($transactionId);
                if (!$dbTransaction) {
                    Transaction::addTransaction(
                        $transactionId,
                        $order->id_cart,
                        $order->id_customer,
                        $profileId ?: PaymentMethod::METHOD_CREDITCARDS_GROUPED,
                        $payAmount,
                        $order->reference
                    );
                    $dbTransaction = Transaction::get($transactionId);
                } elseif (count($payPayments) > 1 && empty($dbTransaction['order_reference'])
                    && (int) $dbTransaction['cart_id'] === (int) $order->id_cart && (int) $dbTransaction['customer_id'] === (int) $order->id_customer
                ) {
                    Transaction::bindToOrder($transactionId, (int) $order->id_cart, $order->reference);
                }
                $dbTransactionId = $dbTransaction['payment_option_id'] ?? null;
                if ($profileId != $dbTransactionId && Configuration::get('PAYNL_AUTO_FOLLOW_PAYMENT_METHOD')) {
                    Transaction::updatePaymentMethod($transactionId, paymentOptionId: $profileId);
                    $paymentMethodName = PaymentMethod::getName($transactionId, $profileId);
                    $this->helper->payLog('processPayment (follow payment method)', $transactionId . ' - When processing order: ' . $orderId . ' the original payment method id: ' . $dbTransactionId . ' was changed to: ' . $profileId); // phpcs:ignore
                }
                $this->processingHelper->registerPayments($order, $transactionId, $payPayments, $paymentMethodName, $payAmount);
                if (count($payPayments) > 1 && round($order->getTotalPaid(), 2) < round($payAmount, 2)) {
                    return new ExchangeResponse(true, 'Processing partial payment');
                }
            }

            $this->updateOrderHistory($order->id, $arrOrderState['id'], $cartId, $transactionId);
            $message = "Updated order (" . $order->reference . ") to: " . $arrOrderState['name'];
        } else {
            $iState = $payOrder->getStatusCode();

            if ($payOrder->isPaid() || $payOrder->isAuthorized() || $payOrder->isBeingVerified()) {
                try {
                    $currency_order = new Currency($cart->id_currency);
                    if ($payOrder->getCurrency() !== $currency_order->iso_code) {
                        PrestaShopLogger::addLog('PAY payment reconciliation failed for ' . $transactionId, 3, null, 'Cart', (int) $cartId);
                        return new ExchangeResponse(false, 'PAY payment does not match the cart');
                    }

                    if ($paymentMethodName === 'Pay.' && $this->hasPayPartsSession($payOrder, $cart)) {
                        $paymentMethodName = PaymentMethod::getName($transactionId, PaymentMethod::METHOD_CREDITCARDS_GROUPED);
                    }

                    $this->helper->payLog(
                      'processPayment (paid)',
                      'orderStateName:' . $arrOrderState['name'] . '. iOrderState: ' . $arrOrderState['id'] . '. iState:' . $iState . '. CurrencyOrder: ' . $currency_order->iso_code . '. CartOrderTotal: ' . $cart->getOrderTotal(
                      ) . '. paymentMethodName: ' . $paymentMethodName . '. profileId: ' . $profileId . '. AmountPaid : ' . $amountPaid,
                      $cartId,
                      $transactionId
                    );

                    $orderStatus = count($payPayments) > 1 ? $this->statusPending : $arrOrderState['id'];

                    $this->validateOrder(
                        (int) $cartId,
                        $orderStatus,
                        $amountPaid,
                        $paymentMethodName,
                        null,
                        array('transaction_id' => $transactionId),
                        null,
                        false,
                        $cart->secure_key
                    );

                    $orderId = Order::getIdByCartId($cartId);
                    $order = new Order($orderId);

                    if (empty(Transaction::get($transactionId))) {
                        if (!Transaction::updateTransactionIdByCartId($cartId, $transactionId)) {
                            Transaction::addTransaction(
                                $transactionId,
                                $cartId,
                                $cart->id_customer,
                                $profileId ?: PaymentMethod::METHOD_CREDITCARDS_GROUPED,
                                $amountPaid
                            );
                        }
                    }
                    Transaction::bindToOrder($transactionId, (int) $cartId, $order->reference);

                    if (count($payPayments) > 1) {
                        $totalRegistered = $this->processingHelper->registerPayments($order, $transactionId, $payPayments, $paymentMethodName, $amountPaid);
                        if (round($totalRegistered, 2) >= round($order->total_paid, 2)) {
                            $this->updateOrderHistory($order->id, $arrOrderState['id'], $cartId, $transactionId);
                        }
                    }

                    $message = "Validated order (" . $order->reference . ") with status: " . $arrOrderState['name'];
                    $this->helper->payLog('processPayment', 'Order created. Amount: ' . $order->getTotalPaid(), $cartId, $transactionId);
                } catch (Exception $ex) {
                    $this->helper->payLog('processPayment', 'Could not validate(create) order.', $cartId, $transactionId);
                    throw new Exception('Could not validate order, error: ' . $ex->getMessage());
                }
            } else {
                if ($payOrder->isCancelled()) {
                    $message = "Status updated to CANCELED";
                }

                $this->helper->payLog(
                  'processPayment 3',
                  'OrderStateName:' . $arrOrderState['name'] . '. iOrderState: ' . $arrOrderState['id'] . '. iState:' . $iState,
                  $cartId,
                  $transactionId
                );
            }
        }

        return new ExchangeResponse(true, $message);
    }

    private function hasPayPartsSession(\PayNL\Sdk\Model\Pay\PayOrder $payOrder, Cart $cart): bool
    {
        // The exchange can arrive before Pay.Parts links the session to the order ID.
        try {
            $sessionId = $payOrder->getUuid() ?: $payOrder->getId();
        } catch (Error) {
            return false; // The SDK leaves id uninitialized when omitted.
        }

        $session = $sessionId !== '' ? Transaction::get($sessionId) : [];
        return (int) ($session['payment_option_id'] ?? 0) === PaymentMethod::METHOD_CREDITCARDS_GROUPED
            && (int) $session['cart_id'] === (int) $cart->id
            && (int) $session['customer_id'] === (int) $cart->id_customer;
    }

    private function setCustomerAddress(\PayNL\Sdk\Model\Pay\PayOrder $payOrder, Cart $cart)
    {
        $data = $payOrder->getFastCheckoutData();

        $customer = new Customer();
        $customer->is_guest = 1;
        $customer->firstname = $data['customer']['firstName'];
        $customer->lastname = $data['customer']['lastName'];
        $customer->email = $data['customer']['email'];
        $customer->passwd = Tools::hash(Tools::passwdGen());
        if (!$customer->save()) {
            throw new Exception('Could not save Fast Checkout guest customer.');
        }

        $cart->id_customer = (int) $customer->id;
        $cart->secure_key = $customer->secure_key;
        $cart->update();

        $this->context->customer = $customer;

        $addressDataShipping = [
            'firstname' => (!empty($data['shippingAddress']['firstName'])) ? $data['shippingAddress']['firstName'] : $data['customer']['firstName'],
            'lastname' => (!empty($data['shippingAddress']['lastName'])) ? $data['shippingAddress']['lastName'] : $data['customer']['lastName'],
            'company' => $data['customer']['company'] ?? '',
            'address1' => $data['shippingAddress']['streetName'] . ' ' . $data['shippingAddress']['streetNumber'],
            'address2' => '',
            'postcode' => $data['shippingAddress']['zipCode'],
            'city' => $data['shippingAddress']['city'],
            'id_country' => (int)Country::getByIso($data['shippingAddress']['countryCode']), // Get ID from ISO code
            'phone' => $data['customer']['phone'],
            'alias' => 'Fastcheckout Shipping Address', // Alias is required
        ];

        $addressShipping = new Address();
        $addressShipping->id_customer = (int)$customer->id;
        $addressShipping->id_manufacturer = 0;
        $addressShipping->id_supplier = 0;

        foreach ($addressDataShipping as $key => $value) {
            $addressShipping->{$key} = $value;
        }

        $addressShipping->save();

        $cart->updateDeliveryAddressId($cart->id_address_delivery, $addressShipping->id);
        $cart->id_address_delivery = $addressShipping->id;

        $products = $cart->getProducts();
        foreach ($products as $product) {
            $cart->setProductAddressDelivery($product['id_product'], $product['id_product_attribute'], ($product['id_address_delivery'] ?? ''), $addressShipping->id);
        }

        $addressDataInvoice = [
            'firstname' => (!empty($data['billingAddress']['firstName'])) ? $data['billingAddress']['firstName'] : $data['customer']['firstName'],
            'lastname' => (!empty($data['billingAddress']['lastName'])) ? $data['billingAddress']['lastName'] : $data['customer']['lastName'],
            'company' => $data['customer']['company'] ?? '',
            'address1' => $data['billingAddress']['streetName'] . ' ' . $data['billingAddress']['streetNumber'],
            'address2' => '',
            'postcode' => $data['billingAddress']['zipCode'],
            'city' => $data['billingAddress']['city'],
            'id_country' => (int)Country::getByIso($data['billingAddress']['countryCode']), // Get ID from ISO code
            'phone' => $data['customer']['phone'],
            'alias' => 'Fastcheckout Billing Address', // Alias is required
        ];

        $addressInvoice = new Address();
        $addressInvoice->id_customer = (int)$customer->id;
        $addressInvoice->id_manufacturer = 0;
        $addressInvoice->id_supplier = 0;

        foreach ($addressDataInvoice as $key => $value) {
            $addressInvoice->{$key} = $value;
        }

        $addressInvoice->save();

        $cart->updateAddressId($cart->id_address_invoice, $addressInvoice->id);
        $cart->id_address_invoice = $addressInvoice->id;

        $cart->update();
        $cart->save();

        return $cart;
    }

    /**
     * @param \PayNL\Sdk\Model\Pay\PayOrder $payOrder
     * @param $cart
     * @return mixed|null
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    private function determineAmount(\PayNL\Sdk\Model\Pay\PayOrder $payOrder, $cart)
    {
        $cartTotalPrice = (version_compare(_PS_VERSION_, '1.7.7.0', '>=')) ? $cart->getCartTotalPrice() : $this->getCartTotalPrice($cart);

        $arrPayAmounts = array($payOrder->getAmount());
        $amountPaid = in_array(round($cartTotalPrice, 2), $arrPayAmounts) ? $cartTotalPrice : null;

        if (is_null($amountPaid)) {
            if (in_array(round($cart->getOrderTotal(), 2), $arrPayAmounts)) {
                $amountPaid = $cart->getOrderTotal();
            } elseif (in_array(round($cart->getOrderTotal(false), 2), $arrPayAmounts)) {
                $amountPaid = $cart->getOrderTotal(false);
            }
        }
        $this->helper->payLog(
          'determineAmount',
          'getOrderTotal: ' . $cart->getOrderTotal() . ' ' . 'getOrderTotal(false): ' . $cart->getOrderTotal(false) . '. cartTotalPrice: ' . $cartTotalPrice . ' - ' . print_r(
            $arrPayAmounts,
            true
          ),
          $cart->id,
          $payOrder->getOrderId()
        ); // phpcs:ignore

        return $amountPaid;
    }

    /**
     * @param string $transactionId
     * @return \PayNL\Sdk\Model\Pay\PayOrder
     * @throws \PayNL\Sdk\Exception\PayException
     */
    public function getPayOrder(string $transactionId, bool $useCache = true): \PayNL\Sdk\Model\Pay\PayOrder
    {
        $request = new PayNL\Sdk\Model\Request\OrderStatusRequest($transactionId);
        return $request->setConfig($this->getPayStatusConfig($useCache))->start();
    }

    /**
     * @param string $transactionId
     * @return \PayNL\Sdk\Model\Pay\PayOrder
     * @throws \PayNL\Sdk\Exception\PayException
     */
    public function getPayRefundOrder(string $transactionId, bool $useCache = true): \PayNL\Sdk\Model\Pay\PayOrder
    {
        $request = new PayNL\Sdk\Model\Request\TransactionStatusRequest($transactionId);
        return $request->setConfig($this->getPayStatusConfig($useCache))->start();
    }

    private function getPayStatusConfig(bool $useCache): \PayNL\Sdk\Config\Config
    {
        $config = $this->helper->getConfig();

        return $useCache ? $config : $config->setCaching(false);
    }

    /**
     * @param Cart $cart
     * @return Cart
     */
    private function initCart(Cart $cart)
    {
        if (Configuration::get('PAYNL_RENEWCART') == 1) {
            if (Transaction::hasExistingTransaction($cart->id)) {
                $duplicate = $cart->duplicate();
                if (!$duplicate || !isset($duplicate['cart'])) {
                    $this->helper->payLog('startPayment', 'Cart duplication failed');
                } else {
                    # Use new cart
                    $cart = $duplicate['cart'];
                    $this->context->cart = $cart;
                    $this->context->cookie->id_cart = $cart->id;
                }
            }
        }
        return $cart;
    }

    /**
     * @param Cart $cart
     * @param $payment_option_id
     * @param array $parameters
     * @return string Result message
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Exception
     */
    public function startPayment(Cart $cart, $payment_option_id, array $parameters = []): string
    {
        $cart = $this->initCart($cart);

        $request = new PayNL\Sdk\Model\Request\OrderCreateRequest();
        $request->setConfig($this->helper->getConfig());

        $currency = new Currency($cart->id_currency);
        /** @var CurrencyCore $currency */

        $objPaymentMethod = $this->getPaymentMethod($payment_option_id);

        # Make sure no fee is in the cart
        $cart->deleteProduct(Configuration::get('PAYNL_FEE_PRODUCT_ID'), 0);

        # Retrieve the product data at this point to ensure the cart total is correct.
        $cart->getProducts(true);
        $cartTotal = $cart->getOrderTotal(true, Cart::BOTH, null, null, false);
        $iPaymentFee = $this->paymentMethodsHelper->getPaymentFee($objPaymentMethod, $cartTotal);
        $iPaymentFee = empty($iPaymentFee) ? 0 : $iPaymentFee;
        $cartId = $cart->id;

        if (!$this->paymentMethodsHelper->isPaymentMethodAvailable($cart, $objPaymentMethod, $iPaymentFee, $cartTotal)) {
            $this->helper->payLog('startPayment', 'Payment method ' . $payment_option_id . ' is not available for this cart', $cartId);
            throw new Exception($this->l('This payment method is not available.'));
        }
        $paymentMethodSettings = PaymentMethod::getPaymentMethodSettings($payment_option_id);

        $paymentLocation = $paymentMethodSettings->payment_location ?? null;

        if (($parameters['pinMoment'] ?? null) === 'backorder' || $paymentLocation === 'backorder') {
            # Controleer bij het bestellen opnieuw of betalen bij afhalen mag.
            if (!$this->paymentMethodsHelper->canPayAtPickup($cart, $paymentMethodSettings)) {
                throw new Exception($this->l('This payment method is not available.'));
            }

            $this->createPrestashopOrder($payment_option_id, $cartId, $cart, $paymentMethodSettings, payAtPickup: true);
            $orderId = Order::getIdByCartId($cartId);
            $customer = new Customer($cart->id_customer);
            $module = Module::getInstanceByName('paynlpaymentmethods');

            Tools::redirect('index.php?controller=order-confirmation&id_cart=' . $cartId . '&id_module=' . $module->id . '&id_order=' . $orderId . '&key=' . $customer->secure_key);
            Tools::redirect($this->context->link->getModuleLink($this->name, 'finish', array(), true));
        }

        try {
            $this->addPaymentFee($cart, $iPaymentFee);
        } catch (Exception $e) {
            $this->helper->payLog('startPayment', 'Could not add payment fee: ' . $e->getMessage(), $cartId);
        }

        if (!empty($parameters['fastcheckout']) && $parameters['fastcheckout'] === true) {
            $request->enableFastCheckout();
        }

        $request->setServiceId(Configuration::get('PAYNL_SERVICE_ID'));
        $request->setAmount($cart->getOrderTotal())->setCurrency($currency->iso_code);
        $request->setReturnurl($this->context->link->getModuleLink($this->name, 'finish', array(), true));
        $request->setExchangeUrl($this->context->link->getModuleLink($this->name, 'exchange', array(), true));
        $request->setPaymentMethodId($payment_option_id);

        $request->setTestmode(PayHelper::isTestMode());
        $request->setDescription(PayHelper::getPaymentDescription($cartId));
        $request->setReference($cart->id);
        $request->setStats((new PayNL\Sdk\Model\Stats)->setExtra1($cart->id)->setObject($this->helper->getObjectInfo($this)));

        $requestOrderData = new PayNL\Sdk\Model\Order();

        if (empty($parameters['fastcheckout']) || $parameters['fastcheckout'] !== true) {
            $request->setCustomer($this->addressHelper->getCustomer($cart, $this));

            $requestOrderData->setInvoiceAddress($this->addressHelper->getInvoiceAddress($cart));
            $requestOrderData->setDeliveryAddress($this->addressHelper->getDeliveryAddress($cart));
        }

        $requestOrderData->setProducts($this->_getProductData($cart));

        $request->setOrder($requestOrderData);

        if (!empty($parameters['terminalCode'])) {
            $request->setTerminal($parameters['terminalCode']);
        }

        if (!empty($parameters['issuerId'])) {
            $request->setPaymentInputData(['issuerId' => $parameters['issuerId']]);
        }

        if (Configuration::get('PAYNL_EXPIRE_TIME') && (int)Configuration::get('PAYNL_EXPIRE_TIME') > 0) {
            $request->setExpire($this->setExpireTime(Configuration::get('PAYNL_EXPIRE_TIME')));
        }

        try {
            $payTransaction = $request->start();
        } catch (Exception $e) {
            $this->helper->payLog(
              'startPayment',
              'Starting new payment failed: ' . $cartTotal . '. Fee: ' . $iPaymentFee . ' Currency (cart): ' . $currency->iso_code . ' e:' . $e->getMessage(),
              $cartId
            );
            throw new Exception($e->getMessage(), $e->getCode());
        }

        $payTransactionId = $payTransaction->getOrderId();

        $this->helper->payLog('startPayment', 'Starting new payment with cart-total: ' . $cartTotal . '. Fee: ' . $iPaymentFee . ' Currency (cart): ' .
            $currency->iso_code, $cartId, $payTransactionId);

        Transaction::addTransaction($payTransactionId, $cart->id, $cart->id_customer, $payment_option_id, $cart->getOrderTotal());

        if ($this->shouldValidateOnStart($payment_option_id, $objPaymentMethod)) {
            $this->createPrestashopOrder($payment_option_id, $cartId, $cart, $paymentMethodSettings, $payTransactionId);
        } else {
            $this->helper->payLog('startPayment', 'Not pre-creating the order, waiting for payment.', $cartId, $payTransactionId);
        }

        return $payTransaction->getPaymentUrl();
    }

    public function createPrestashopOrder($payment_option_id, $cartId, $cart, $paymentMethodSettings, $payTransactionId = null, bool $payAtPickup = false)
    {
        $this->helper->payLog('startPayment', 'Pre-Creating order for pp : ' . $payment_option_id, $cartId, $payTransactionId);

        # Flush the package list, so the fee is added to it.
        $this->context->cart->getPackageList(true);

        $paymentMethodName = empty($paymentMethodSettings->name) ? 'PAY. Overboeking' : $paymentMethodSettings->name;

        $this->validateOrder($cart->id, $this->statusPending, 0, $paymentMethodName, null, array(), null, false, $cart->secure_key);

        $orderId = Order::getIdByCartId($cartId);
        $order = new Order($orderId);

        $orderPayment = new OrderPayment();
        $orderPayment->order_reference = $order->reference;
        $orderPayment->payment_method = $paymentMethodName;
        # De winkelier heeft deze regel nodig om de pinbetaling te starten.
        # Bij afhalen staat er eerst 0, want de klant heeft nog niets betaald.
        $orderPayment->amount = $payAtPickup ? 0 : $cart->getOrderTotal();
        $orderPayment->transaction_id = $payTransactionId;
        $orderPayment->id_currency = $cart->id_currency;
        $orderPayment->conversion_rate = (float) $order->conversion_rate;
        $orderPayment->save();
    }

    /**
     * @return array|false
     */
    public function retrievePayMethods()
    {
        $paymentMethodsFromPay = [];
        try {
            $config = $this->helper->getConfig();
            $slCode = trim((string)Configuration::get('PAYNL_SERVICE_ID'));
            if (empty($slCode)) {
                throw new Exception('empty sl');
            }

            $request = new PayNL\Sdk\Model\Request\ServiceGetConfigRequest($slCode);
            $request->setConfig($config);
            $service = $request->start();

            foreach ($service->getPaymentMethods() as $method) {
                $paymentMethodsFromPay[$method->getId()] = $method;
            }

            Configuration::updateValue('PAYNL_SERVICE_SECRET', json_encode([$slCode => trim($service->getSecret())]));
            Configuration::updateValue('PAYNL_CORES', json_encode(['dateSaved' => date('Y-m-d'), 'cores' => $service->getCores()]));
            Configuration::updateValue('PAYNL_TERMINALS', json_encode(['dateSaved' => date('Y-m-d'), 'terminals' => $service->getTerminals()]));
            Configuration::updateValue('PAYNL_ISSUERS', json_encode(['dateSaved' => date('Y-m-d'), 'issuers' => $service->getBanks()]));
        } catch (Exception $e) {
            return false;
        }
        return $paymentMethodsFromPay;
    }

    /**
     * @return array|false
     */
    public function syncPaymentMethods($paymentMethodsFromPay)
    {
        # First retrieve local saved payment methods
        $localMethods = [];
        $savedPaymentMethods = json_decode(Configuration::get('PAYNL_PAYMENTMETHODS'), true);

        if (is_array($savedPaymentMethods)) {
            foreach ($savedPaymentMethods as $_savedMethod) {
                unset($_savedMethod['payparts_secret']);
                $localMethods[$_savedMethod['id']] = $_savedMethod;
            }
        }

        if ($paymentMethodsFromPay === false) {
            foreach ($localMethods as &$_method) {
                $_method = (object)$_method;
            }
            $this->avMethods = $localMethods;
            return false;
        }

        # When new method is retrieved, save to local methods
        foreach ($paymentMethodsFromPay as $methodId => $method) {
            if (!isset($localMethods[$methodId])) {
                # New method
                $localMethods[$methodId] = $this->paymentMethodsHelper->getNewMethod($method);
            } else {
                # Make sure null or empty fields are filled with pay data
                $localMethods[$methodId] = $this->updateMethod($localMethods[$methodId], $method);
            }
        }

        # Remove local method, when not found in retrieved collection
        if (!empty($paymentMethodsFromPay)) {
            foreach ($localMethods as $k => &$_locMethod) {
                if (!isset($paymentMethodsFromPay[$_locMethod['id']])) {
                    unset($localMethods[$k]);
                }
            }
        }

        # Parsing for smarty template
        foreach ($localMethods as &$v) {
            $v = (object)$v;
        }

        $this->avMethods = $localMethods;

        Configuration::updateValue('PAYNL_PAYMENTMETHODS', json_encode($localMethods));

        return ['method' => $localMethods, 'pay_methods' => $paymentMethodsFromPay];
    }

    /**
     * @param $localMethod
     * @param \PayNL\Sdk\Model\Method $method
     * @return mixed
     */
    public function updateMethod($localMethod, \PayNL\Sdk\Model\Method $method)
    {
        $arr = [
          'id' => $method->getId(),
          'name' => $method->getName(),
          'name_en' => $method->getName('en_GB'),
          'name_nl' => $method->getName('nl_NL'),
          'name_de' => $method->getName('de_DE'),
          'description' => $method->getDescription(),
          'description_en' =>  $method->getDescription('en_GB'),
          'description_nl' => $method->getDescription('nl_NL'),
          'description_de' => $method->getDescription('de_DE'),
          'min_amount' => ($method->getMinAmount() / 100),
          'max_amount' => ($method->getMaxAmount() / 100),
          'image_path' => $method->getImage(),
          'bank_selection' => 'dropdown',
          'limit_carriers' => false,
          'allowed_carriers' => [],
          'create_order_on' => 'success',
          'payment_location' => 'direct',
          'payment_location_method' => []
        ];

        foreach ($arr as $fieldName => $methodValue) {
            if (!isset($localMethod[$fieldName]) || ($fieldName === 'image_path' && $localMethod[$fieldName] === '')) {
                $localMethod[$fieldName] = $methodValue;
            } else {
                # So, payment methods exists already exists locally, make sure minimum amount is not lower than pay-minumum
                if ($fieldName == 'min_amount' && $localMethod[$fieldName] < ($method->getMinAmount() / 100)) {
                    $localMethod['min_amount'] = ($method->getMinAmount() / 100);
                }
            }
        }
        return $localMethod;
    }

    /**
     * @param $payment_option_id
     * @return mixed|null
     */
    public function getPaymentMethod($payment_option_id)
    {
        $paymentMethods = json_decode((string) Configuration::get('PAYNL_PAYMENTMETHODS'));
        if (!is_array($paymentMethods) && !is_object($paymentMethods)) {
            return null;
        }

        foreach ($paymentMethods as $objPaymentOption) {
            if ($objPaymentOption->id == (int)$payment_option_id) {
                return $objPaymentOption;
            }
        }
        return null;
    }

    /**
     * @param Cart $cart
     * @param string $iFee_wt
     * @return void
     * @throws PrestaShopException
     * @throws PrestaShopDatabaseException
     */
    private function addPaymentFee(Cart $cart, $iFee_wt)
    {
        if ($iFee_wt <= 0) {
            return;
        }
        $this->createPaymentFeeProduct();
        $feeProduct = new Product(Configuration::get('PAYNL_FEE_PRODUCT_ID'), true);
        $cart->updateQty(1, Configuration::get('PAYNL_FEE_PRODUCT_ID'));
        $cart->save();
        $vatRate = $feeProduct->tax_rate;
        # if product doesn't exist, it assumes to have a tax rate 0
        if ($vatRate == 0) {
            foreach ($cart->getProducts() as $product) {
                if ($vatRate < $product['rate']) {
                    $vatRate = $product['rate'];
                }
            }
        }

        $iFee_wt = (float)number_format($iFee_wt, 2);
        $iFee = (float)number_format((float)$iFee_wt / (1 + ($vatRate / 100)), 2);
        $specific_price = new SpecificPrice();
        $specific_price->id_product = (int)$feeProduct->id;
        # chosen product id
        $specific_price->id_product_attribute = $feeProduct->getDefaultAttribute($feeProduct->id);
        $specific_price->id_cart = (int)$cart->id;
        $specific_price->id_shop = (int)$this->context->shop->id;
        $specific_price->id_currency = 0;
        $specific_price->id_country = 0;
        $specific_price->id_group = 0;
        $specific_price->id_customer = 0;
        $specific_price->from_quantity = 1;
        $specific_price->price = (float)$iFee;
        $specific_price->reduction_type = 'amount';
        $specific_price->reduction_tax = 1;
        $specific_price->reduction = 0;
        $specific_price->from = date("Y-m-d H:i:s", strtotime('-1 day'));
        $specific_price->to = date("Y-m-d H:i:s", strtotime('+1 week'));
        $specific_price->add();
    }

    /**
     * @param Cart $cart
     * @return \PayNL\Sdk\Model\Products
     */
    private function _getProductData(Cart $cart)
    {
        $collectionProducts = new PayNL\Sdk\Model\Products();

        foreach ($cart->getProducts(true) as $product) {
            $context = Context::getContext();
            $imageUrl = $context->link->getImageLink($product['link_rewrite'], $product['id_image'], 'large_default') ?: null;
            $productUrl = $context->link->getProductLink($product) ?: null;

            $vatPercentage = paynl_calc_vat_percentage(
                (float)$product['price_wt'],
                (float)$product['price_wt'] - (float)$product['price']
            );
            $collectionProducts->addProduct(
                new PayProduct(substr($product['id_product'], 0, 25), $product['name'], $product['price_wt'], null, PayProduct::TYPE_ARTICLE, $product['cart_quantity'], null, $vatPercentage, $imageUrl, $productUrl)
            );
        }

        $shippingCost_wt = $cart->getTotalShippingCost();
        $shippingCost = $cart->getTotalShippingCost(null, false);

        $vatPercentage = paynl_calc_vat_percentage($shippingCost_wt, ($shippingCost_wt - $shippingCost));

        $collectionProducts->addProduct(new PayProduct('shipping', $this->l('Shipping costs'), $shippingCost_wt, 'EUR', PayProduct::TYPE_SHIPPING, 1, null, $vatPercentage));

        $free_shipping_coupon_applied = false;
        $cartDetails = $cart->GetSummaryDetails();
        $discounts = (isset($cartDetails['discounts'])) ? $cartDetails['discounts'] : array();

        foreach ($discounts as $dId => $discount) {
            if ((!empty($discount['reduction_amount']) && $discount['reduction_amount'] > 0) || (!empty($discount['reduction_percent']) && $discount['reduction_percent'] > 0) || (!empty($discount['free_shipping']) && $discount['free_shipping'] === 1 && $free_shipping_coupon_applied === false)) {
                $discountValue = !empty($discount['value_real']) ? $discount['value_real'] : 0;
                $discountValueExclTax = !empty($discount['value_tax_exc']) ? $discount['value_tax_exc'] : 0;
                if ($discount['free_shipping'] === 1 && $free_shipping_coupon_applied === true) {
                    $discountValue -= $shippingCost_wt;
                    $discountValueExclTax -= $shippingCost;
                }
                if ($discountValue > 0) {
                    $vatPercentage = paynl_calc_vat_percentage($discountValue, $discountValue - $discountValueExclTax);
                    $desc = !empty($discount['description']) ? $discount['description'] : 'DISCOUNT';
                    $collectionProducts->addProduct(
                        new PayProduct(trim(substr('D' . ($dId + 1) .  $discount['code'], 0, 25)), $desc, -$discountValue, 'EUR', PayProduct::TYPE_DISCOUNT, 1, null, $vatPercentage)
                    );
                    if ($discount['free_shipping'] === 1) {
                        $free_shipping_coupon_applied = true;
                    }
                }
            }
        }

        return $collectionProducts;
    }





    /**
     * @return array
     */
    public function getLanguages()
    {
        return array(
          array(
            'language_id' => 'nl',
            'label' => $this->l('Dutch')
          ),
          array(
            'language_id' => 'en',
            'label' => $this->l('English')
          ),
          array(
            'language_id' => 'es',
            'label' => $this->l('Spanish')
          ),
          array(
            'language_id' => 'it',
            'label' => $this->l('Italian')
          ),
          array(
            'language_id' => 'fr',
            'label' => $this->l('French')
          ),
          array(
            'language_id' => 'de',
            'label' => $this->l('German')
          ),
          array(
            'language_id' => 'cart',
            'label' => $this->l('Webshop language')
          ),
          array(
            'language_id' => 'auto',
            'label' => $this->l('Automatic (Browser language)')
          ),
        );
    }

    /**
     * @param integer $payment_option_id
     * @param object $objPaymentMethod
     *
     * @return boolean
     */
    public function shouldValidateOnStart($payment_option_id, $objPaymentMethod)
    {
        if (($payment_option_id == PaymentMethod::METHOD_OVERBOEKING) || (isset($objPaymentMethod->create_order_on) && $objPaymentMethod->create_order_on == 'start')) {
            return true;
        }
        return false;
    }

    /**
     * This method handles the module's configuration page
     * @return string The page's HTML content
     */
    public function getContent()
    {
        $this->payConnection->setConnectionStatus(true);

        if (!class_exists('\PayNL\Sdk\Application\Application')) {
            $this->adminDisplayWarning($this->l('Cannot find Pay. SDK.'));
            return false;
        }
        $processingHtml = '';

        if (Tools::isSubmit('btnSubmit')) {
            $postErrors = [];

            if (!Tools::getValue('PAYNL_API_TOKEN') && empty(Configuration::get('PAYNL_API_TOKEN'))) {
                $postErrors[] = $this->l('API token is required.');
            }
            if (!Tools::getValue('PAYNL_SERVICE_ID')) {
                $postErrors[] = $this->l('Sales location is required');
            }
            if (!Tools::getValue('PAYNL_TOKEN_CODE')) {
                $postErrors[] = $this->l('Token code is required');
            }

            foreach ($postErrors as $err) {
                $this->adminDisplayWarning($err);
            }

            # Either way, save the settings...
            $processingHtml = $this->validateAndProcessSubmit();
        }

        $payMethods = $this->retrievePayMethods();
        try {
            $arrResult = $this->syncPaymentMethods($payMethods);
            if (empty($arrResult)) {
                $this->payConnection->setConnectionStatus(false)->setConnectionErrorMessage('Failed to connect with Pay. - Please check your credentials.');
            }
        } catch (\Exception  $e) {
            $this->adminDisplayWarning($e->getMessage());
        }

        if ($payMethods === false) {
            return $processingHtml . $this->renderAccountSettingsForm();
        }

        $cards = $this->avMethods[PaymentMethod::METHOD_CREDITCARDS_GROUPED] ?? null;
        if (!empty($cards->enabled) && !empty($cards->payparts) && PayHelper::getServiceSecret() === '') {
            $this->adminDisplayWarning($this->l('Pay.Parts is unavailable because the sales location secret is missing. Standard credit card checkout will be used.'));
        }

        return $processingHtml . $this->renderAccountSettingsForm() . $this->renderPaymentMethodsForm() . $this->renderFeatureRequest();
    }

    /**
     * @return false|string
     */
    private function renderFeatureRequest()
    {
        $this->context->controller->addJs($this->_path . 'views/js/jquery-ui/jquery-ui.js');
        $this->context->controller->addCss($this->_path . 'css/admin523.css');

        $this->smarty->assign(array(
          'ajaxURL' => $this->context->link->getModuleLink($this->name, 'ajax', array(), true),
          'paynl_ajax_csrf_token' => PayHelper::getAdminAjaxCsrfToken($this->context->cookie),
        ));
        return $this->display(__FILE__, 'admin_featurerequest.tpl');
    }

    /**
     * @return string
     */
    protected function validateAndProcessSubmit()
    {
        if (Tools::isSubmit('btnSubmit')) {
            Configuration::updateValue('PAYNL_API_TOKEN', Tools::getValue('PAYNL_API_TOKEN'));
            Configuration::updateValue('PAYNL_SERVICE_ID', Tools::getValue('PAYNL_SERVICE_ID'));
            Configuration::updateValue('PAYNL_TOKEN_CODE', Tools::getValue('PAYNL_TOKEN_CODE'));
            Configuration::updateValue('PAYNL_TEST_MODE', Tools::getValue('PAYNL_TEST_MODE'));
            Configuration::updateValue('PAYNL_FAILOVER_GATEWAY', Tools::getValue('PAYNL_FAILOVER_GATEWAY'));
            Configuration::updateValue('PAYNL_CUSTOM_FAILOVER_GATEWAY', Tools::getValue('PAYNL_CUSTOM_FAILOVER_GATEWAY'));
            Configuration::updateValue('PAYNL_VALIDATION_DELAY', Tools::getValue('PAYNL_VALIDATION_DELAY'));
            Configuration::updateValue('PAYNL_PAYLOGGER', Tools::getValue('PAYNL_PAYLOGGER'));
            Configuration::updateValue('PAYNL_DESCRIPTION_PREFIX', Tools::getValue('PAYNL_DESCRIPTION_PREFIX'));
            Configuration::updateValue('PAYNL_CORE', Tools::getValue('PAYNL_CORE'));
            Configuration::updateValue('PAYNL_PAYMENTMETHODS', Tools::getValue('PAYNL_PAYMENTMETHODS'));
            Configuration::updateValue('PAYNL_LANGUAGE', Tools::getValue('PAYNL_LANGUAGE'));
            Configuration::updateValue('PAYNL_SHOW_IMAGE', Tools::getValue('PAYNL_SHOW_IMAGE'));
            Configuration::updateValue('PAYNL_STANDARD_STYLE', Tools::getValue('PAYNL_STANDARD_STYLE'));
            Configuration::updateValue('PAYNL_AUTO_CAPTURE', Tools::getValue('PAYNL_AUTO_CAPTURE'));
            Configuration::updateValue('PAYNL_TEST_IPADDRESS', Tools::getValue('PAYNL_TEST_IPADDRESS'));
            Configuration::updateValue('PAYNL_EXPIRE_TIME', preg_replace('/\D/', '', Tools::getValue('PAYNL_EXPIRE_TIME')));
            Configuration::updateValue('PAYNL_AUTO_VOID', Tools::getValue('PAYNL_AUTO_VOID'));
            Configuration::updateValue('PAYNL_AUTO_FOLLOW_PAYMENT_METHOD', Tools::getValue('PAYNL_AUTO_FOLLOW_PAYMENT_METHOD'));
            Configuration::updateValue('PAYNL_SDK_CACHING', Tools::getValue('PAYNL_SDK_CACHING'));
            Configuration::updateValue('PAYNL_RENEWCART', Tools::getValue('PAYNL_RENEWCART'));
        }
        return $this->displayConfirmation($this->l('Settings updated'));
    }

    /**
     * @return string
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function renderAccountSettingsForm()
    {
        $fields_form = $this->formHelper->getAccountFields($this);

        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $lang = new Language((int)Configuration::get('PS_LANG_DEFAULT'));
        $helper->default_form_language = $lang->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') ? Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') : 0;
        if (property_exists($this, 'fields_form')) {
            $this->fields_form = array();
        }
        $helper->id = (int)Tools::getValue('id_carrier');
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'btnSubmit';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false) . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->tpl_vars = array(
          'fields_value' => $this->formHelper->getConfigFields($this),
          'languages' => $this->context->controller->getLanguages(),
          'id_language' => $this->context->language->id
        );

        return $helper->generateForm(array($fields_form));
    }

    /**
     * @return string
     */
    public function renderPaymentMethodsForm()
    {
        $this->context->controller->addJs($this->_path . 'views/js/jquery-ui/jquery-ui.js');
        $this->context->controller->addJs($this->_path . 'views/js/select2.min.js');
        $this->context->controller->addCss($this->_path . 'views/css/select2.min.css');
        $this->context->controller->addCss($this->_path . 'css/admin523.css');

        # Setting vars that might not exist after updating an old version.
        foreach ($this->avMethods as &$v) {
            if (!isset($v->create_order_on)) {
                $v->create_order_on = 'start';
            }
            if (!isset($v->image_path)) {
                $v->image_path = '';
            }

            $this->logoHelper->saveLogo($v->image_path);
            $v->logo = $this->logoHelper->getLogo($v->image_path);
        }

        $this->smarty->assign(array(
          'available_countries' => $this->getCountries(),
          'available_carriers' => $this->getCarriers(),
          'languages' => Language::getLanguages(true),
          'paymentmethods' => $this->avMethods,
          'showExternalLogoList' => [PaymentMethod::METHOD_GIVACARD],
          'showCreateOrderOnList' => [PaymentMethod::METHOD_PAYPAL],
          'showFastcheckoutOptionsIdeal' => [PaymentMethod::METHOD_IDEAL],
          'showIssuerSelection' => [PaymentMethod::METHOD_METJEBANK],
          'showPayPartsOptions' => [PaymentMethod::METHOD_CREDITCARDS_GROUPED],
          'showCreateOrderOnList' => [PaymentMethod::METHOD_PAYPAL],
          'showPaymentLocationList' => [PaymentMethod::METHOD_INSTORE, PaymentMethod::METHOD_PIN]
        ));

        return $this->display(__FILE__, 'admin_paymentmethods.tpl');
    }

    /**
     * @return array
     */
    public function getCarriers()
    {
        return Carrier::getCarriers($this->context->language->id, true);
    }

    /**
     * @return array
     */
    public function getCountries()
    {
        return Country::getCountries($this->context->language->id, true);
    }

    /**
     * @param int $time
     * @return string
     */
    public function setExpireTime(int $time)
    {
        $expireTime = '';

        if (!empty($time) && is_numeric($time)) {
            $offsetTime = $time * 60;

            $expireTime = date('c', time() + $offsetTime);
        }

        return $expireTime;
    }
}
