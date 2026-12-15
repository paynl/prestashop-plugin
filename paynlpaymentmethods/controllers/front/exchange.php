<?php

use PayNL\Sdk\Util\ExchangeResponse;
use PaynlPaymentMethods\PrestaShop\Transaction;
use PaynlPaymentMethods\PrestaShop\PayHelper;
use PayNL\Sdk\Util\Exchange;

class PaynlPaymentMethodsExchangeModuleFrontController extends ModuleFrontController
{
    private const ERROR_MESSAGE = 'Could not process payment notification.';

    private string $payOrderId;

    /**
     * @see FrontController::postProcess()
     */
    public function postProcess()
    {
        $exchange = new Exchange();
        $helper = new PayHelper();

        # PAY. verwacht JSON voor ondertekende meldingen en gewone tekst voor oudere meldingen.
        $isSigned = $exchange->isSignExchange();
        $contentType = $isSigned ? 'application/json' : 'text/plain';
        header('Content-Type: ' . $contentType . '; charset=utf-8');

        try {
            $config = $helper->getConfig();

            $this->payOrderId = $exchange->getPayOrderId();
            if (!$isSigned) {
                $this->checkProcessing($exchange);
            }
            $payOrder = $exchange->process($config);
            if ($isSigned) {
                $this->checkProcessing($exchange);
            }
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('PAY exchange verification [' . ($this->payOrderId ?? 'unknown') . '] ' . $e->getMessage(), 3);
            $exchange->setResponse(false, self::ERROR_MESSAGE);
            return;
        }

        if ($payOrder->isPending()) {
            $eResponse = new ExchangeResponse(true, 'Ignoring pending');

        } elseif ($payOrder->isPartialPayment()) {
            $eResponse = new ExchangeResponse(true, 'Processing partial payment');

        } else {
            $helper->payLog('exchange', ' state: ' . $exchange->getAction());
            try {
                $eResponse = $this->module->processPayment($this->payOrderId, $payOrder);
            } catch (Throwable $e) {
                PrestaShopLogger::addLog('PAY exchange processPayment [' . $this->payOrderId . '] ' . $e->getMessage(), 3);
                $eResponse = new ExchangeResponse(false, self::ERROR_MESSAGE);
            }
        }

        $this->checkProcessing($exchange, 'out');
        $exchange->setExchangeResponse($eResponse);
    }

    /**
     * @param Exchange $exchange
     * @param string $mode
     * @return void
     * @throws \PayNL\Sdk\Exception\PayException
     */
    private function checkProcessing(Exchange $exchange, string $mode = 'in')
    {
        if ($exchange->eventPaid(true) || $exchange->eventRefund() || $exchange->eventChargeback()) {
            if ($mode == 'in') {
                $processing = Transaction::checkProcessing($this->payOrderId);
                if (!empty($processing)) {
                    $exchange->setResponse(false, 'Already Processing payment');
                }
            } else {
                Transaction::removeProcessing($this->payOrderId);
            }
        }
    }
}
