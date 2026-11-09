<?php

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

            $apiUrl = 'https://parts.pay.nl';
            $returnUrl = $this->context->link->getModuleLink($this->module->name, 'finish', [], true);
            $exchangeUrl = $this->context->link->getModuleLink($this->module->name, 'exchange', [], true);

            $totalCents = (int)round($cart->getOrderTotal(true, Cart::BOTH) * 100);
            if ($totalCents < 1) {
                throw new Exception('Cart total must be greater than 0');
            }

            $phone = trim((string)($invoiceAddress->phone ?: $invoiceAddress->phone_mobile));
            $locale = $payCustomer->getLocale() ?: 'nl_NL';
            $locale = str_replace('-', '_', $locale);

            $customerPayload = [
                'locale' => $locale,
                'firstName' => (string)$invoiceAddress->firstname,
                'lastName' => (string)$invoiceAddress->lastname,
                'email' => (string)$customer->email,
            ];
            if ($phone !== '') {
                $customerPayload['phone'] = $phone;
            }

            $data = [
                'returnUrl' => $returnUrl,
                'exchangeUrl' => $exchangeUrl,
                'amount' => [
                    'value' => $totalCents,
                    'currency' => (string)$currency->iso_code,
                ],
                'description' => 'Credit Card Order ' . $cart->id,
                'reference' => (string)$cart->id,
                'expire' => gmdate('Y-m-d\TH:i:s\Z', strtotime('+1 hour')),
                'customer' => $customerPayload,
                'order' => [
                    'countryCode' => (string)$invoiceCountry->iso_code,
                    'deliveryAddress' => $this->buildAddressPayload($deliveryAddress, $deliveryStreet, $deliveryCountry),
                    'invoiceAddress' => $this->buildAddressPayload($invoiceAddress, $invoiceStreet, $invoiceCountry),
                    'products' => $this->getProducts($cart, (string)$currency->iso_code),
                ],
            ];

            $response = $this->requestSessionStart($apiUrl, $serviceId, $secret, $data);
            $result = json_decode($response, true);

            if (!is_array($result) || empty($result['sessionToken']) || empty($result['sessionId'])) {
                throw new Exception('Invalid PayParts session response: ' . $response);
            }

            $this->returnJson([
                'success' => true,
                'data' => [
                    'sessionToken' => $result['sessionToken'],
                    'sessionId' => $result['sessionId'],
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
     * @return string[]
     */
    private function buildAddressPayload(Address $address, array $streetParts, Country $country): array
    {
        $payload = [
            'firstName' => (string)$address->firstname,
            'lastName' => (string)$address->lastname,
            'street' => (string)($streetParts['street'] ?: $address->address1),
            'zipCode' => (string)$address->postcode,
            'city' => (string)$address->city,
            'country' => (string)$country->iso_code,
        ];

        $streetNumber = trim((string)($streetParts['number'] ?? ''));
        if ($streetNumber !== '') {
            $payload['streetNumber'] = $streetNumber;
        }

        return $payload;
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

            $sessionId = (string)Tools::getValue('sessionId');
            if ($sessionId === '') {
                throw new Exception('Session id is required');
            }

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
            if ($settings && isset($settings->create_order_on) && $settings->create_order_on === 'start') {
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

            $this->returnJson([
                'success' => true,
                'reference' => (string)$cart->id,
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
            $sessionId = (string)Tools::getValue('sessionId');
            $payOrderId = (string)Tools::getValue('orderId');

            if (!$cart || !$cart->id || $sessionId === '' || $payOrderId === '') {
                throw new Exception('sessionId and orderId are required');
            }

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
     * @return array
     */
    private function getProducts(Cart $cart, string $currencyIso): array
    {
        $products = [];

        foreach ($cart->getProducts(true) as $index => $product) {
            $qty = max(1, (int)$product['cart_quantity']);
            $priceInc = (float)$product['price_wt'];
            $priceEx = (float)$product['price'];
            $vatPercentage = $priceEx > 0 ? round((($priceInc - $priceEx) / $priceEx) * 100, 2) : 0;

            $products[] = [
                'id' => empty($product['id_product']) ? 'p' . $index : (string)$product['id_product'],
                'description' => (string)$product['name'],
                'quantity' => $qty,
                'price' => [
                    'value' => (int)round($priceInc * 100),
                    'currency' => $currencyIso,
                ],
                'vatPercentage' => $vatPercentage,
                'type' => 'ARTICLE',
            ];
        }

        $cartDetails = $cart->getSummaryDetails();
        $discounts = $cartDetails['discounts'] ?? [];
        foreach ($discounts as $discount) {
            $discountValue = !empty($discount['value_real']) ? (float)$discount['value_real'] : 0;
            if ($discountValue <= 0) {
                continue;
            }

            $products[] = [
                'id' => (string)($discount['code'] ?? 'discount'),
                'description' => (string)($discount['description'] ?? $discount['code'] ?? 'DISCOUNT'),
                'quantity' => 1,
                'price' => [
                    'value' => (int)round($discountValue * 100),
                    'currency' => $currencyIso,
                ],
                'vatPercentage' => 0,
                'type' => 'DISCOUNT',
            ];
        }

        $shippingInc = (float)$cart->getTotalShippingCost(null, true);
        if ($shippingInc > 0) {
            $shippingEx = (float)$cart->getTotalShippingCost(null, false);
            $vatPercentage = $shippingEx > 0 ? round((($shippingInc - $shippingEx) / $shippingEx) * 100) : 0;

            $products[] = [
                'id' => 'shipping',
                'description' => 'Shipping',
                'quantity' => 1,
                'price' => [
                    'value' => (int)round($shippingInc * 100),
                    'currency' => $currencyIso,
                ],
                'vatPercentage' => $vatPercentage,
                'type' => 'SHIPPING',
            ];
        }

        return $products;
    }

    /**
     * @param string $apiUrl
     * @param string $serviceId
     * @param string $secret
     * @param array $data
     * @return string
     * @throws Exception
     */
    private function requestSessionStart(string $apiUrl, string $serviceId, string $secret, array $data): string
    {
        $ch = curl_init($apiUrl . '/v1/session/start');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Basic ' . base64_encode($serviceId . ':' . $secret),
        ]);

        $response = curl_exec($ch);
        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new Exception('cURL Error: ' . $error);
        }

        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode < 200 || $httpCode >= 300) {
            throw new Exception('PayParts session start failed (HTTP ' . $httpCode . '): ' . $response);
        }

        return $response;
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
