<?php

use PayNL\Sdk\Config\Config;
use PayNL\Sdk\Model\Address as PayAddress;
use PayNL\Sdk\Model\Amount;
use PayNL\Sdk\Model\Customer as PayCustomer;
use PayNL\Sdk\Model\Order as PayOrder;
use PayNL\Sdk\Model\Product;
use PayNL\Sdk\Model\Request\PayPartsSessionCreateRequest;
use PaynlPaymentMethods\PrestaShop\PayHelper;
use PaynlPaymentMethods\PrestaShop\PaymentMethod;
use PaynlPaymentMethods\PrestaShop\Transaction;
use PaynlPaymentMethods\PrestaShop\Helpers\AddressHelper;

class PaynlPaymentMethodsPaypartsModuleFrontController extends ModuleFrontController
{
    /**
     * @return void
     */
    public function postProcess()
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            http_response_code(405);
            $this->returnJson(['success' => false, 'error' => 'POST required']);
        }

        $csrfToken = $_POST['csrf_token'] ?? null;
        if (!is_string($csrfToken) || !hash_equals(PayHelper::getPayPartsCsrfToken(), $csrfToken)) {
            http_response_code(403);
            $this->returnJson(['success' => false, 'error' => 'Invalid CSRF token']);
        }

        $action = (string)Tools::getValue('action');

        if ($action === 'session') {
            $this->createSession();
            return;
        }

        if ($action === 'createOrder') {
            $this->createOrder();
            return;
        }

        if ($action === 'linkTransaction') {
            $this->linkTransaction();
            return;
        }

        $this->returnJson(['success' => false, 'error' => 'Invalid action']);
    }

    /**
     * @return void
     */
    private function createSession(): void
    {
        try {
            $cart = $this->context->cart;
            if (!$cart || !$cart->id) {
                throw new Exception('Cart not found');
            }

            $settings = PaymentMethod::getPaymentMethodSettings(PaymentMethod::METHOD_CREDITCARDS_GROUPED);
            if (!PaymentMethod::isPayPartsEnabled(PaymentMethod::METHOD_CREDITCARDS_GROUPED)) {
                throw new Exception('PayParts is not available.');
            }

            $secret = isset($settings->payparts_secret) ? trim((string)$settings->payparts_secret) : '';
            if ($secret === '') {
                throw new Exception('PayParts secret is not configured.');
            }

            $serviceId = trim((string)Configuration::get('PAYNL_SERVICE_ID'));
            if ($serviceId === '') {
                throw new Exception('Sales Location is not configured.');
            }

            $currency = new Currency((int)$cart->id_currency);
            $customer = new Customer((int)$cart->id_customer);
            $invoiceAddress = new Address((int)$cart->id_address_invoice);
            $deliveryAddress = new Address((int)$cart->id_address_delivery);
            $invoiceCountry = new Country((int)$invoiceAddress->id_country);
            $deliveryCountry = new Country((int)$deliveryAddress->id_country);

            $invoiceStreet = paynl_split_address(trim($invoiceAddress->address1 . ' ' . $invoiceAddress->address2));
            $deliveryStreet = paynl_split_address(trim($deliveryAddress->address1 . ' ' . $deliveryAddress->address2));

            $addressHelper = new AddressHelper();
            $payCustomer = $addressHelper->getCustomer($cart, $this->module);

            $apiUrl = PayPartsSessionCreateRequest::API_URL;
            $returnUrl = $this->context->link->getModuleLink($this->module->name, 'finish', [], true);
            $exchangeUrl = $this->context->link->getModuleLink($this->module->name, 'exchange', [], true);

            $totalCents = (int)round($cart->getOrderTotal(true, Cart::BOTH) * 100);
            if ($totalCents < 1) {
                throw new Exception('Cart total must be greater than 0');
            }

            $phone = trim((string)($invoiceAddress->phone ?: $invoiceAddress->phone_mobile));
            $locale = $payCustomer->getLocale() ?: 'nl_NL';
            $locale = str_replace('-', '_', $locale);

            $sessionCustomer = new PayCustomer();
            $sessionCustomer->setLocale($locale);
            $sessionCustomer->setFirstName((string)$invoiceAddress->firstname);
            $sessionCustomer->setLastName((string)$invoiceAddress->lastname);
            $sessionCustomer->setEmail((string)$customer->email);
            if ($phone !== '') {
                $sessionCustomer->setPhone($phone);
            }

            $order = new PayOrder();
            $order->setCountryCode((string)$invoiceCountry->iso_code);
            $order->setDeliveryAddress($this->buildAddress($deliveryAddress, $deliveryStreet, $deliveryCountry));
            $order->setInvoiceAddress($this->buildAddress($invoiceAddress, $invoiceStreet, $invoiceCountry));
            foreach ($this->getProducts($cart, (string)$currency->iso_code) as $product) {
                $order->addProduct($product);
            }

            $config = new Config();
            $config->setUsername($serviceId);
            $config->setPassword($secret);

            $request = new PayPartsSessionCreateRequest();
            $request->setConfig($config);
            $request->setReturnUrl($returnUrl);
            $request->setExchangeUrl($exchangeUrl);
            $request->setAmount(Amount::fromCents($totalCents, (string)$currency->iso_code));
            $request->setDescription(PayHelper::getPaymentDescription($cart->id));
            $request->setReference((string)$cart->id);
            $request->setExpire(gmdate('Y-m-d\TH:i:s\Z', strtotime('+1 hour')));
            $request->setCustomer($sessionCustomer);
            $request->setOrder($order);

            $data = $request->getBodyParameters();
            $response = $request->start();
            PayHelper::storePayPartsSession($cart, $response->getSessionId());

            $this->returnJson([
                'success' => true,
                'data' => [
                    'sessionToken' => $response->getSessionToken(),
                ],
            ]);
        } catch (Throwable $e) {
            (new PayHelper())->payLog('paypartsSession', $e->getMessage(), $this->context->cart->id ?? null);
            $payload = ['success' => false, 'error' => $e->getMessage()];
            if (PayHelper::isTestMode() && isset($data) && is_array($data)) {
                $payload['startData'] = $data;
                $payload['apiUrl'] = $apiUrl ?? null;
            }
            $this->returnJson($payload);
        }
    }

    /**
     * @param Address $address
     * @param array $streetParts
     * @param Country $country
     * @return PayAddress
     */
    private function buildAddress(Address $address, array $streetParts, Country $country): PayAddress
    {
        $payAddress = new PayAddress();
        $payAddress->setFirstName((string)$address->firstname);
        $payAddress->setLastName((string)$address->lastname);
        $payAddress->setStreetName((string)($streetParts['street'] ?: $address->address1));
        $payAddress->setZipCode((string)$address->postcode);
        $payAddress->setCity((string)$address->city);
        $payAddress->setCountryCode((string)$country->iso_code);

        $streetNumber = trim((string)($streetParts['number'] ?? ''));
        if ($streetNumber !== '') {
            $payAddress->setStreetNumber($streetNumber);
        }

        return $payAddress;
    }

    /**
     * @return void
     */
    private function createOrder(): void
    {
        try {
            $cart = $this->context->cart;
            if (!$cart || !$cart->id || $cart->nbProducts() < 1) {
                throw new Exception('Cart is empty or not found');
            }

            if ($cart->id_customer == 0 || $cart->id_address_delivery == 0 || $cart->id_address_invoice == 0) {
                throw new Exception('Cart is incomplete');
            }

            $sessionId = PayHelper::getPayPartsSessionId($cart);

            if (!Transaction::get($sessionId)) {
                Transaction::addTransaction(
                    $sessionId,
                    $cart->id,
                    $cart->id_customer,
                    PaymentMethod::METHOD_CREDITCARDS_GROUPED,
                    $cart->getOrderTotal()
                );
            }

            $settings = PaymentMethod::getPaymentMethodSettings(PaymentMethod::METHOD_CREDITCARDS_GROUPED);
            if (PayHelper::isTestMode() || ($settings && isset($settings->create_order_on) && $settings->create_order_on === 'start')) {
                $orderId = Order::getIdByCartId($cart->id);
                if (empty($orderId)) {
                    $this->module->createPrestashopOrder(
                        PaymentMethod::METHOD_CREDITCARDS_GROUPED,
                        $cart->id,
                        $cart,
                        $settings,
                        $sessionId
                    );
                }
            }

            $redirectUrl = null;
            if (PayHelper::isTestMode()) {
                $redirectUrl = $this->context->link->getPageLink('order-confirmation', true, null, [
                    'id_cart' => (int)$cart->id,
                    'id_module' => (int)$this->module->id,
                    'key' => $cart->secure_key,
                ]);
            }

            $this->returnJson([
                'success' => true,
                'reference' => (string)$cart->id,
                'redirectUrl' => $redirectUrl,
            ]);
        } catch (Throwable $e) {
            (new PayHelper())->payLog('paypartsCreateOrder', $e->getMessage(), $this->context->cart->id ?? null);
            $this->returnJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @return void
     */
    private function linkTransaction(): void
    {
        try {
            $cart = $this->context->cart;
            $payOrderId = (string)Tools::getValue('orderId');

            if (!$cart || !$cart->id || $payOrderId === '') {
                throw new Exception('Cart and orderId are required');
            }

            $sessionId = PayHelper::getPayPartsSessionId($cart);

            $transaction = Transaction::get($sessionId) ?: Transaction::get($payOrderId);
            $storedId = (string)($transaction['transaction_id'] ?? '');

            try {
                $payOrder = $this->module->getPayOrder($payOrderId);
                $orderUuid = $payOrder->getUuid() !== '' ? $payOrder->getUuid() : $payOrder->getId();
            } catch (Throwable $e) {
                $payOrder = null;
                $orderUuid = '';
            }

            if (empty($transaction)
                || $payOrder === null
                || (int)$transaction['cart_id'] !== (int)$cart->id
                || (int)$transaction['customer_id'] !== (int)$cart->id_customer
                || (int)$transaction['payment_option_id'] !== PaymentMethod::METHOD_CREDITCARDS_GROUPED
                || $orderUuid !== $sessionId
                || (string)$payOrder->getReference() !== (string)$cart->id
                || ($storedId !== $sessionId && $storedId !== $payOrderId)
            ) {
                throw new Exception('Transaction not found');
            }

            if ($storedId !== $payOrderId && !Transaction::updateTransactionId($storedId, $payOrderId)) {
                throw new Exception('Failed to link transaction');
            }

            $this->returnJson([
                'success' => true,
                'orderId' => $payOrderId,
            ]);
        } catch (Throwable $e) {
            (new PayHelper())->payLog('paypartsLinkTransaction', $e->getMessage(), $this->context->cart->id ?? null);
            $this->returnJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param Cart $cart
     * @param string $currencyIso
     * @return Product[]
     */
    private function getProducts(Cart $cart, string $currencyIso): array
    {
        $products = [];

        foreach ($cart->getProducts(true) as $index => $product) {
            $qty = max(1, (int)$product['cart_quantity']);
            $priceInc = (float)$product['price_wt'];
            $priceEx = (float)$product['price'];
            $vatPercentage = $priceEx > 0 ? (int)round((($priceInc - $priceEx) / $priceEx) * 100) : 0;

            $payProduct = new Product();
            $payProduct->setId(empty($product['id_product']) ? 'p' . $index : (string)$product['id_product']);
            $payProduct->setDescription((string)$product['name']);
            $payProduct->setQuantity($qty);
            $payProduct->setPrice(Amount::fromCents((int)round($priceInc * 100), $currencyIso));
            $payProduct->setVatPercentage($vatPercentage);
            $payProduct->setType(Product::TYPE_ARTICLE);
            $products[] = $payProduct;
        }

        $cartDetails = $cart->getSummaryDetails();
        $discounts = $cartDetails['discounts'] ?? [];
        foreach ($discounts as $discount) {
            $discountValue = !empty($discount['value_real']) ? (float)$discount['value_real'] : 0;
            if ($discountValue <= 0) {
                continue;
            }

            $payProduct = new Product();
            $payProduct->setId((string)($discount['code'] ?? 'discount'));
            $payProduct->setDescription((string)($discount['description'] ?? $discount['code'] ?? 'DISCOUNT'));
            $payProduct->setQuantity(1);
            $payProduct->setPrice(Amount::fromCents((int)round($discountValue * 100), $currencyIso));
            $payProduct->setVatPercentage(0);
            $payProduct->setType(Product::TYPE_DISCOUNT);
            $products[] = $payProduct;
        }

        $shippingInc = (float)$cart->getTotalShippingCost(null, true);
        if ($shippingInc > 0) {
            $shippingEx = (float)$cart->getTotalShippingCost(null, false);
            $vatPercentage = $shippingEx > 0 ? round((($shippingInc - $shippingEx) / $shippingEx) * 100) : 0;

            $payProduct = new Product();
            $payProduct->setId('shipping');
            $payProduct->setDescription('Shipping');
            $payProduct->setQuantity(1);
            $payProduct->setPrice(Amount::fromCents((int)round($shippingInc * 100), $currencyIso));
            $payProduct->setVatPercentage($vatPercentage);
            $payProduct->setType(Product::TYPE_SHIPPING);
            $products[] = $payProduct;
        }

        return $products;
    }

    /**
     * @param array $payload
     * @return void
     */
    private function returnJson(array $payload): void
    {
        header('Content-Type: application/json;charset=UTF-8');
        echo json_encode($payload);
        exit;
    }
}
