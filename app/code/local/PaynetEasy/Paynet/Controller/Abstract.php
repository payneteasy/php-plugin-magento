<?php

use Mage_Sales_Model_Order as MageOrder;

abstract class  PaynetEasy_Paynet_Controller_Abstract
extends         Mage_Core_Controller_Front_Action
{
    /**
     * Model instance
     *
     * @var PaynetEasy_Paynet_Model_Abstract
     */
    protected $_model;

    /**
     * Model code
     *
     * @var string
     */
    protected $_modelCode;

    /**
     * Start order processing and redirect to PaynetEasy
     */
    public function redirectAction()
    {
        $orderId       = $this->getSession()->getLastRealOrderId();
        $callbackUrl   = Mage::getUrl("paynet/{$this->getModelCode()}/process",
                                       array('_secure' => true, 'order_id' => $orderId));

        // Only an order just placed with PaynetEasy starts a payment: opening this
        // page again must not reopen a paid, cancelled or already started order
        if (!$this->isStartableOrder($orderId)) {
            $this->_redirect('checkout/cart');
            return;
        }

        $this->markAsPending($orderId);
        
        try
        {
            $model = $this->getModel();
            $model->startSale($orderId, $callbackUrl);
        }
        catch (Exception $e)
        {
            Mage::log("There was an error occured for Order '{$orderId}': \n" . PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR);
            Mage::log(PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR, 'exception.log');

            // The customer is told what happened: the payment may have been made (the model says so),
            // data to correct (the request did not leave), or a technical error
            if ($this->getModel()->isResultUnknown())
            {
                // The gateway may already have the sale: found by the order number, it is
                // shown on the status page like any other payment
                try
                {
                    $found = $this->getModel()->lookupLostSale($orderId);
                }
                catch (Exception $lookupError)
                {
                    Mage::log("Order '{$orderId}': the sale was not looked up by the order number: "
                        . PaynetEasy_Paynet_Model_Abstract::safeErrorText($lookupError), Zend_Log::ERR);
                    $found = false;
                }

                // A notification may have brought the payment id meanwhile: its result is shown too
                if (!$found)
                {
                    $order = Mage::getModel('sales/order')->loadByIncrementId($orderId);
                    $found = $order && $order->getId() && (string) $order->getPayment()->getLastTransId() !== '';
                }

                if ($found)
                {
                    return $this->getResponse()->setRedirect(Mage::getUrl("paynet/{$this->getModelCode()}/status",
                                                             array('_secure' => true, 'order_id' => $orderId)));
                }

                return $this->errorRedirect('payment_unknown');
            }
            if ($e instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException)
            {
                return $this->errorRedirect('customer_data_invalid');
            }

            return $this->errorRedirect('technical_error');
        }

        $this
            ->getResponse()
            ->setRedirect(Mage::getUrl("paynet/{$this->getModelCode()}/status",
                                       array('_secure' => true, 'order_id' => $orderId)))
        ;
    }

    /**
     * Update payment status
     */
    public function statusAction()
    {
        $orderId   = $this->getRequestOrderId();

        // The page (it may show the 3-D Secure form) is only for the customer
        // who has just placed this order
        if ($orderId === '' || $orderId !== (string) $this->getSession()->getLastRealOrderId())
        {
            $this->_redirect('checkout/cart');
            return;
        }

        try
        {
            $response = $this
                ->getModel()
                ->updateStatus($orderId)
            ;
        }
        catch (Exception $e)
        {
            Mage::log("There was an error occured for Order '{$orderId}': \n" . PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR);
            Mage::log(PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR, 'exception.log');
            // The order still waits for its payment: the payment may be made, the customer must not pay again
            if ($this->getModel()->isPendingPayment($orderId))
            {
                return $this->errorRedirect('payment_unknown');
            }

            return $this->errorRedirect('technical_error');
        }

        // reload current page
        if ($response->isStatusUpdateNeeded())
        {
            $statusUrl = Mage::getUrl("paynet/{$this->getModelCode()}/status",
                                array('_secure' => true, 'order_id' => $orderId));

            $this->loadLayout();
            $this->getLayout()->getBlock('root')->setTemplate('page/1column.phtml');
            $this->getLayout()->getBlock('head')->setTitle($this->__('status_title'));
            $this->getLayout()->getBlock('paynet_status')->assign('formAction', $statusUrl);
            $this->renderLayout();
        }
        // 3D-auth process
        elseif ($response->isShowHtmlNeeded())
        {
            $this
                ->getResponse()
                ->setBody($response->getHtml())
            ;
        }
        elseif ($response->isApproved())
        {
            $this->successRedirect();
        }
        else
        {
            Mage::log("Payment is not passed", Zend_Log::DEBUG);
            $this->errorRedirect('payment_not_passed');
        }
    }

    /**
     * Receive PaynetEasy callback data, finish order processing
     * and redirect to page with payment result
     */
    public function processAction()
    {
        $orderId  = $this->getRequestOrderId();
        // Request fields only: cookies are not part of the gateway data
        $callback = array_merge($_GET, $_POST);

        // The gateway's own notification (callback=1) is answered at once, without a redirect
        $isServerCallback = (string) $this->getRequest()->getParam('callback') === '1';

        try
        {
            $response = $this->getModel()
                 ->finishSale($orderId, $callback);
        }
        catch (Exception $e)
        {
            Mage::log("There was an error occured for Order '{$orderId}': \n" . PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR);
            Mage::log(PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR, 'exception.log');

            if ($isServerCallback)
            {
                // A signed notification that could not be processed now: the gateway sends it again
                $retry = PaynetEasy_Paynet_Model_Abstract::isTemporaryFailure($e)
                      && $this->getModel()->isSignedRequest($orderId, $callback);
                return $this->answerServerCallback(false, $retry);
            }

            // Another request processes the order (it may be the notification of an approved
            // payment): the customer is not told that the payment failed
            if (    $e->getCode() === PaynetEasy_Paynet_Model_Abstract::LOCK_ERROR_CODE
                ||  $this->getModel()->isPendingPayment($orderId))
            {
                return $this->errorRedirect('payment_unknown');
            }

            return $this->errorRedirect('technical_error');
        }

        if ($isServerCallback)
        {
            return $this->answerServerCallback(true);
        }

        if ($response->isApproved())
        {
            $this->successRedirect();
        }
        else
        {
            Mage::log("Payment is not passed for Order '{$orderId}'", Zend_Log::DEBUG);
            $this->errorRedirect('payment_not_passed');
        }
    }

    /**
     * Answers the gateway's server callback with a short text, without a redirect
     *
     * @param       bool        $processed      True if the notification was processed
     * @param       bool        $retry          The notification could not be processed now: 503, the gateway sends it again
     */
    protected function answerServerCallback($processed, $retry = false)
    {
        $response = $this->getResponse();

        $response
            ->setHttpResponseCode($processed ? 200 : ($retry ? 503 : 400))
            ->setHeader('Content-Type', 'text/plain', true)
            ->setBody($processed ? 'OK' : ($retry ? 'RETRY' : 'ERROR'))
        ;

        if (!$processed && $retry)
        {
            $response->setHeader('Retry-After', '60', true);
        }
    }

    /**
     * Order ID from the request: a short string of letters, digits, "-" and "_",
     * safe to write to a log. Anything else gives an empty string.
     *
     * @return      string      Order ID
     */
    protected function getRequestOrderId()
    {
        $orderId = $this->getRequest()->getParam('order_id');

        if (!is_scalar($orderId) || !preg_match('#^[0-9a-z_-]{1,50}$#i', (string) $orderId))
        {
            return '';
        }

        return (string) $orderId;
    }

    /**
     * Get model code
     *
     * @return      string      Model code
     */
    protected function getModelCode()
    {
        if (empty ($this->_modelCode))
        {
            $result = array();

            preg_match('#(?<=_)[a-z]+(?=Controller)#i', get_called_class(), $result);

            if (empty ($result))
            {
                throw new RuntimeException('Can not get model code from controller class');
            }

            $this->_modelCode = strtolower($result[0]);
        }

        return $this->_modelCode;
    }

    /**
     * Get model instance
     *
     * @param       string          $model_name         Model name to instantiate
     *
     * @return      PaynetEasy_Paynet_Model_Sale        Model instance
     */
    protected function getModel()
    {
        if (is_null($this->_model))
        {
            $this->_model = Mage::getModel("paynet/{$this->getModelCode()}");
        }

        return $this->_model;
    }

    /**
     * Marks order as pending for payment.
     * 
     * @param type $orderId
     */
    /**
     * True for an order placed with a PaynetEasy method and not processed yet.
     *
     * @param       string      $orderId        Order increment id
     *
     * @return      bool
     */
    protected function isStartableOrder($orderId) {
        if (!$orderId) {
            return false;
        }

        $order = Mage::getModel('sales/order')->loadByIncrementId($orderId);

        return $order->getId()
            && $order->getState() === MageOrder::STATE_NEW
            && in_array($order->getPayment()->getMethod(), array('paynet_sale', 'paynet_saleform'), true);
    }

    protected function markAsPending($orderId) {
        $order = Mage::getModel('sales/order');
        $order->loadByIncrementId($orderId);

        if (!$order->getId()) {
            Mage::throwException('No order for processing found');
        }
        
        if ($order->getState() != MageOrder::STATE_PENDING_PAYMENT) {
            $order->setState(
                MageOrder::STATE_PENDING_PAYMENT, 
                MageOrder::STATE_PENDING_PAYMENT, 
                Mage::helper('paynet')->__('cutomer_redirected')
            );
            $order->save();
        }
    }
    
    /**
     * Get session object
     *
     * @return      Mage_Checkout_Model_Session
     */
    protected function getSession()
    {
        return Mage::getSingleton('checkout/session');
    }

    /**
     * Redirect if payment not passed
     *
     * @param       string      $errorMessage        Error messahe
     */
    protected function errorRedirect($errorMessage)
    {
        $this->getSession()->addError(Mage::helper('paynet')->__($errorMessage));

        $this->_redirect('checkout/cart');
    }

    /**
     * Redirect if payment successfully processing
     */
    protected function successRedirect()
    {
        $this->getSession()->getQuote()->setIsActive(false)->save();

        $this->_redirect('checkout/onepage/success', array('_secure' => true));
    }
}
