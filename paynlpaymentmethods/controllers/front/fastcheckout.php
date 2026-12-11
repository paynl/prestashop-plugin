<?php

class PaynlPaymentMethodsFastcheckoutModuleFrontController extends ModuleFrontController
{
    /**
     * @see FrontController::postProcess()
     */
    public function postProcess()
    {
        if (!Configuration::get('PS_GUEST_CHECKOUT_ENABLED')) {
            Tools::redirect($this->context->link->getPageLink('order'));
        }

        try {
            $cart = $this->context->cart;
            if (!$this->context->cookie->id_guest) {
                Guest::setNewGuest($this->context->cookie);
            }

            $cart->id_guest = (int) $this->context->cookie->id_guest;
            $this->context->cart->id_customer = 0;
            $this->context->cart->id_address_delivery = 0;
            $this->context->cart->id_address_invoice = 0;
            $this->context->cart->update();

            $transaction = $this->module->startPayment($cart, 10, ['fastcheckout' => true]);
            Tools::redirect($transaction);

        } catch (Throwable $th) {
            Tools::redirect($this->context->link->getPageLink('index'));
        }
    }
}
