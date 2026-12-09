<?php

use PayNL\Sdk\Model\Request\TransactionRefundRequest;
use PayNL\Sdk\Model\Request\OrderCaptureRequest;
use PayNL\Sdk\Exception\PayException;
use PaynlPaymentMethods\PrestaShop\PayHelper;
use PaynlPaymentMethods\PrestaShop\PaymentMethod;
use PaynlPaymentMethods\PrestaShop\Transaction;

class PaynlPaymentMethodsAjaxModuleFrontController extends ModuleFrontController
{

    private function isCsrfTokenValid(): bool
    {
        $expectedToken = PayHelper::getAdminAjaxCsrfToken();
        $submittedToken = Tools::getValue('csrf_token');

        return $expectedToken !== '' && is_string($submittedToken) && hash_equals($expectedToken, $submittedToken);
    }

    /**
     * @return void
     */
    public function init(): void
    {
        parent::init();

        if (!$this->isAdminSessionValid()) {
            header('HTTP/1.1 403 Forbidden');
            $this->errors[] = $this->module->l('Access Denied: You do not have permission to access this page.');
            $this->redirectWithNotifications('index.php');
            exit();
        }
    }

    private function isAdminSessionValid(): bool
    {
        $cookie = new Cookie('psAdmin');

        return (int) $cookie->id_employee > 0
            && !empty($cookie->passwd)
            && Employee::checkPassword((int) $cookie->id_employee, $cookie->passwd)
            && $cookie->isSessionAlive()
            && (!Configuration::get('PS_COOKIE_CHECKIP') || (int) $cookie->remote_addr === (int) ip2long(Tools::getRemoteAddr()));
    }

    /**
     * @return void
     */
    public function initContent(): void
    {
        if (!$this->isCsrfTokenValid()) {
            header('HTTP/1.1 403 Forbidden');
            $this->returnResponse(false, 0, 'Invalid CSRF token');
        }

        $callType = (string) Tools::getValue('calltype');
        $method = $this->getAllowedMethod($callType);

        if (!$method) {
            $this->returnResponse(false, 0, 'Invalid action');
        }

        if ($method === 'processFeatureRequest') {
            $this->processFeatureRequest($this->module, (string) Tools::getValue('email'), (string) Tools::getValue('message'));
            return;
        }

        $prestaOrderId = (int) Tools::getValue('prestaorderid');
        $amount = (float) Tools::getValue('amount');
        $module = $this->module;
        $helper = new PayHelper();

        try {
            $order = new Order($prestaOrderId);
            if (empty($order->id)) {
                throw new Exception('Order not found');
            }

            $employee = new Employee((int) (new Cookie('psAdmin'))->id_employee);
            if (!Validate::isLoadedObject($employee) || !$employee->hasAuthOnShop((int) $order->id_shop)) {
                http_response_code(403);
                $this->returnResponse(false, 0, 'Access denied to the order shop');
            }

            if ($order->module !== $module->name) {
                http_response_code(403);
                $this->returnResponse(false, 0, 'Order does not belong to the PAY module');
            }

            $paymentCollection = $order->getOrderPayments();
            $orderPayment = reset($paymentCollection);
            $transactionId = (string) ($orderPayment->transaction_id ?? '');
            if ($transactionId !== '') {
                $transaction = Transaction::get($transactionId);
                if (!$transaction || (int) $transaction['cart_id'] !== (int) $order->id_cart
                    || (int) $transaction['customer_id'] !== (int) $order->id_customer
                ) {
                    http_response_code(403);
                    $this->returnResponse(false, 0, 'PAY transaction does not match the order');
                }
            } elseif (!$orderPayment || $callType !== 'pintransaction' || !in_array($order->payment, ['PIN', 'InStore payment'], true)) {
                $this->returnResponse(false, 0, 'No PAY transaction found for this order');
            }

            $currency = new Currency((int) $orderPayment->id_currency);
            $strCurrency = $currency->iso_code;

            $this->$method($prestaOrderId, $amount, $order, $transactionId, $strCurrency, $module);
        } catch (Exception $e) {
            $helper->payLog('Capture', "Failed trying to {$callType} {$amount} on ps-order id {$prestaOrderId}. Error: " . $e->getMessage());
            $this->returnResponse(false, 0, 'Could not find order');
        }
    }

    private function getAllowedMethod(string $callType): ?string
    {
        return [
            'feature_request' => 'processFeatureRequest',
            'refund' => 'processRefund',
            'capture' => 'processCapture',
            'pintransaction' => 'processPintransaction',
            'retourpin' => 'processRetourpin',
        ][$callType] ?? null;
    }


    /**
     * @param int $prestaOrderId
     * @param float $amount
     * @param $order
     * @param string $transactionId
     * @param string $strCurrency
     * @param $module
     * @return void
     */
    public function processRefund(int $prestaOrderId, float $amount, $order, string $transactionId, string $strCurrency, $module): void
    {
        $cartId = (int)$order->id_cart ?: null;
        $helper = new PayHelper();
        $helper->payLog('Refund', "Trying to refund {$amount} {$strCurrency} on order {$prestaOrderId}", $cartId, $transactionId);

        try {
            $request = new TransactionRefundRequest($transactionId, $amount, $strCurrency);
            $request->setConfig($helper->getConfig());
            $refund = $request->start();

            $helper->payLog('Refund', 'Refund success: ' . $refund->getDescription(), $cartId, $transactionId);
            $this->returnResponse(true, $refund->getAmountRefunded()->getValue(), 'successfully_refunded');
        } catch (PayException $e) {
            $helper->payLog('Refund', 'Refund failed: ' . $e->getMessage(), $cartId, $transactionId);
            $this->returnResponse(false, 0, 'could_not_process_refund');
        }
    }

    /**
     * @param int $prestaOrderId
     * @param float $amount
     * @param $order
     * @param string $transactionId
     * @param string $strCurrency
     * @param $module
     * @return void
     */
    public function processCapture(int $prestaOrderId, float $amount, $order, string $transactionId, string $strCurrency, $module): void
    {
        $cartId = (int)$order->id_cart ?: null;
        $helper = new PayHelper();
        $helper->payLog('Capture', "Trying to capture {$amount} {$strCurrency} on order {$prestaOrderId}", $cartId, $transactionId);

        try {
            $request = new OrderCaptureRequest($transactionId, $amount);
            $request->setConfig($helper->getConfig());
            $capture = $request->start();

            $helper->payLog('Capture', 'Capture success: ' . $capture->getDescription(), $cartId, $transactionId);
            $this->returnResponse(true, $capture->getAmount(), 'successfully_captured');
        } catch (PayException $e) {
            $helper->payLog('Capture', 'Capture failed: ' . $e->getMessage(), $cartId, $transactionId);
            $this->returnResponse(false, 0, 'could_not_process_capture');
        }
    }

    /**
     * @param int $prestaOrderId
     * @param float $amount
     * @param $order
     * @param string $transactionId
     * @param string $strCurrency
     * @param $module
     * @return void
     */
    public function processPintransaction(int $prestaOrderId, float $amount, $order, string $transactionId, string $strCurrency, $module): void
    {
        $cartId = (int)$order->id_cart ?: null;
        $returnUrl = Tools::getValue('returnurl');
        $terminalCode = Tools::getValue('terminalcode', '');
        $helper = new PayHelper();
        $helper->payLog('Pintransaction', 'Trying to start a pin transaction from the admin ' . $amount . ' ' . $strCurrency . ' on prestashop-order id ' . $prestaOrderId, $cartId, $transactionId);

        try {
            if (empty($returnUrl)) {
                throw new \Exception('Return URL is empty');
            }
            $pinTransaction = new PayNL\Sdk\Model\Request\OrderCreateRequest();
            $pinTransaction->setConfig($helper->getConfig());
            $context = $module->getContext();

            $pinTransaction->setServiceId(Configuration::get('PAYNL_SERVICE_ID'));
            $pinTransaction->setPaymentMethodId(PaymentMethod::METHOD_PIN);
            $pinTransaction->setAmount($amount);
            $pinTransaction->setCurrency($strCurrency);
            $pinTransaction->setReturnurl($returnUrl);
            $pinTransaction->setExchangeUrl($context->link->getModuleLink($module->name, 'exchange', array(), true));
            $pinTransaction->setTerminal($terminalCode);
            $pinTransaction->setDescription($prestaOrderId);
            $pinTransaction->setReference($cartId);
            $pinTransaction->setStats((new PayNL\Sdk\Model\Stats)->setExtra1($prestaOrderId)->setObject(($helper->getObjectInfo($module))));

            $payTransaction = $pinTransaction->start();

            $cart = new Cart((int)$cartId);

            $payOrderId = $payTransaction->getOrderId();
            Transaction::addTransaction($payOrderId, $cartId, $cart->id_customer, PaymentMethod::METHOD_PIN, $cart->getOrderTotal());

            $helper->payLog('Pintransaction', 'Pin transaction in admin started with succes', $cartId, $payOrderId);
            $bResult = true;
            $message = 'successfully_pin';
            $url = $payTransaction->getPaymentUrl();
        } catch (\Throwable $e) {
            $bResult = false;
            $helper->payLog('Pintransaction', 'Pin transaction in admin failed: ' . $e->getMessage(), $cartId, $payOrderId);
            $message = 'Pin transaction in admin failed: ' . $e->getMessage();
        }

        $this->returnResponse($bResult, null, $message, $url ?? '');
    }

    /**
     * @param int $prestaOrderId
     * @param float $amount
     * @param $order
     * @param string $transactionId
     * @param string $strCurrency
     * @param $module
     * @return void
     */
    public function processRetourpin(int $prestaOrderId, float $amount, $order, string $transactionId, string $strCurrency, $module): void
    {
        $cartId = (int)$order->id_cart ?: null;
        $helper = new PayHelper();
        $returnUrl = Tools::getValue('returnurl');
        $terminalCode = Tools::getValue('terminalcode');
        $context = $module->getContext();

        $helper->payLog('Retourpin', "Initiating retourpin for order {$prestaOrderId}: {$amount} {$strCurrency}", $cartId, $transactionId);

        try {
            $retourpin = new PayNL\Sdk\Model\Request\OrderCreateRequest();
            $retourpin->setConfig($helper->getConfig())
                ->setServiceId(Configuration::get('PAYNL_SERVICE_ID'))
                ->setPaymentMethodId(PaymentMethod::METHOD_RETOURPIN)
                ->setAmount($amount)
                ->setCurrency($strCurrency)
                ->setReturnurl($returnUrl)
                ->setExchangeUrl($context->link->getModuleLink($module->name, 'exchange', [], true))
                ->setTerminal($terminalCode)
                ->setDescription((string) $prestaOrderId)
                ->setReference((string) $prestaOrderId)
                ->setStats((new PayNL\Sdk\Model\Stats())->setExtra1((string) $prestaOrderId)->setObject($helper->getObjectInfo($module)));

            $transaction = $retourpin->start();
            $helper->payLog('Retourpin', 'Retourpin started successfully', $cartId, $transactionId);
            $this->returnResponse(true, '', '', $transaction->getPaymentUrl());
        } catch (Exception $e) {
            $helper->payLog('Retourpin', 'Retourpin failed: ' . $e->getMessage(), $cartId, $transactionId);
            $this->returnResponse(false, '', 'could_not_process_retourpin');
        }
    }

    /**
     * @param $result
     * @param $amountRefunded
     * @param string $message
     * @param $url
     * @return void
     */
    private function returnResponse($result, $amountRefunded = '', string $message = '', $url = null): void
    {
        header('Content-Type: application/json;charset=UTF-8');

        echo json_encode([
            'success' => $result,
            'amountrefunded' => $amountRefunded,
            'message' => $message,
            'url' => $url
        ]);
        exit();
    }

    /**
     * @param $module
     * @param string $email
     * @param string $message
     * @return void
     */
    public function processFeatureRequest($module, string $email = '', string $message = ''): void
    {
        $helper = new PayHelper();
        try {
            $message_HTML = '<p>A client has sent a feature request via Prestashop.</p><br/>';
            if (!empty($email)) {
                $message_HTML .= '<p>Email: ' . htmlspecialchars($email) . '</p>';
            }
            $message_HTML .= '<p>Message:<br/><p style="border:solid 1px #ddd; padding:5px;">' . nl2br(htmlspecialchars($message)) . '</p></p>';
            $message_HTML .= '<p>Plugin version: ' . $module->version . '</p>';
            $message_HTML .= '<p>Prestashop version: ' . _PS_VERSION_ . '</p>';
            $message_HTML .= '<p>PHP version: ' . phpversion() . '</p>';

            Mail::Send(
                (int) Configuration::get('PS_LANG_DEFAULT'),
                'reply_msg',
                'Feature Request - Prestashop',
                [
                    '{firstname}' => 'Pay.',
                    '{lastname}' => 'Plugin Team',
                    '{reply}' => $message_HTML
                ],
                'webshop@pay.nl',
                'Pay. Plugins'
            );

            $this->returnResponse(true, 0, 'successfully_sent');
        } catch (Exception $e) {
            $helper->payLog('FeatureRequest', 'Failed: ' . $e->getMessage());
            $this->returnResponse(false, 0, 'error');
        }
    }
}
