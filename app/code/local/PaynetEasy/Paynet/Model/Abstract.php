<?php

require_once Mage::getBaseDir('lib') . '/autoload.php';

use PaynetEasy\PaynetEasyApi\PaymentData\PaymentTransaction as PaynetTransaction;

use PaynetEasy\PaynetEasyApi\Util\Validator;
use PaynetEasy\PaynetEasyApi\Transport\CallbackResponse;

use Mage_Sales_Model_Order                                  as MageOrder;
use Mage_Sales_Model_Order_Payment_Transaction              as MageTransaction;
use PaynetEasy_Paynet_Model_System_Config_Source_Endpointmode as EndpointMode;

use PaynetEasy\PaynetEasyApi\PaymentProcessor;

use PaynetEasy\PaynetEasyApi\Exception\ResponseException;
use PaynetEasy\PaynetEasyApi\Exception\ValidationException;
use PaynetEasy\PaynetEasyApi\Exception\PaynetException;

abstract class  PaynetEasy_Paynet_Model_Abstract
extends         Mage_Payment_Model_Method_Abstract
{
    /**
     * Internal model code
     *
     * @var string
     */
    protected $_code;

    /**
     * Name for the block with additional payment method information
     *
     * @var string
     */
    protected $_formBlockType;

    /**
     * Initial API method for model payment flow
     *
     * @var string
     */
    protected $_initialApiMethod;

    /**
     * Is this payment method integrates third-party payment system?
     * 
     * @var boolean
     */
    protected $_isGateway               = true;
    
    /**
     * Can use this payment method for payment authorization?
     * 
     * @var type 
     */
    protected $_canAuthorize            = true;

    /**
     * Can use this payment method for payment capture?
     * 
     * @var type 
     */
    protected $_canCapture              = true;

    /**
     * Can use this payment method for payment voiding?
     * 
     * @var type 
     */
    protected $_canVoid                 = false;

    /**
     * Can use this payment method for regular checkout process?
     * 
     * @var type 
     */
    protected $_canUseCheckout          = true;
    
    /**
     * Can use this payment method in administration panel?
     *
     * @var boolean
     */
    protected $_canUseInternal          = false;

    /**
     * Is this payment method suitable for multi-shipping checkout?
     *
     * @var boolean
     */
    protected $_canUseForMultishipping  = false;

    /**
     * Call PaynetEasy_Paynet_Model_Saleform::initialize() or not
     *
     * @var boolean
     */
    protected $_isInitializeNeeded      = true;

    /**
     * Seconds to wait for the lock of an order
     */
    const ORDER_LOCK_TIMEOUT            = 30;

    /**
     * Code of the exception for an order that another request is processing
     */
    const LOCK_ERROR_CODE               = 423;

    /**
     * Gateway fields kept in the order transaction (see getGatewayDetails())
     */
    const RAW_DETAILS_FIELDS            = array
    (
        'status',
        'orderid',
        'client_orderid',
        'amount',
        'currency',
        'transaction-type',
        'merchant-order-id',
        'paynet-order-id',
    );

    /**
     * Instantiate state and set it to state object
     *
     * @param       string            $paymentAction
     * @param       Varien_Object     $stateObject
     */
    public function initialize($paymentAction, $stateObject)
    {
        $stateObject->setData('payment_action', $paymentAction);
        $stateObject->setState(MageOrder::STATE_PENDING_PAYMENT);
        $stateObject->setStatus('pending_payment');
        $stateObject->setIsNotified(false);
        $stateObject->save();

        if (empty($this->_code))
        {
            throw new RuntimeException('Internal model code must be setted');
        }

        if (empty($this->_formBlockType))
        {
            throw new RuntimeException('Name for the block with additional payment method information must be setted');
        }

        if (empty($this->_initialApiMethod))
        {
            throw new RuntimeException('Initial API method for model payment flow must be setted');
        }
    }

    /**
     * Return Order place redirect url
     *
     * @return string
     */
    public function getOrderPlaceRedirectUrl()
    {
        $result = array();

        preg_match('#(?<=_)[a-z]+$#i', get_called_class(), $result);

        if (empty ($result))
        {
            throw new RuntimeException('Can not get model code from model class');
        }

        $modelCode = strtolower($result[0]);

        return Mage::getUrl("paynet/{$modelCode}/redirect", array('_secure' => true));
    }

    /**
     * True if the last startSale() ended without a usable answer after the request had left:
     * the payment may have been made
     *
     * @var bool
     */
    protected $resultUnknown = false;

    /**
     * @return      bool
     */
    public function isResultUnknown()
    {
        return $this->resultUnknown;
    }

    /**
     * Starts order processing.
     * Method executes query to PaynetEasy gateway and returns response from gateway.
     * After that user must be:
     * - redirected to the Response::getRedirectUrl() (for *-form queries)
     * - payment status must be updated (for other queries)
     *
     * @param       integer                         $orderId                Order ID
     * @param       string                          $callbackUrl            Url for final payment processing
     *
     * @return      \PaynetEasy\PaynetEasyApi\Transport\Response            Gateway response object
     */
    public function startSale($orderId, $callbackUrl)
    {
        $mageOrder          = $this->getMageOrder($orderId);
        $magePayment        = $mageOrder->getPayment();

        $gatewayResponse = null;
        $markerSaved     = false;

        try
        {
            $paynetTransaction = $this->getPaynetTransaction($mageOrder, $callbackUrl);

            // A card sale is marked before its request leaves: if this request is killed (a time
            // limit of the web server, a fatal error) while the gateway approves the payment, the
            // signed notification of the gateway can still be accepted for the order.
            if ($this->_initialApiMethod === 'sale')
            {
                $magePayment->setAdditionalInformation('paynet_unknown_result', time())->save();
                $markerSaved = true;
            }

            $response = $this->executeQuery($this->_initialApiMethod, $paynetTransaction, $gatewayResponse);
        }
        catch (\Throwable $caught)
        {
            $e = $caught instanceof Exception ? $caught : new RuntimeException('Unexpected error: ' . get_class($caught));

            // A request that never left: the library says so (no connection), or the gateway answered
            // with a 4xx code (the request was not accepted). The payment is not made.
            $requestError = $e instanceof \PaynetEasy\PaynetEasyApi\Exception\RequestException;
            $neverSent    = $requestError
                         && (   (method_exists($e, 'isConnected') && !$e->isConnected())
                             || ($e->getCode() >= 400 && $e->getCode() < 500));

            // Nothing left, or the gateway answered with an error of its own (a plain gateway error,
            // the payment is not made): the order is cancelled. Anything else after the sale request
            // may have charged the card: the order is not cancelled and no new sale is started for
            // it, the merchant checks the payment.
            $definiteNo = $neverSent
                       || ($e instanceof ValidationException && !$gatewayResponse)
                       || get_class($e) === 'PaynetEasy\\PaynetEasyApi\\Exception\\PaynetException';

            if ($markerSaved && !$definiteNo)
            {
                $this->resultUnknown = true;
                $mageOrder->addStatusHistoryComment(Mage::helper('paynet')->__('payment_unknown_comment'))->save();
                throw $e;
            }

            if ($markerSaved)
            {
                $magePayment->unsAdditionalInformation('paynet_unknown_result')->save();
            }

            $this->cancelOrder($mageOrder, "Order '{$orderId}' cancelled, error occured", $this->toAdditionalData($e));

            // Nothing was sent: the customer gets the cart back to correct the data and place the
            // order again
            if (    $neverSent
                ||  (    !$gatewayResponse
                     && !$requestError
                     && !($e instanceof ResponseException)
                     && get_class($e) !== 'PaynetEasy\\PaynetEasyApi\\Exception\\PaynetException'))
            {
                $this->restoreQuote($mageOrder);
            }

            throw $e;
        }

        // The sale has a payment id: it is not unknown any more
        $magePayment->unsAdditionalInformation('paynet_unknown_result');
        $magePayment->setTransactionId($paynetTransaction->getPayment()->getPaynetId());
        $magePayment
            ->addTransaction(MageTransaction::TYPE_PAYMENT)
            ->setIsPending(true)
            ->setIsClosed(false)
            ->save();

        $mageOrder->save();
        $magePayment->save();

        return $response;
    }

    /**
     * Updates payment status.
     * Method executes query to PaynetEasy gateway and returns response from gateway.
     * After this method call must be one of the following actions:
     * - Display html from Response::getHtml() if Response::isShowHtmlNeeded() is true
     * - Update payment status if Response::isStatusUpdateNeeded() is true
     * - Continue order processing otherwise
     *
     * @param       integer                         $orderId                Order ID
     *
     * @return      \PaynetEasy\PaynetEasyApi\Transport\Response            Gateway response object
     */
    public function updateStatus($orderId)
    {
        $mageOrder          = $this->getMageOrder($orderId);
        $this->assertOwnOrder($mageOrder, $orderId);

        // A card sale without an answer has no payment id to ask about: it is looked up by the order number
        // Read again after the lookup: it, or a notification meanwhile, may have brought the payment id
        if ((string) $mageOrder->getPayment()->getLastTransId() === '')
        {
            $this->lookupLostSale($orderId);
            $mageOrder      = $this->getMageOrder($orderId);
        }

        $paynetTransaction  = $this->getPaynetTransaction($mageOrder);

        // An error (network, gateway) says nothing about the payment: the order is not cancelled.
        // A checked answer with the status "error" is a final refusal: the library reports
        // it with an exception, the order is cancelled like for "declined".
        $gatewayResponse = null;

        try
        {
            $response = $this->executeQuery('status', $paynetTransaction, $gatewayResponse);
        }
        catch (Exception $e)
        {
            // Only a status answer of this order with the status "error" is final;
            // an error answer to the request itself says nothing about the payment
            if (   $e instanceof ValidationException
                || !($e instanceof PaynetException)
                || !$gatewayResponse
                || $gatewayResponse->getType() !== 'status-response'
                || $gatewayResponse->getStatus() !== PaynetTransaction::STATUS_ERROR)
            {
                throw $e;
            }

            $response = $gatewayResponse;
        }

        // Only an order waiting for payment changes its state
        if ($mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT)
        {
            return $response;
        }

        if (!$paynetTransaction->isApproved() && !$paynetTransaction->isFinished())
        {
            return $response;
        }

        // An approved answer must be for the amount and currency of this order
        if ($paynetTransaction->isApproved())
        {
            $this->assertOrderAmountAndCurrency($response, $mageOrder);
        }

        // The customer return, the callback and this page may come together:
        // the order is changed by one of them only
        if (!$this->lockOrder($mageOrder))
        {
            return $response;
        }

        try
        {
            // The state is read again: another request may have changed the order
            $mageOrder = $this->getMageOrder($orderId);

            if ($mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT)
            {
                return $response;
            }

            if ($paynetTransaction->isApproved())
            {
                $this->completeOrder($mageOrder);
            }
            else
            {
                $this->cancelOrder($mageOrder, $this->getLastErrorMessage($paynetTransaction), $this->getGatewayDetails($response->getArrayCopy()));
            }
        }
        finally
        {
            $this->unlockOrder($mageOrder);
        }

        return $response;
    }

    /**
     * A card sale of the order without an answer (marked, no payment id): the gateway is asked for
     * the sale by the order number (a status request without the payment id). A sale of this order,
     * of the order total and currency, a sale operation created around the time of the mark, becomes
     * the payment of the order (TRUE): its status is asked as usual then. Any other answer changes
     * nothing (FALSE): the order waits as before.
     *
     * @param       string|int  $orderId        Order increment ID
     *
     * @return      bool
     */
    public function lookupLostSale($orderId)
    {
        $mageOrder   = $this->getMageOrder($orderId);
        if (!$mageOrder || !$mageOrder->getId() || $mageOrder->getPayment()->getMethod() != $this->_code)
        {
            return false;
        }

        $magePayment = $mageOrder->getPayment();
        $since       = (int) $magePayment->getAdditionalInformation('paynet_unknown_result');
        if (    $since <= 0
            ||  (string) $magePayment->getLastTransId() !== ''
            ||  $mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT)
        {
            return false;
        }

        $orderId     = (string) $mageOrder->getIncrementId();
        $config      = $this->getPaynetTransaction($mageOrder)->getQueryConfig();

        try
        {
            $request = new \PaynetEasy\PaynetEasyApi\Transport\Request(array
            (
                'login'          => $config->getLogin(),
                'client_orderid' => $orderId,
            ));
            $request
                ->setApiMethod('status')
                ->setEndPoint($config->getEndPoint())
                ->setEndPointGroup($config->getEndPointGroup())
                ->setGatewayUrl($config->getGatewayUrl())
                ->setSignature(sha1($config->getLogin() . $orderId . $config->getSigningKey()));

            $answer  = $this->getPaymentProcessor()->makeRequest($request);
        }
        catch (Exception $e)
        {
            Mage::log("Order '{$orderId}': the sale was not looked up by the order number (" . get_class($e) . ')', Zend_Log::ERR);
            return false;
        }

        $field = function ($name) use ($answer)
        {
            return isset($answer[$name]) && is_scalar($answer[$name]) ? trim((string) $answer[$name]) : '';
        };
        $paynetId = $field('paynet-order-id');

        if ($field('type') !== 'status-response' || $field('merchant-order-id') !== $orderId || !preg_match('/^[1-9][0-9]{0,18}$/', $paynetId))
        {
            if ($field('merchant-order-id') === $orderId && !($field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND'))
            {
                // Only the code of the answer goes to the log
                Mage::log("Order '{$orderId}': the sale was not found by the order number: "
                    . (preg_match('/^[a-z-]{1,20}$/', $field('status')) ? $field('status') : '?') . ' '
                    . (preg_match('/^[A-Z_]{1,64}$/', $field('error-message')) ? $field('error-message') : ''), Zend_Log::ERR);
            }
            return false;
        }

        // The same order number may belong to another shop on the endpoint or to an old database:
        // only the sale of the order total and currency, created around the time of the mark, is
        // taken (the gateway gives the time with its zone)
        $created = strtotime($field('transaction-date'));
        if (    strtolower($field('transaction-type')) !== 'sale' || !is_numeric($field('amount'))
            ||  round((float) $field('amount') * 100) != round(round((float) $mageOrder->getGrandTotal(), 2) * 100)
            ||  strtoupper($field('currency')) !== strtoupper(trim((string) $mageOrder->getOrderCurrencyCode()))
            ||  !$created || $created < $since - 600 || $created > $since + 3600)
        {
            Mage::log("Order '{$orderId}': the payment {$paynetId} found by the order number is not the sale of this order (operation, amount, currency or time), not attached", Zend_Log::ERR);
            return false;
        }

        if (!$this->lockOrder($mageOrder))
        {
            return false;
        }

        try
        {
            // Read again: a notification may have brought the payment id meanwhile
            $mageOrder   = $this->getMageOrder($orderId);
            $magePayment = $mageOrder->getPayment();
            if (    (string) $magePayment->getLastTransId() !== ''
                ||  !$magePayment->getAdditionalInformation('paynet_unknown_result')
                ||  $mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT)
            {
                return false;
            }

            $magePayment->unsAdditionalInformation('paynet_unknown_result');
            $magePayment->setAdditionalInformation('paynet_order_id', $paynetId);
            $magePayment->setLastTransId($paynetId);
            $magePayment->setTransactionId($paynetId);
            $magePayment
                ->addTransaction(MageTransaction::TYPE_PAYMENT)
                ->setIsPending(true)
                ->setIsClosed(false)
                ->save();
            $magePayment->save();
            $mageOrder->addStatusHistoryComment('PaynetEasy: the card payment ' . $paynetId
                . ', whose request got no answer, was found in the gateway and attached to the order');
            $mageOrder->save();
        }
        finally
        {
            $this->unlockOrder($mageOrder);
        }

        return true;
    }

    /**
     * Finish order processing.
     * Method checks callback data and returns object with them.
     * After that order processing result can be displayed.
     *
     * @param       integer     $orderId        Order ID
     * @param       array       $callback       Callback data from Paynet
     *
     * @return      CallbackResponse            Callback object
     */
    public function finishSale($orderId, array $callback)
    {
        $mageOrder = $this->getMageOrder($orderId);
        // Only scalar fields: an array value (status[]=1) is not data of the gateway
        $callback = array_filter($callback, 'is_scalar');
        $callbackResponse = new CallbackResponse($callback);

        $this->assertOwnOrder($mageOrder, $orderId);

        // Only an order waiting for payment changes its state. For any other order the
        // result shown is the state of the order, never the status field of the request.
        if ($mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT)
        {
            $this->noteLateApproval($mageOrder, $callback);

            return $this->orderStateResponse($mageOrder);
        }

        // The customer return, the callback and the status page may come together:
        // the order is changed by one of them only. Without the lock nothing is decided: the
        // unsigned status field of the request is not an answer, and the gateway repeats a
        // notification that was not processed.
        if (!$this->lockOrder($mageOrder))
        {
            throw new RuntimeException('The order is being processed by another request', self::LOCK_ERROR_CODE);
        }

        try
        {
            // The state is read again: another request may have changed the order
            $mageOrder = $this->getMageOrder($orderId);

            if ($mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT)
            {
                return $this->orderStateResponse($mageOrder);
            }

            $paynetTransaction = $this->getPaynetTransaction($mageOrder);
            $paynetTransaction->setStatus(PaynetTransaction::STATUS_PROCESSING);

            // A card sale that got no answer has no payment id: the id of a signed notification is
            // taken for the check. The library checks the signature (it covers the id) and, for an
            // approval, asks the gateway for the status with the amount and currency of the order.
            $magePayment = $mageOrder->getPayment();
            $adoptedId   = null;
            if (    $magePayment->getAdditionalInformation('paynet_unknown_result')
                &&  (string) $magePayment->getLastTransId() === ''
                &&  isset($callback['orderid']) && ctype_digit((string) $callback['orderid'])
                &&  strlen((string) $callback['orderid']) <= 18)
            {
                $adoptedId = (string) $callback['orderid'];
                $paynetTransaction->getPayment()->setPaynetId($adoptedId);
            }

            try
            {
                $this
                    ->getPaymentProcessor()
                    ->processCustomerReturn(new CallbackResponse($callback), $paynetTransaction);
            }
            catch (Exception $e)
            {
                // Invalid signature or data: the order is not changed.
                // A checked return with the status "error" is a final refusal,
                // the library reports it with an exception too.
                if (   $e instanceof ValidationException
                    || !($e instanceof PaynetException)
                    || !$paynetTransaction->isError()
                    || $callbackResponse->getStatus() != PaynetTransaction::STATUS_ERROR)
                {
                    throw $e;
                }
            }

            // The checked payment id becomes the id of the payment of the order
            if ($adoptedId !== null)
            {
                $magePayment->setLastTransId($adoptedId)->setAdditionalInformation('paynet_order_id', $adoptedId)->save();
                $mageOrder->addStatusHistoryComment('PaynetEasy: payment id ' . $adoptedId . ' taken from the gateway notification');
            }

            if ($paynetTransaction->isApproved())
            {
                $this->completeOrder($mageOrder);
            }
            else
            {
                $this->cancelOrder($mageOrder, $this->getLastErrorMessage($paynetTransaction), $this->getGatewayDetails($callbackResponse->getArrayCopy()));
            }
        }
        finally
        {
            $this->unlockOrder($mageOrder);
        }

        return $callbackResponse;
    }

    /**
     * A signed approval came for a cancelled order that had a payment (or a card sale without
     * an answer): the payment was made. The order is not changed (it is cancelled, its stock
     * is released); the merchant gets a private note and a log line, once for the order.
     *
     * @param       MageOrder       $mageOrder          Magento order
     * @param       array           $callback           Request fields
     */
    protected function noteLateApproval(MageOrder $mageOrder, array $callback)
    {
        $magePayment = $mageOrder->getPayment();

        if (    $mageOrder->getState() !== MageOrder::STATE_CANCELED
            ||  !isset($callback['status']) || $callback['status'] !== PaynetTransaction::STATUS_APPROVED
            ||  $magePayment->getAdditionalInformation('paynet_late_approval_noted')
            ||  !(   $magePayment->getAdditionalInformation('paynet_unknown_result')
                  || (string) $magePayment->getLastTransId() !== ''))
        {
            return;
        }

        // Only a request signed with the key of the shop is noted
        try
        {
            $response = new CallbackResponse($callback);
            $key      = $this->getPaynetTransaction($mageOrder)->getQueryConfig()->getSigningKey();
            $expected = sha1($response->getStatus() . $response->getPaymentPaynetId() . $response->getPaymentClientId() . $key);

            if (    (string) $response->getPaymentClientId() !== (string) $mageOrder->getIncrementId()
                ||  !hash_equals($expected, (string) $response->getControlCode()))
            {
                return;
            }
        }
        catch (Exception $e)
        {
            return;
        }

        $magePayment->setAdditionalInformation('paynet_late_approval_noted', 1)->save();
        $mageOrder->addStatusHistoryComment(
            'PaynetEasy: an approval of the payment came for this cancelled order. '
            . 'Check the payment in the PaynetEasy merchant interface: it may need a refund or the order a restore.'
        )->save();
        Mage::log("PaynetEasy: an approval came for the cancelled order '" . $mageOrder->getIncrementId() . "'", Zend_Log::ERR, 'exception.log', true);
    }

    /**
     * True if the request carries the gateway signature for the order: the status, the payment
     * id and the order id are signed with the key of the shop, and the payment id is the payment
     * of the order (a card sale without an answer has no id yet). A request without it is not
     * from the gateway.
     *
     * @param       string      $orderId        Order ID of the request
     * @param       array       $callback       Request fields
     *
     * @return      bool
     */
    public function isSignedRequest($orderId, array $callback)
    {
        try
        {
            $mageOrder = $this->getMageOrder($orderId);
            if (!$mageOrder || !$mageOrder->getId() || $mageOrder->getPayment()->getMethod() != $this->_code)
            {
                return false;
            }

            $response = new CallbackResponse(array_filter($callback, 'is_scalar'));
            // The key of the settings: building the transaction would load the quote (direct sale)
            $key      = (string) Mage::helper('paynet')->decryptMerchantKey($this->getConfigData('merchant_key'));
            $control  = (string) $response->getControlCode();

            if (    $key === '' || $control === ''
                ||  (string) $response->getPaymentClientId() !== (string) $mageOrder->getIncrementId()
                ||  !hash_equals(sha1($response->getStatus() . $response->getPaymentPaynetId() .
                                      $response->getPaymentClientId() . $key), $control))
            {
                return false;
            }

            // The signed ids are joined without a separator: the payment must be the one of the order
            $magePayment = $mageOrder->getPayment();
            $stored      = (string) $magePayment->getLastTransId();
            if ($stored === '')
            {
                $stored = (string) $magePayment->getAdditionalInformation('paynet_order_id');
            }

            return $stored !== ''
                ? $stored === (string) $response->getPaymentPaynetId()
                : (bool) $magePayment->getAdditionalInformation('paynet_unknown_result');
        }
        catch (Exception $e)
        {
            // The database can not be read now: the request may be a genuine notification that
            // must come again (a forged one gets the same answer and changes nothing)
            return $e instanceof PDOException || $e instanceof Zend_Db_Exception;
        }
    }

    /**
     * True if a signed request could not be processed now and the result may still come: the
     * order lock is busy, the status request failed, the gateway does not confirm the approval
     * yet or the shop failed (database). Data that do not match the payment are final.
     *
     * @param       Exception       $e
     *
     * @return      bool
     */
    public static function isTemporaryFailure(Exception $e)
    {
        if ($e->getCode() === self::LOCK_ERROR_CODE || $e instanceof PDOException || $e instanceof Zend_Db_Exception)
        {
            return true;
        }

        if (!$e instanceof ValidationException)
        {
            // Not a check of the data: a failure of the shop or of the request
            return !$e instanceof ResponseException && !$e instanceof RuntimeException && !$e instanceof InvalidArgumentException;
        }

        // The status request did not go through
        if ($e->getPrevious() !== null)
        {
            return true;
        }

        // The gateway does not report the payment as approved yet. An error answer to the status
        // request lists all fields, the status among them: it is temporary too.
        return (bool) preg_match('/not confirmed by the gateway: (.*, )?status(,|$)/', $e->getMessage());
    }

    /**
     * True if the order still waits for its payment: a failure of a request for it says nothing
     * about the payment
     *
     * @param       string      $orderId        Order ID
     *
     * @return      bool
     */
    public function isPendingPayment($orderId)
    {
        $mageOrder = $this->getMageOrder($orderId);

        return $mageOrder && $mageOrder->getId() && $mageOrder->getPayment()->getMethod() == $this->_code
            && $mageOrder->getState() == MageOrder::STATE_PENDING_PAYMENT;
    }

    /**
     * Takes the lock of the order. The lock belongs to the database connection
     * and is released by unlockOrder() or when the connection is closed.
     *
     * @param       MageOrder       $mageOrder          Magento order
     *
     * @return      boolean                             False if the lock was not received in time
     */
    protected function lockOrder(MageOrder $mageOrder)
    {
        return (bool) $this->getLockConnection()
            ->fetchOne('SELECT GET_LOCK(?, ?)', array($this->getOrderLockName($mageOrder), self::ORDER_LOCK_TIMEOUT));
    }

    /**
     * Releases the lock of the order
     *
     * @param       MageOrder       $mageOrder          Magento order
     */
    protected function unlockOrder(MageOrder $mageOrder)
    {
        try
        {
            $this->getLockConnection()
                ->fetchOne('SELECT RELEASE_LOCK(?)', array($this->getOrderLockName($mageOrder)));
        }
        catch (Exception $e)
        {
            // The lock is released when the connection is closed
        }
    }

    /**
     * @return      Varien_Db_Adapter_Interface
     */
    protected function getLockConnection()
    {
        return Mage::getSingleton('core/resource')->getConnection('core_write');
    }

    /**
     * Lock name: one per order of this shop (lock names are common for the database server)
     *
     * @param       MageOrder       $mageOrder          Magento order
     *
     * @return      string
     */
    protected function getOrderLockName(MageOrder $mageOrder)
    {
        $config = $this->getLockConnection()->getConfig();
        $dbName = is_array($config) && isset($config['dbname']) ? $config['dbname'] : '';

        return 'paynet_' . sha1($dbName . '|' . $mageOrder->getResource()->getMainTable() . '|' . $mageOrder->getId());
    }

    /**
     * Text of the last payment transaction error
     *
     * @param       PaynetTransaction       $paynetTransaction      PaynetEasy payment transaction
     *
     * @return      string
     */
    protected function getLastErrorMessage(PaynetTransaction $paynetTransaction)
    {
        $error = $paynetTransaction->getLastError();

        return $error ? (string) $error->getMessage() : '';
    }

    /**
     * Gateway fields kept in the order transaction. Cookies, card data and
     * any other request fields are not kept.
     *
     * @param       array           $data           Gateway answer or callback data
     *
     * @return      array                           Gateway fields only
     */
    protected function getGatewayDetails(array $data)
    {
        $details = array();

        foreach (self::RAW_DETAILS_FIELDS as $field)
        {
            if (isset($data[$field]) && is_scalar($data[$field]))
            {
                $details[$field] = (string) $data[$field];
            }
        }

        return $details;
    }

    /**
     * Checks the amount and the currency of an approved gateway answer with the order.
     * The status answer always has them: an answer without them is not accepted.
     *
     * @param       ArrayAccess|array       $answer         Gateway answer
     * @param       MageOrder               $mageOrder      Magento order
     *
     * @throws      ValidationException                     Amount or currency missing or differ from the order
     */
    protected function assertOrderAmountAndCurrency($answer, MageOrder $mageOrder)
    {
        foreach (array('amount', 'currency') as $field)
        {
            if (!isset($answer[$field]) || !is_scalar($answer[$field]) || trim((string) $answer[$field]) === '')
            {
                throw new ValidationException("Approved answer has no {$field}");
            }
        }

        $amount   = trim((string) $answer['amount']);
        $expected = round((float) $mageOrder->getGrandTotal(), 2);

        if (!is_numeric($amount) || round((float) $amount * 100) != round($expected * 100))
        {
            throw new ValidationException("Approved amount '{$amount}' does not equal the order amount");
        }

        $currency      = strtoupper(trim((string) $answer['currency']));
        $orderCurrency = strtoupper(trim((string) $mageOrder->getOrderCurrencyCode()));

        if ($currency !== $orderCurrency)
        {
            throw new ValidationException("Approved currency '{$currency}' does not equal the order currency");
        }
    }

    /**
     * Get service for payment processing
     *
     * @return \PaynetEasy\PaynetEasyApi\PaymentProcessor
     */
    protected function getPaymentProcessor()
    {
        static $processor = null;

        if (empty($processor))
        {
            $processor = new PaymentProcessor;
        }

        return $processor;
    }

    /**
     * Get Magento order object by ID
     *
     * @param       int                         $orderId            Order ID
     *
     * @return      Mage_Sales_Model_Order                          Order object
     */
    /**
     * Checks that the order exists and is paid with this payment method
     *
     * @param       MageOrder|null      $mageOrder          Magento order
     * @param       string              $orderId            Order ID from the request
     */
    protected function assertOwnOrder($mageOrder, $orderId)
    {
        if (!$mageOrder || !$mageOrder->getId()
            || $mageOrder->getPayment()->getMethod() != $this->_code)
        {
            throw new ResponseException("Order with id '" . (int) $orderId . "' not found");
        }
    }

    protected function getMageOrder($orderId)
    {
        return Mage::getModel('sales/order')->loadByIncrementId($orderId);
    }

    /**
     * Get PaynetEasy payment transaction object by Magento order object
     *
     * @param       MageOrder       $mageOrder          Magento order
     * @param       string          $redirectUrl        Url for final payment processing
     *
     * @return      PaynetTransaction                   PaynetEasy payment transaction
     */
    protected function getPaynetTransaction(MageOrder $mageOrder, $redirectUrl = null)
    {
        $paynetTransaction  = new PaynetTransaction;

        $this->addPaymentData($paynetTransaction, $mageOrder);
        $this->addCustomerData($paynetTransaction, $mageOrder);
        $this->addBillingAdressData($paynetTransaction, $mageOrder);
        $this->addQueryConfigData($paynetTransaction, $redirectUrl);

        return $paynetTransaction;
    }

    /**
     * Add payment data to PaynetEasy payment transaction
     *
     * @param       PaynetTransaction       $paynetTransaction      PaynetEasy payment transaction
     * @param       MageOrder               $mageOrder              Magento order
     *
     * @return      PaynetTransaction                               PaynetEasy payment transaction
     */
    protected function addPaymentData(PaynetTransaction $paynetTransaction, MageOrder $mageOrder)
    {
        $paynetTransaction
            ->getPayment()
            ->setClientId($mageOrder->getIncrementId())
            ->setPaynetId($mageOrder->getPayment()->getLastTransId())
            ->setDescription($this->getPaynetPaymentDescription($mageOrder))
            // Two decimals: the stored total has four, and is too long for the gateway from 1 000 000
            ->setAmount(number_format(round((float) $mageOrder->getGrandTotal(), 2), 2, '.', ''))
            ->setCurrency($mageOrder->getOrderCurrencyCode())
        ;
    }

    /**
     * Add customer data to PaynetEasy payment
     *
     * @param       PaynetTransaction       $paynetTransaction      PaynetEasy payment transaction
     * @param       MageOrder               $mageOrder              Magento order
     *
     * @return      PaynetTransaction                               PaynetEasy payment transaction
     */
    protected function addCustomerData(PaynetTransaction $paynetTransaction, MageOrder $mageOrder)
    {
        $mageAddress = $mageOrder->getBillingAddress();

        $paynetTransaction
            ->getPayment()
            ->getCustomer()
            ->setEmail($mageAddress->getEmail())
            ->setFirstName($mageOrder->getCustomerFirstname())
            ->setLastName($mageOrder->getCustomerLastname())
            ->setIpAddress($mageOrder->getRemoteIp())
        ;
    }

    /**
     * Add customer data to PaynetEasy payment
     *
     * @param       PaynetTransaction       $paynetTransaction      PaynetEasy payment transaction
     * @param       MageOrder               $mageOrder              Magento order
     *
     * @return      PaynetTransaction                               PaynetEasy payment transaction
     */
    protected function addBillingAdressData(PaynetTransaction $paynetTransaction, MageOrder $mageOrder)
    {
        $mageAddress = $mageOrder->getBillingAddress();

        $paynetTransaction
            ->getPayment()
            ->getBillingAddress()
            ->setCountry($mageAddress->getCountryId())
            // City and street up to 50 characters, postcode up to 10, a phone of 6-15
            // characters: the limits of the gateway
            ->setCity(self::cut($mageAddress->getCity(), 50))
            ->setFirstLine(self::cut($mageAddress->getStreet1(), 50))
            ->setZipCode(self::cut($mageAddress->getPostcode(), 10))
            ->setPhone(self::gatewayPhone($mageAddress->getTelephone()))
        ;

        if (Validator::validateByRule($mageAddress->getRegionCode(), Validator::COUNTRY, false))
        {
            $paynetTransaction
                ->getPayment()
                ->getBillingAddress()
                ->setState($mageAddress->getRegionCode())
            ;
        }
    }

    /**
     * Add credit card data to PaynetEasy payment
     *
     * @param       PaynetTransaction       $paynetTransaction      PaynetEasy payment transaction
     * @param       MageOrder               $mageOrder              Magento order
     *
     * @return      PaynetTransaction                               PaynetEasy payment transaction
     */
    protected function addCreditCardData(PaynetTransaction $paynetTransaction, MageOrder $mageOrder)
    {
        $magePayment        = Mage::getModel('sales/quote')
            ->load($mageOrder->getQuoteId())
            ->getPayment()
        ;

        $card = method_exists($this, 'takeCardData')
              ? $this->takeCardData()
              : array('number' => '', 'cid' => '', 'owner' => '', 'month' => '', 'year' => '');

        // The holder and the expiry date come with the card data of the session; an order
        // placed by an earlier version still has them in the payment of the quote
        $owner = $card['owner'] !== '' ? $card['owner'] : (string) $magePayment->getCcOwner();
        $month = $card['month'] !== '' ? $card['month'] : (string) $magePayment->getCcExpMonth();
        $year  = $card['year']  !== '' ? $card['year']  : (string) $magePayment->getCcExpYear();

        $paynetTransaction
            ->getPayment()
            ->getCreditCard()
            ->setCardPrintedName($owner)
            ->setCreditCardNumber($card['number'])
            ->setExpireMonth($month)
            ->setExpireYear(substr($year, 2))
            ->setCvv2($card['cid'])
        ;

        // The payment of the order keeps only the last four digits: the holder and the
        // expiry date copied from the quote are removed (saved with the payment or the order)
        $mageOrder->getPayment()
            ->setCcOwner(null)
            ->setCcExpMonth(null)
            ->setCcExpYear(null)
        ;
    }

    /**
     * Add query config data to PaynetEasy payment transaction
     *
     * @param       PaynetTransaction       $paynetTransaction      PaynetEasy payment transaction
     * @param       string                  $redirectUrl            Url for final payment processing
     *
     * @return      PaynetTransaction                               PaynetEasy payment transaction
     */
    protected function addQueryConfigData(PaynetTransaction $paynetTransaction, $redirectUrl = null)
    {
        $queryConfig = $paynetTransaction->getQueryConfig();
        
        $queryConfig 
            ->setLogin($this->getConfigData('merchant_login'))
            ->setSigningKey(Mage::helper('paynet')->decryptMerchantKey($this->getConfigData('merchant_key')))
            ->setGatewayMode($this->getConfigData('gateway_mode'))
            ->setGatewayUrlSandbox($this->getConfigData('sandbox_api_url'))
            ->setGatewayUrlProduction($this->getConfigData('production_api_url'))
        ;

        if ($this->getConfigData('endpoint_mode') == EndpointMode::ENDPOINT_MODE_SIMPLE) {
            $queryConfig->setEndPoint($this->getConfigData('endpoint_id'));
        }
        elseif ($this->getConfigData('endpoint_mode') == EndpointMode::ENDPOINT_MODE_GROUP) {
            $queryConfig->setEndPointGroup($this->getConfigData('endpoint_id'));
        }
        else {
            throw new InvalidArgumentException("Unknown endpoint mode: '{$this->getConfigData('endpoint_mode')}'");
        }
        
        if (Validator::validateByRule($redirectUrl, Validator::URL, false))
        {
            $queryConfig
                ->setRedirectUrl($redirectUrl)
                // The gateway's own notification has its own address (callback=1):
                // it is answered at once, without a redirect
                ->setCallbackUrl($redirectUrl . (strpos($redirectUrl, '?') === false ? '?' : '&') . 'callback=1')
            ;
        }
    }

    /**
     * Get PaynetEasy payment description by magento order
     *
     * @param       MageOrder      $order      Magento order
     *
     * @return      string                     PaynetEasy order description
     */
    protected function getPaynetPaymentDescription(MageOrder $order)
    {
        return  Mage::helper('paynet')->__('shopping_in') . ': ' .
                Mage::app()->getStore($order->getStoreId())->getGroup()->getName() . '; ' .
                Mage::helper('paynet')->__('order_id') . ': ' . $order->getIncrementId();
    }

    /**
     * Cancel Magento order
     *
     * @param   MageOrder       $order          Order
     * @param   string          $message        Cancel message
     */
    protected function cancelOrder(MageOrder $order, $message, array $errorData = array())
    {
        $order->addStatusToHistory(MageOrder::STATE_CANCELED, Mage::helper('paynet')->__('cutomer_returned'));
        $order->addStatusToHistory(MageOrder::STATE_CANCELED, $message);
        
        $order->cancel()
              ->setState(MageOrder::STATE_CANCELED, true, '', true)
              ->sendOrderUpdateEmail()
              ->save();
        
        $payment = $order->getPayment();
        $payment->setStatus(self::STATUS_DECLINED);
        $payment->setIsTransactionDenied(true);
        $payment->save();
        
        $transaction = $payment->getTransaction($payment->getLastTransId());
        
        if (is_object($transaction)) {
            $transaction->setAdditionalInformation(MageTransaction::RAW_DETAILS, $errorData);
            
            $transaction->save();
        }
    }

    /**
     * Complete Magento order processing
     *
     * @param   MageOrde        $order          Order
     */
    protected function completeOrder(MageOrder $order)
    {
        $order->addStatusToHistory(MageOrder::STATE_PROCESSING, Mage::helper('paynet')->__('cutomer_returned'));
        
        if ($order->canInvoice()) {
            $invoice = $order->prepareInvoice();
            $invoice->register()->capture();
            
            Mage::getModel('core/resource_transaction')
                ->addObject($invoice)
                ->addObject($invoice->getOrder())
                ->save();
        }
        
        $order->setState(MageOrder::STATE_PROCESSING, true, '', true)
              ->sendOrderUpdateEmail()
              ->save();
        
        $payment = $order->getPayment();
        $payment->setStatus(self::STATUS_APPROVED);
        $payment->setIsTransactionApproved(true);
        $payment->save();
        
        $order->save();
    }
    
    /**
     * Executes a query; when it fails, $gatewayResponse gets the answer of the gateway,
     * or stays NULL when there was none (nothing sent, or no answer).
     *
     * @param       string                  $queryName
     * @param       PaynetTransaction       $paynetTransaction
     * @param       mixed                   $gatewayResponse
     *
     * @return      \PaynetEasy\PaynetEasyApi\Transport\Response
     */
    protected function executeQuery($queryName, PaynetTransaction $paynetTransaction, &$gatewayResponse)
    {
        $processor = new PaymentProcessor;
        $processor->setHandler(PaymentProcessor::HANDLER_CATCH_EXCEPTION,
            function (Exception $e, $transaction, $response = null) use (&$gatewayResponse)
            {
                $gatewayResponse = $response;
                throw $e;
            });

        return $processor->executeQuery($queryName, $paynetTransaction);
    }

    /**
     * The result of an order that does not wait for payment, from its state.
     *
     * @param       MageOrder       $mageOrder
     *
     * @return      CallbackResponse
     */
    protected function orderStateResponse(MageOrder $mageOrder)
    {
        $paid = in_array($mageOrder->getState(), array(MageOrder::STATE_PROCESSING, MageOrder::STATE_COMPLETE), true)
             && (float) $mageOrder->getTotalPaid() > 0;

        return new CallbackResponse(array('status' => $paid ? PaynetTransaction::STATUS_APPROVED : PaynetTransaction::STATUS_DECLINED));
    }

    /**
     * Gives the customer the cart of the order back (the order was not paid).
     *
     * @param       MageOrder       $mageOrder
     */
    protected function restoreQuote(MageOrder $mageOrder)
    {
        try
        {
            $quote = Mage::getModel('sales/quote')->load($mageOrder->getQuoteId());
            if ($quote->getId())
            {
                $quote->setIsActive(1)->setReservedOrderId(null)->save();
                Mage::getSingleton('checkout/session')->replaceQuote($quote);
            }
        }
        catch (Exception $e)
        {
            Mage::log('The cart of the order was not restored: ' . self::safeErrorText($e), Zend_Log::ERR);
        }
    }

    /**
     * The phone in the form the gateway takes (6-15 characters), or an empty string.
     *
     * @param       string      $phone
     *
     * @return      string
     */
    public static function gatewayPhone($phone)
    {
        $phone  = trim((string) $phone);
        $digits = preg_replace('/\D+/', '', $phone);
        $phone  = ($digits !== '' && strpos($phone, '+') === 0 ? '+' : '') . $digits;

        return strlen($phone) >= 6 && strlen($phone) <= 15 ? $phone : '';
    }

    /**
     * The text cut to the given number of characters.
     *
     * @param       string      $text
     * @param       integer     $length
     *
     * @return      string
     */
    public static function cut($text, $length)
    {
        $text = trim((string) $text);

        return function_exists('mb_substr') ? mb_substr($text, 0, $length, 'UTF-8') : substr($text, 0, $length);
    }

    /**
     * Converts exception to string and returns it as transaction additional information array.
     * 
     * @param       Exception       $e          Exception to convert.
     * 
     * @return      array           Converted exception data.
     */
    protected function toAdditionalData(Exception $e) {
        return array('exception' => self::safeErrorText($e));
    }

    /**
     * Error text for logs and order data: without field values (card data may be
     * among them) and without the stack trace.
     *
     * @param       Exception       $e
     *
     * @return      string
     */
    public static function safeErrorText(Exception $e)
    {
        $message = preg_replace("/Value '[^']*'/i", "Value '***'", $e->getMessage());
        $message = preg_replace('/\d{6,}/', '***', $message);

        return get_class($e) . ': ' . $message;
    }
}
