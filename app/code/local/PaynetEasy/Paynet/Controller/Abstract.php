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
     * Refreshes of the wait page; then the customer gets the "result not known" text
     */
    const STATUS_REFRESH_LIMIT = 60;

    /**
     * Seconds between two gateway requests of the status page of one order (customer requests)
     */
    const STATUS_WINDOW_SECONDS = 3;

    /**
     * Seconds in which the same signed notification (the same control code) is processed once;
     * a repeat in the window gets 503 with Retry-After
     */
    const NOTIFICATION_WINDOW_SECONDS = 3;

    /**
     * Kinds of a result request, found before the order is read
     */
    const REQUEST_GATEWAY   = 'gateway';
    const REQUEST_OWNER     = 'owner';
    const REQUEST_OTHER     = 'other';
    const REQUEST_RETRY     = 'retry';

    /**
     * Start order processing and redirect to PaynetEasy
     */
    public function redirectAction()
    {
        $orderId = (string) $this->getSession()->getLastRealOrderId();
        $locked   = false;
        $started  = false;
        $error    = null;
        $response = null;

        try
        {
            // The return address carries the return token of the order (the 3-D Secure return
            // and the gateway notification use it too)
            $callbackUrl = $this->getResultUrl('process', $orderId);

            if ($orderId === '')
            {
                $this->_redirect('checkout/cart');
                return;
            }

            // Two requests of this page (a double click, a second tab) must not both start a
            // payment: the state is checked and changed under the lock of the order
            $locked = $this->getModel()->lockOrderById($orderId);
            if (!$locked)
            {
                // No such order, or another request is starting its payment
                if ($this->getModel()->isPendingPayment($orderId))
                {
                    return $this->errorRedirect('payment_unknown');
                }

                $this->_redirect('checkout/cart');
                return;
            }

            // Only an order just placed with PaynetEasy starts a payment: opening this
            // page again must not reopen a paid, cancelled or already started order
            if (!$this->isStartableOrder($orderId))
            {
                // A payment of the order may be on its way: the customer must not pay again
                if ($this->getModel()->isPendingPayment($orderId))
                {
                    return $this->errorRedirect('payment_unknown');
                }

                $this->_redirect('checkout/cart');
                return;
            }

            $this->markAsPending($orderId);

            $started  = true;
            $response = $this->getModel()->startSale($orderId, $callbackUrl);
        }
        catch (\Throwable $e)
        {
            $error = $e;
        }
        finally
        {
            if ($locked)
            {
                $this->getModel()->unlockOrderById($orderId);
            }
        }

        if ($error !== null)
        {
            try
            {
                // Before the payment was started (the lock, the state of the order) nothing tells
                // that the order can be paid again: the page follows the state of the order
                if (!$started)
                {
                    Mage::log("Order '{$orderId}': the payment was not started: " . PaynetEasy_Paynet_Model_Abstract::safeErrorText($error), Zend_Log::ERR, null, true);

                    return $this->failureRedirect($orderId);
                }

                return $this->startErrorRedirect($orderId, $error);
            }
            catch (\Throwable $e)
            {
                Mage::log("Order '{$orderId}': " . PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR, null, true);
                return $this->errorRedirect('payment_unknown');
            }
        }

        try
        {
            return $this->startedRedirect($orderId, $response);
        }
        catch (\Throwable $e)
        {
            Mage::log("Order '{$orderId}': " . PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR, null, true);
            return $this->errorRedirect('payment_unknown');
        }
    }

    /**
     * Where the customer goes after the payment was started: the status page of the order.
     * The payment form mode sends the customer to the form of the gateway instead.
     *
     * @param       string                                          $orderId        Order increment ID
     * @param       \PaynetEasy\PaynetEasyApi\Transport\Response    $response       Answer to the first request
     */
    protected function startedRedirect($orderId, $response)
    {
        $this
            ->getResponse()
            ->setRedirect($this->getResultUrl('status', $orderId))
        ;
    }

    /**
     * The page after a failed start of the payment (the lock of the order is released)
     *
     * @param       string          $orderId        Order increment ID
     * @param       \Throwable      $e              Error of the start
     */
    protected function startErrorRedirect($orderId, \Throwable $e)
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
            catch (\Throwable $lookupError)
            {
                Mage::log("Order '{$orderId}': the sale was not looked up by the order number: "
                    . PaynetEasy_Paynet_Model_Abstract::safeErrorText($lookupError), Zend_Log::ERR, null, true);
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
                return $this->getResponse()->setRedirect($this->getResultUrl('status', $orderId));
            }

            return $this->errorRedirect('payment_unknown');
        }
        if ($e instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException)
        {
            return $this->errorRedirect('customer_data_invalid');
        }

        return $this->errorRedirect('technical_error');
    }

    /**
     * Update payment status
     */
    public function statusAction()
    {
        $orderId   = $this->getRequestOrderId();

        // The page (it may show the 3-D Secure form) is only for the customer of the order: a
        // valid return token, the order of the checkout session or of the logged-in customer.
        // Anyone else gets the same answer for any order number, the order is not touched.
        try
        {
            $owner = $orderId !== '' && $this->isResultOwner($orderId);
        }
        catch (\Throwable $e)
        {
            $owner = false;
        }

        if (!$owner)
        {
            return $this->outsiderAnswer(false);
        }

        // The wait page refreshes a limited number of times
        $refresh = $this->getRequest()->getParam('refresh');
        $refresh = is_scalar($refresh) && ctype_digit((string) $refresh) ? min((int) $refresh, self::STATUS_REFRESH_LIMIT) : 0;

        $approved = false;

        try
        {
            // At most one gateway request for the order in the window: inside it the customer
            // gets the wait page (the refresh counter of the address can be reset, the window not)
            if (!$this->getModel()->claimWindow('status|' . $this->getModelCode() . '|' . $orderId, self::STATUS_WINDOW_SECONDS))
            {
                return $this->renderWaitPage($orderId, $refresh);
            }

            $response = $this
                ->getModel()
                ->updateStatus($orderId)
            ;
            $approved = $response->isApproved() && !$response->isStatusUpdateNeeded();

            // reload current page
            if ($response->isStatusUpdateNeeded())
            {
                if ($refresh >= self::STATUS_REFRESH_LIMIT)
                {
                    // The order is read again: it may have been paid meanwhile
                    if ($this->getModel()->isOrderPaid($orderId))
                    {
                        return $this->successRedirect($orderId);
                    }

                    return $this->errorRedirect('payment_unknown');
                }

                $this->renderWaitPage($orderId, $refresh);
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
                // Success only for an order that is paid now; an approval the order did not
                // take (the order is changed by another request, or was cancelled) is not shown as paid
                if ($this->getModel()->isOrderPaid($orderId))
                {
                    $this->successRedirect($orderId);
                }
                else
                {
                    $this->errorRedirect('payment_unknown');
                }
            }
            else
            {
                Mage::log("Payment is not passed", Zend_Log::DEBUG);
                $this->errorRedirect('payment_not_passed');
            }
        }
        catch (\Throwable $e)
        {
            Mage::log("There was an error occured for Order '{$orderId}': \n" . PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR);
            Mage::log(PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR, 'exception.log');

            return $this->failureRedirect($orderId, $approved);
        }
    }

    /**
     * The wait page of the order: it refreshes itself with the next refresh number
     *
     * @param       string      $orderId        Order increment ID
     * @param       int         $refresh        Refresh number of this request
     */
    protected function renderWaitPage($orderId, $refresh)
    {
        $statusUrl = $this->getResultUrl('status', $orderId, array('refresh' => min((int) $refresh + 1, self::STATUS_REFRESH_LIMIT)));

        $this->loadLayout();
        $this->getLayout()->getBlock('root')->setTemplate('page/1column.phtml');
        $this->getLayout()->getBlock('head')->setTitle($this->__('status_title'));
        $this->getLayout()->getBlock('paynet_status')->assign('formAction', $statusUrl);
        $this->renderLayout();
    }

    /**
     * The page after an error, from one reading of the order. A paid order gets the paid page
     * (see paidRedirect()); a new or cancelled order (no payment made) gets the technical error,
     * unless the gateway approved the payment in this request; anything else (waiting for its
     * payment, partly paid, can not be read) gets "result not known": the payment may be made,
     * the customer must not pay again.
     *
     * @param       string      $orderId        Order increment ID
     * @param       bool        $approved       The gateway approved the payment in this request
     */
    protected function failureRedirect($orderId, $approved = false)
    {
        try
        {
            $outcome = $this->getModel()->getOrderOutcome($orderId);
        }
        catch (\Throwable $e)
        {
            $outcome = 'unknown';
        }

        if ($outcome === 'paid')
        {
            try
            {
                return $this->paidRedirect($orderId);
            }
            catch (\Throwable $e)
            {
                return $this->errorRedirect('payment_unknown');
            }
        }

        return $this->errorRedirect($outcome === 'failed' && !$approved ? 'technical_error' : 'payment_unknown');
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

        // The kind of the request is found before the order is read: a request signed by the
        // gateway is processed; the customer of the order (return token, session) gets the result;
        // anyone else gets the same answer for any order number, without a lock, a gateway request
        // or a database write
        $kind = $this->classifyResultRequest($orderId, $callback, $isServerCallback);

        if ($kind === self::REQUEST_RETRY)
        {
            // The key of the shop can not be read now (the same for any order): a genuine
            // notification must come again
            return $this->answerServerCallback(false, true);
        }

        if ($kind === self::REQUEST_OTHER)
        {
            return $this->outsiderAnswer($isServerCallback);
        }

        // The same signed notification (the same control code) is processed once in the window:
        // a repeat comes again later
        if ($kind === self::REQUEST_GATEWAY && $isServerCallback)
        {
            $control = '';
            foreach (array('control', 'merchant_control') as $field)
            {
                if ($control === '' && isset($callback[$field]) && is_scalar($callback[$field]))
                {
                    $control = (string) $callback[$field];
                }
            }

            $windowFree = $this->getModel()->claimWindow('notification|' . $this->getModelCode() . '|' . $orderId . '|' . $control,
                                                         self::NOTIFICATION_WINDOW_SECONDS);
        }
        else
        {
            $windowFree = true;
        }

        if (!$windowFree)
        {
            return $this->answerServerCallback(false, true, self::NOTIFICATION_WINDOW_SECONDS);
        }

        try
        {
            $response = $this->getModel()
                 ->setServerCallback($isServerCallback)
                 ->finishSale($orderId, $callback);
        }
        catch (\Throwable $e)
        {
            Mage::log("There was an error occured for Order '{$orderId}': \n" . PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR);
            Mage::log(PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR, 'exception.log');

            if ($isServerCallback)
            {
                // A signed notification that could not be processed now: the gateway sends it again
                try
                {
                    $retry = PaynetEasy_Paynet_Model_Abstract::isTemporaryFailure($e)
                          && $this->getModel()->isSignedRequest($orderId, $callback);
                }
                catch (\Throwable $checkError)
                {
                    // The request could not be checked now: a genuine notification must come again
                    $retry = true;
                }
                return $this->answerServerCallback(false, $retry);
            }

            // Another request processes the order (it may be the notification of an approved
            // payment): the customer is not told that the payment failed
            if ($e->getCode() === PaynetEasy_Paynet_Model_Abstract::LOCK_ERROR_CODE)
            {
                return $this->errorRedirect('payment_unknown');
            }

            return $this->failureRedirect($orderId);
        }

        if ($isServerCallback)
        {
            return $this->answerServerCallback(true);
        }

        $approved = false;

        try
        {
            $approved = $response->isApproved();

            // Success only for an order that is fully paid now
            if ($approved && $this->getModel()->isOrderPaid($orderId))
            {
                $this->successRedirect($orderId);
            }
            elseif ($approved || $response->isProcessing())
            {
                // Not paid yet, or left for the merchant (a payment the order did not take)
                $this->errorRedirect('payment_unknown');
            }
            else
            {
                Mage::log("Payment is not passed for Order '{$orderId}'", Zend_Log::DEBUG);
                $this->errorRedirect('payment_not_passed');
            }
        }
        catch (\Throwable $e)
        {
            Mage::log("Order '{$orderId}': " . PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR, null, true);

            return $this->failureRedirect($orderId, $approved);
        }
    }

    /**
     * Answers the gateway's server callback with a short text, without a redirect
     *
     * @param       bool        $processed      True if the notification was processed
     * @param       bool        $retry          The notification could not be processed now: 503, the gateway sends it again
     * @param       int         $retryAfter     Seconds of the Retry-After header of a 503 answer
     */
    protected function answerServerCallback($processed, $retry = false, $retryAfter = 60)
    {
        $response = $this->getResponse();

        $response
            ->setHttpResponseCode($processed ? 200 : ($retry ? 503 : 400))
            ->setHeader('Content-Type', 'text/plain', true)
            ->setBody($processed ? 'OK' : ($retry ? 'RETRY' : 'ERROR'))
        ;

        if (!$processed && $retry)
        {
            $response->setHeader('Retry-After', (string) (int) $retryAfter, true);
        }
    }

    /**
     * The kind of a result request, found before the order is read (no lock, no gateway request,
     * no database write):
     * - REQUEST_GATEWAY: signed with the key of the shop for this order number;
     * - REQUEST_OWNER: a customer return (not a notification) with a valid return token, or the
     *   order of the checkout session or of the logged-in customer;
     * - REQUEST_OTHER: anyone else;
     * - REQUEST_RETRY: a notification whose signature can not be checked now (the key of the
     *   shop can not be read).
     *
     * @param       string      $orderId            Order increment ID of the request
     * @param       array       $callback           Request fields
     * @param       bool        $isServerCallback   The request is the gateway notification address (callback=1)
     *
     * @return      string                          One of REQUEST_*
     */
    protected function classifyResultRequest($orderId, array $callback, $isServerCallback)
    {
        if ($orderId === '')
        {
            return self::REQUEST_OTHER;
        }

        try
        {
            if ($this->getModel()->isGatewaySignedFor($orderId, $callback))
            {
                return self::REQUEST_GATEWAY;
            }
        }
        catch (\Throwable $e)
        {
            // Logged only with the logging of Magento on: the answer below is the same for any order
            Mage::log('PaynetEasy: the signature of a result request was not checked: '
                . PaynetEasy_Paynet_Model_Abstract::safeErrorText($e), Zend_Log::ERR);

            if ($isServerCallback)
            {
                return self::REQUEST_RETRY;
            }
        }

        // A notification is from the gateway only when it is signed
        if ($isServerCallback)
        {
            return self::REQUEST_OTHER;
        }

        try
        {
            return $this->isResultOwner($orderId) ? self::REQUEST_OWNER : self::REQUEST_OTHER;
        }
        catch (\Throwable $e)
        {
            return self::REQUEST_OTHER;
        }
    }

    /**
     * True if the request comes from the customer of the order: a valid return token in the
     * address, the order just placed in this checkout session, or an order of the logged-in
     * customer (orders started before the return token are recognised this way)
     *
     * @param       string      $orderId            Order increment ID of the request
     *
     * @return      bool
     */
    protected function isResultOwner($orderId)
    {
        if ($this->getModel()->isReturnTokenValid($orderId, $this->getRequest()->getParam('rt')))
        {
            return true;
        }

        if ($this->isSessionOrder($orderId))
        {
            return true;
        }

        $customerSession = Mage::getSingleton('customer/session');

        return $customerSession->isLoggedIn()
            && $this->getModel()->isCustomerOrder($orderId, $customerSession->getCustomerId());
    }

    /**
     * The answer to a result request of anyone but the gateway or the customer of the order: the
     * same for any order number, given without touching the order. A notification gets 400, a
     * browser goes to the home page with no message.
     *
     * @param       bool        $isServerCallback   The request is the gateway notification address (callback=1)
     */
    protected function outsiderAnswer($isServerCallback)
    {
        if ($isServerCallback)
        {
            return $this->answerServerCallback(false, false);
        }

        return $this->_redirect('', array('_secure' => true));
    }

    /**
     * An address of the plugin for the customer of the order (return, status page) with the
     * return token of the order. Without a readable key the address has no token: the customer
     * is recognised by the session then.
     *
     * @param       string      $action             Controller action (process, status)
     * @param       string      $orderId            Order increment ID
     * @param       array       $params             More parameters of the address
     *
     * @return      string
     */
    protected function getResultUrl($action, $orderId, array $params = array())
    {
        $params = array_merge(array('_secure' => true, 'order_id' => (string) $orderId), $params);

        $token = $this->getModel()->getReturnToken((string) $orderId);
        if ($token !== '')
        {
            $params['rt'] = $token;
        }

        return Mage::getUrl("paynet/{$this->getModelCode()}/{$action}", $params);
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
     *
     * @param       string      $orderId        Order increment ID of the page
     */
    protected function successRedirect($orderId)
    {
        // Only the cart of the order just placed in this session is closed: a link of another
        // order (an old e-mail, another visitor) must not touch the cart of the visitor
        if ($this->isSessionOrder($orderId))
        {
            // Only the cart of this order: the quote of the session must be the quote of the order
            $quote = $this->getSession()->getQuote();
            $order = Mage::getModel('sales/order')->loadByIncrementId($orderId);

            if (    $quote && $quote->getId() && $order->getId() && $order->getQuoteId()
                &&  (int) $quote->getId() === (int) $order->getQuoteId())
            {
                $quote->setIsActive(false)->save();
            }
        }

        $this->paidRedirect($orderId);
    }

    /**
     * True if the order is the one just placed in this checkout session
     *
     * @param       string      $orderId        Order increment ID
     *
     * @return      bool
     */
    protected function isSessionOrder($orderId)
    {
        return (string) $orderId !== '' && (string) $orderId === (string) $this->getSession()->getLastRealOrderId();
    }

    /**
     * The page of a paid order. The order just placed in this checkout session gets the checkout
     * success page. Any other order (a link from an old e-mail, another visitor) does not use the
     * checkout session: its owner, logged in, gets the order page, anyone else the home page,
     * both with a neutral notice.
     *
     * @param       string      $orderId        Order increment ID
     */
    protected function paidRedirect($orderId)
    {
        if ($this->isSessionOrder($orderId))
        {
            return $this->_redirect('checkout/onepage/success', array('_secure' => true));
        }

        Mage::getSingleton('core/session')->addSuccess(Mage::helper('paynet')->__('payment_received'));

        try
        {
            $customerSession = Mage::getSingleton('customer/session');
            $order           = Mage::getModel('sales/order')->loadByIncrementId($orderId);

            if (    $customerSession->isLoggedIn() && $order->getId() && $order->getCustomerId()
                &&  (int) $order->getCustomerId() === (int) $customerSession->getCustomerId())
            {
                return $this->_redirect('sales/order/view', array('order_id' => $order->getId(), '_secure' => true));
            }
        }
        catch (\Throwable $e)
        {
            // The home page then
        }

        return $this->_redirect('', array('_secure' => true));
    }
}
