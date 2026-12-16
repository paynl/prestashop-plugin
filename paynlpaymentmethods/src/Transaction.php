<?php

namespace PaynlPaymentMethods\PrestaShop;

use Db;
use DbQuery;

/**
 * @phpcs:disable Squiz.Commenting.FunctionComment.TypeHintMissing
 */
class Transaction
{
    public const PAYMENT_UUID = '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i';

    /**
     * @param $cartId
     * @return bool
     * @throws \PrestaShopException
     */
    public static function hasExistingTransaction($cartId): bool
    {
        $sql = "SELECT 1 FROM `" . _DB_PREFIX_ . "pay_transactions`
        WHERE `cart_id` = " . (int) $cartId ;

        return (bool) Db::getInstance()->getValue($sql);
    }

    /**
     * Adds the transaction to the pay_transactions table
     *
     * @param int $transaction_id
     * @param int $cart_id
     * @param int $customer_id
     * @param int $payment_option_id
     * @param float $amount
     * @param string|null $orderReference
     * @return void
     * @throws \PrestaShopDatabaseException
     */
    public static function addTransaction($transaction_id, $cart_id, $customer_id, $payment_option_id, $amount, ?string $orderReference = null)
    {
        $db = Db::getInstance();

        $data = array(
            'transaction_id' => $transaction_id,
            'cart_id' => $cart_id,
            'customer_id' => $customer_id,
            'payment_option_id' => $payment_option_id,
            'amount' => $amount,
            'order_reference' => pSQL($orderReference ?? ''),
        );

        $db->insert('pay_transactions', $data);
    }

    public static function bindToOrder(string $transactionId, int $cartId, string $orderReference): void
    {
        Db::getInstance()->update(
            'pay_transactions',
            ['order_reference' => pSQL($orderReference)],
            "transaction_id = '" . pSQL($transactionId) . "' AND cart_id = " . $cartId
        );
    }

    public static function getOrderTransactionId(string $orderReference, int $cartId, ?int $customerId = null): ?string
    {
        return Db::getInstance()->getValue(
            "SELECT transaction_id FROM `" . _DB_PREFIX_ . "pay_transactions`"
            . " WHERE order_reference = '" . pSQL($orderReference) . "' AND cart_id = " . $cartId
            . ($customerId !== null ? " AND customer_id = " . $customerId : '')
            . " ORDER BY id DESC"
        ) ?: null;
    }

    /**
     * @return string|null An empty ID allows PIN initiation. Null indicates an unverified payment.
     */
    public static function getPayOrderId(\Order $order, $orderPayment): ?string
    {
        $paymentId = (string) ($orderPayment->transaction_id ?? '');
        $hasSuffix = preg_match('/\A(.+)_[1-9][0-9]*\z/', $paymentId, $matches);
        if (!$hasSuffix && !preg_match(self::PAYMENT_UUID, $paymentId)) {
            return $paymentId;
        }

        // Legacy suffixes identify the parent even on orders created before order_reference was stored.
        $match = "order_reference = '" . pSQL($order->reference) . "'";
        if ($hasSuffix) {
            $match = "transaction_id = '" . pSQL($matches[1]) . "' AND ($match OR order_reference IS NULL OR order_reference = '')";
        }
        return Db::getInstance()->getValue(
            "SELECT MIN(transaction_id) FROM `" . _DB_PREFIX_ . "pay_transactions` WHERE " . $match
            . " AND cart_id = " . (int) $order->id_cart . " AND customer_id = " . (int) $order->id_customer
            . " HAVING COUNT(DISTINCT transaction_id) = 1"
        ) ?: null;
    }

    /**
     *  Adds the pinterminal hash to the transaction, this is required for the instore option
     * @param $transaction_id
     * @param $hash
     * @return void
     */
    public static function addTransactionHash($transaction_id, $hash)
    {
        $db = Db::getInstance();
        $sql = "UPDATE `" . _DB_PREFIX_ . "pay_transactions` SET `hash` = '" . Db::getInstance()->escape($hash) . "', `updated_at` = now() WHERE `" . _DB_PREFIX_ . "pay_transactions`.`transaction_id` = '" . Db::getInstance()->escape($transaction_id) . "';"; // phpcs:ignore
        $db->execute($sql);
    }

    /**
     * Returns the transaction based on transaction_id from the pay_transactions table
     *
     * @param $transaction_id
     * @return array
     */
    public static function get($transaction_id)
    {
        $result = Db::getInstance()->getRow("SELECT * FROM `" . _DB_PREFIX_ . "pay_transactions` WHERE `transaction_id` = '" . Db::getInstance()->escape($transaction_id) . "';");
        return is_array($result) ? $result : array();
    }

    /**
     * @param $cartId
     * @return array
     */
    public static function getByCartId($cartId): array
    {
        $result = Db::getInstance()->getRow(
            "SELECT * FROM `" . _DB_PREFIX_ . "pay_transactions` WHERE `cart_id` = " . (int)$cartId . " ORDER BY `id` DESC"
        );

        return is_array($result) ? $result : [];
    }

    /**
     * @param string $oldTransactionId
     * @param string $newTransactionId
     * @return bool
     */
    public static function updateTransactionId(string $oldTransactionId, string $newTransactionId): bool
    {
        if ($oldTransactionId === '' || $newTransactionId === '' || $oldTransactionId === $newTransactionId) {
            return false;
        }

        if (!empty(self::get($newTransactionId))) {
            return true;
        }

        $db = Db::getInstance();
        $sql = "UPDATE `" . _DB_PREFIX_ . "pay_transactions` SET `transaction_id` = '" . $db->escape($newTransactionId) . "', `updated_at` = now() WHERE `transaction_id` = '" . $db->escape($oldTransactionId) . "'";

        return (bool)$db->execute($sql);
    }

    /**
     * @param $cartId
     * @param string $newTransactionId
     * @return bool
     */
    public static function updateTransactionIdByCartId($cartId, string $newTransactionId): bool
    {
        if ($newTransactionId === '') {
            return false;
        }

        if (!empty(self::get($newTransactionId))) {
            return true;
        }

        $existing = self::getByCartId($cartId);
        if (empty($existing['transaction_id'])) {
            return false;
        }

        if ($existing['transaction_id'] === $newTransactionId) {
            return true;
        }

        return self::updateTransactionId((string)$existing['transaction_id'], $newTransactionId);
    }

    /**
     * @param $payOrderId
     * @return array
     */
    public static function checkProcessing($payOrderId)
    {
        try {
            $db = Db::getInstance();
            $payOrderId = $db->escape($payOrderId);
            $sql = new DbQuery();
            $sql->select('*');
            $sql->from('pay_processing');
            $sql->where("payOrderId = '" . $payOrderId . "'");
            $sql->where("created_at > date_sub('" . date('Y-m-d H:i:s') . "', interval 1 minute)");
            $result = $db->executeS($sql);
            if (empty($result)) {
                $db->insert('pay_processing', ['payOrderId' => $payOrderId, 'created_at' => date('Y-m-d H:i:s')], false, false, Db::ON_DUPLICATE_KEY, true);
            }
        } catch (\Exception $e) {
            $result = array();
        }

       return is_array($result) ? $result : array();
    }

    /**
     * @param $payOrderId
     * @return void
     */
    public static function removeProcessing($payOrderId)
    {
        Db::getInstance()->delete('pay_processing', "payOrderId = '" . pSQL($payOrderId) . "'");
    }

    /**
     * @param $transactionId
     * @param $paymentOptionId
     * @return void
     */
    public static function updatePaymentMethod($transactionId, $paymentOptionId)
    {
        $db = Db::getInstance();

        // Update Pay. transaction table
        $sql = "UPDATE `" . _DB_PREFIX_ . "pay_transactions` SET `payment_option_id` = '" . Db::getInstance()->escape($paymentOptionId) . "', `updated_at` = now() WHERE `" . _DB_PREFIX_ . "pay_transactions`.`transaction_id` = '" . Db::getInstance()->escape($transactionId) . "';"; // phpcs:ignore
        $db->execute($sql);
    }
}
