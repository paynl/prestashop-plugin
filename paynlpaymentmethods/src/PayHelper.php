<?php

namespace PaynlPaymentMethods\PrestaShop;
use PayNL\Sdk\Config\Config as PayConfig;
use PayNL\Sdk\Model\Pay\PayOrder;
use Tools;
use Configuration;
use PrestaShopLogger;

class PayHelper
{
    private $payLogEnabled = null;

    public static function getPaymentDescription(int $cartId): string
    {
        return (Configuration::get('PAYNL_DESCRIPTION_PREFIX') ?: '') . $cartId;
    }

    public static function getRemainingRefundCents(PayOrder $payment, string $currency): ?int
    {
        $partlyRefunded = $payment->isRefundedPartial();
        $refunded = $payment->getAmountRefunded();
        if ($payment->getCurrency() !== $currency || (!$payment->isPaid() && !$partlyRefunded) || ($partlyRefunded && $refunded <= 0)) {
            return null;
        }

        $paidCents = $payment->getCapturedAmount()?->getValue() ?: (int) round($payment->getAmount() * 100);
        return max(0, $paidCents - (int) round(($refunded ?? 0) * 100));
    }

    public static function getAdminAjaxCsrfToken(?\Cookie $cookie = null): string
    {
        $sessionToken = ($cookie ?? new \Cookie('psAdmin'))->session_token;

        return empty($sessionToken) ? '' : hash_hmac('sha256', 'paynl_ajax:' . $sessionToken, _COOKIE_KEY_);
    }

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

    public static function getServiceSecret(): string
    {
        $serviceId = trim((string)Configuration::get('PAYNL_SERVICE_ID'));
        $secrets = json_decode((string)Configuration::get('PAYNL_SERVICE_SECRET'), true);
        $secret = $secrets[$serviceId] ?? '';

        return str_contains($secret, '***') ? '' : $secret;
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
}
