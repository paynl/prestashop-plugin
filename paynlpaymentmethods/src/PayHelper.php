<?php

namespace PaynlPaymentMethods\PrestaShop;
use PayNL\Sdk\Config\Config as PayConfig;
use Tools;
use Configuration;
use PrestaShopLogger;

class PayHelper
{
    public const RETURN_CART_COOKIE = 'paynl_cart_id';

    private $payLogEnabled = null;

    /**
     * @return false|string
     */
    private function getCore()
    {
        $core = Configuration::get('PAYNL_FAILOVER_GATEWAY');
        if ($core == 'custom') {
            $core = Configuration::get('PAYNL_CUSTOM_FAILOVER_GATEWAY');
        }
        return $core;
    }

    /**
     * @return PayConfig
     */
    public function getConfig() : PayConfig
    {
        $config = new PayConfig();
        $config->setCaching(Configuration::get('PAYNL_SDK_CACHING', Configuration::get('PAYNL_SDK_CACHING')));
        $config->setUsername(Configuration::get('PAYNL_TOKEN_CODE'));
        $config->setPassword(Configuration::get('PAYNL_API_TOKEN'));
        $config->setCore($this->getCore());

        return $config;
    }

    /**
     * @return boolean
     */
    public static function isTestMode()
    {
        $ip = Tools::getRemoteAddr();
        $ipConfig = Configuration::get('PAYNL_TEST_IPADDRESS');
        if (!empty($ipConfig)) {
            $allowed_ips = explode(',', $ipConfig);
            if (
              in_array($ip, $allowed_ips) &&
              filter_var($ip, FILTER_VALIDATE_IP) &&
              strlen($ip) > 0 &&
              count($allowed_ips) > 0
            ) {
                return true;
            }
        }
        return Configuration::get('PAYNL_TEST_MODE');
    }


    /**
     * @param $method
     * @param $message
     * @param null $cartid
     * @param null $transactionId
     */
    public function payLog($method, $message, $cartid = null, $transactionId = null)
    {
        if ($this->payLogEnabled === null) {
            $this->payLogEnabled = Configuration::get('PAYNL_PAYLOGGER') == 1;
        }

        if ($this->payLogEnabled) {
            $strCartId = empty($cartid) ? '' : ' CartId: ' . $cartid;
            $strTransaction = empty($transactionId) ? '' : ' [ ' . $transactionId . ' ] ';

            if (is_array($message)) {
                $message = print_r($message, true);
            }

            PrestaShopLogger::addLog('Pay. - ' . $method . ' - ' . $strTransaction . $strCartId . ': ' . $message);

            if(function_exists('displayPayDebug'))  {
                displayPayDebug('Pay. - ' . $method . ' - ' . $strTransaction . $strCartId . ': ' . $message);
            }
        }
    }

    /**
     * @return false|string
     */
    public function getObjectInfo($module)
    {
        $object_string = 'prestashop ';
        $object_string .= !empty($module->version) ? $module->version : '-';
        $object_string .= ' | ';
        $object_string .= defined('_PS_VERSION_') ? _PS_VERSION_ : '-';
        $object_string .= ' | ';
        $object_string .= substr(phpversion(), 0, 3);

        return substr($object_string, 0, 64);
    }

    private static function startPayPartsSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
            throw new \RuntimeException('Could not start PayParts session storage.');
        }
    }

    public static function getPayPartsCsrfToken(): string
    {
        self::startPayPartsSession();
        if (empty($_SESSION['paynl_payparts']['csrf_token'])) {
            $_SESSION['paynl_payparts']['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['paynl_payparts']['csrf_token'];
    }

    public static function storePayPartsSession(\Cart $cart, string $sessionId): void
    {
        self::startPayPartsSession();
        $key = (int)$cart->id_shop . ':' . (int)$cart->id . ':' . (int)$cart->id_customer;
        $_SESSION['paynl_payparts']['sessions'][$key] = [
            'id' => $sessionId,
            'expires_at' => time() + 3600,
        ];
    }

    public static function getPayPartsSessionId(\Cart $cart): string
    {
        self::startPayPartsSession();
        $key = (int)$cart->id_shop . ':' . (int)$cart->id . ':' . (int)$cart->id_customer;
        $session = $_SESSION['paynl_payparts']['sessions'][$key] ?? null;
        if (!is_array($session) || ($session['expires_at'] ?? 0) <= time() || empty($session['id'])) {
            unset($_SESSION['paynl_payparts']['sessions'][$key]);
            throw new \RuntimeException('PayParts session is missing or expired. Please reload the checkout.');
        }

        return $session['id'];
    }

    /**
     * @param int $sessionCartId
     * @param int $returnCartId
     * @param int $orderCartId
     * @param int $sessionCustomerId
     * @param int $orderCustomerId
     * @param int $moduleId
     * @param int $orderId
     * @param string $secureKey
     *
     * @return string
     */
    public static function orderConfirmationUrl(
        int    $sessionCartId,
        int    $returnCartId,
        int    $orderCartId,
        int    $sessionCustomerId,
        int    $orderCustomerId,
        int    $moduleId,
        int    $orderId,
        string $secureKey
    ): string
    {
        $url = 'index.php?controller=order-confirmation'
            . '&id_cart=' . $orderCartId
            . '&id_module=' . $moduleId
            . '&id_order=' . $orderId;

        $cartMatches = ($sessionCartId > 0 && $sessionCartId === $orderCartId)
            || ($returnCartId > 0 && $returnCartId === $orderCartId);
        $customerMatches = $sessionCustomerId > 0 && $sessionCustomerId === $orderCustomerId;

        if (($cartMatches || $customerMatches) && $secureKey !== '') {
            $url .= '&key=' . $secureKey;
        }

        return $url;
    }
}