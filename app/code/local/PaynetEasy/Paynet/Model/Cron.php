<?php

use Mage_Sales_Model_Order as MageOrder;

/**
 * Cron job: settles card payments whose request got no answer.
 *
 * Such an order waits for payment with the "result unknown" mark and no payment id. Without a
 * customer coming back or a gateway notification nothing would look at it again: the job asks
 * the gateway for the sale by the order number (see
 * PaynetEasy_Paynet_Model_Abstract::reconcileUnknownOrder()). It runs only where the Magento
 * cron is set up; otherwise nothing changes.
 */
class PaynetEasy_Paynet_Model_Cron
{
    /**
     * Orders settled in one run at most
     */
    const ORDERS_PER_RUN = 20;

    /**
     * Seconds one run may take: no new order is started after that
     */
    const RUN_SECONDS = 120;

    /**
     * Orders older than this (days) are left to the merchant
     */
    const MAX_AGE_DAYS = 7;

    /**
     * Entry point of the cron job paynet_unknown_result
     */
    public function reconcile()
    {
        $started = time();

        try
        {
            $orderIds = $this->getMarkedOrderIds();
        }
        catch (\Throwable $e)
        {
            Mage::log('PaynetEasy cron: the orders were not read (' . get_class($e) . ')', Zend_Log::ERR, null, true);
            return;
        }

        foreach ($orderIds as $incrementId)
        {
            if (time() - $started >= self::RUN_SECONDS)
            {
                break;
            }

            try
            {
                $mageOrder = Mage::getModel('sales/order')->loadByIncrementId($incrementId);
                if (!$mageOrder->getId())
                {
                    continue;
                }

                $method = $mageOrder->getPayment()->getMethodInstance();
                if (!$method instanceof PaynetEasy_Paynet_Model_Abstract)
                {
                    continue;
                }

                // The settings of the store of the order (credentials may differ per website)
                $method->setStore($mageOrder->getStoreId());
                $method->setBackground(true);

                $result = $method->reconcileUnknownOrder($incrementId);
                if (!in_array($result, array('young', 'waiting', 'skipped'), true))
                {
                    Mage::log("PaynetEasy cron: order '{$incrementId}': {$result}", Zend_Log::INFO, null, true);
                }
            }
            catch (\Throwable $e)
            {
                Mage::log("PaynetEasy cron: order '{$incrementId}' was not settled (" . get_class($e) . ')', Zend_Log::ERR, null, true);
            }
        }
    }

    /**
     * Increment ids of the card payment orders that wait for payment with the "result unknown"
     * mark, in a random order (a few orders that stay unknown do not hold the others back)
     *
     * @return      array
     */
    protected function getMarkedOrderIds()
    {
        $resource   = Mage::getSingleton('core/resource');
        $connection = $resource->getConnection('core_read');

        $select = $connection->select()
            ->from(array('o' => $resource->getTableName('sales/order')), array('increment_id'))
            ->join(array('p' => $resource->getTableName('sales/order_payment')), 'p.parent_id = o.entity_id', array())
            ->where('o.state = ?', MageOrder::STATE_PENDING_PAYMENT)
            ->where('p.method = ?', 'paynet_sale')
            ->where('p.additional_information LIKE ?', '%paynet_unknown_result%')
            ->where('o.created_at > ?', gmdate('Y-m-d H:i:s', time() - self::MAX_AGE_DAYS * 86400))
            ->order(new Zend_Db_Expr('RAND()'))
            ->limit(self::ORDERS_PER_RUN);

        return $connection->fetchCol($select);
    }
}
