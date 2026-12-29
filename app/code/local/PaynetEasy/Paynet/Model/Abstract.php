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
     * Code of the exception for a processing failure that may pass (the notification comes again)
     */
    const TEMPORARY_ERROR_CODE          = 503;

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
     * Orders (increment IDs) blocked by blockAutoAttach() in this request
     *
     * @var array
     */
    protected $autoAttachBlockedOrders = array();

    /**
     * True while the gateway's server notification (callback=1) is processed
     *
     * @var bool
     */
    protected $serverCallback = false;

    /**
     * True in the cron job (see PaynetEasy_Paynet_Model_Cron): there is no customer session
     *
     * @var bool
     */
    protected $background = false;

    /**
     * True if the last lookupLostSale() got the exact answer that the gateway has no sale with
     * the order number (error ORDER_NOT_FOUND)
     *
     * @var bool
     */
    protected $lastLookupNotFound = false;

    /**
     * Seconds after the mark of a card sale without an answer before the cron job acts on it
     * (a sale the gateway does not know is taken as not made then)
     */
    const UNKNOWN_RELEASE_SECONDS       = 1800;

    /**
     * Seconds after the mark before the merchant is told once that the result is still not known
     */
    const UNKNOWN_NOTE_SECONDS          = 86400;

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
     * @param       string|int                      $orderId                Order increment ID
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
            // Card data is taken from the session for the sale request only
            $this->addSaleData($paynetTransaction, $mageOrder);

            // A card sale is marked before its request leaves: if this request is killed (a time
            // limit of the web server, a fatal error) while the gateway approves the payment, the
            // signed notification of the gateway can still be accepted for the order.
            if ($this->_initialApiMethod === 'sale')
            {
                $magePayment->setAdditionalInformation('paynet_unknown_result', time())
                    ->setAdditionalInformation('paynet_unknown_config', $this->getGatewayConfigKey())
                    ->save();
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

        $paynetId = (string) $paynetTransaction->getPayment()->getPaynetId();

        // The id of the answer is checked before anything is saved with it. An id that is not a
        // payment id: the "no answer" mark stays, no transaction is created, no payment is attached
        // to the order automatically (a lookup by the order number could find another payment),
        // and the merchant checks the payment.
        if (!self::isPaynetId($paynetId))
        {
            $this->resultUnknown = true;
            Mage::log("Order '{$orderId}': the gateway answered the sale without a valid payment id", Zend_Log::ERR, null, true);

            $this->blockAutoAttach($mageOrder);

            $shownId = substr((string) preg_replace('/[^0-9A-Za-z_-]+/', '', $paynetId), 0, 32);
            $this->addPrivateNote($mageOrder, 'PaynetEasy: the gateway answered the card payment request with '
                . ($shownId !== '' ? "the id '" . $shownId . "', which is not a valid payment id" : 'no payment id')
                . '. No payment is attached to this order automatically. Check the payment in the PaynetEasy'
                . ' merchant interface before any action with the order.');

            throw new RuntimeException('The gateway answered the sale without a valid payment id');
        }

        try
        {
            // The sale has a payment id: it is not unknown any more
            $magePayment->unsAdditionalInformation('paynet_unknown_result');
            $magePayment->setTransactionId($paynetId);
            $magePayment
                ->addTransaction(MageTransaction::TYPE_PAYMENT)
                ->setIsPending(true)
                ->setIsClosed(false)
                ->save();

            $mageOrder->save();
            $magePayment->save();
        }
        catch (\Throwable $caught)
        {
            // The gateway has the sale, the order was not updated with it: the payment may be made,
            // the order is not cancelled and the merchant checks the payment
            $this->resultUnknown = true;
            Mage::log("Order '{$orderId}': the started payment was not saved with the order: " . self::safeErrorText($caught), Zend_Log::ERR, null, true);

            // The id is valid (checked above)
            $this->keepStartedPaymentId($mageOrder, $paynetId);

            $this->addPrivateNote($mageOrder, 'PaynetEasy: the payment ' . $paynetId
                . ' was started in the gateway, but the order was not updated with it. Check the payment'
                . ' in the PaynetEasy merchant interface before any action with the order.');

            throw $caught instanceof Exception ? $caught : new RuntimeException('Unexpected error: ' . get_class($caught));
        }

        return $response;
    }

    /**
     * Keeps the payment id the gateway gave for the sale when the order could not be saved with it:
     * in the payment of the order read again (its other data, the "no answer" mark among them,
     * stay as saved) and, in case the database fails, in the checkout session. The lookup by the
     * order number then takes only the sale with this id.
     *
     * @param       MageOrder       $mageOrder          Magento order
     * @param       string          $paynetId           Payment id from the gateway
     */
    protected function keepStartedPaymentId(MageOrder $mageOrder, $paynetId)
    {
        try
        {
            Mage::getSingleton('checkout/session')->setPaynetEasyStartedPayment(array
            (
                'order' => (string) $mageOrder->getIncrementId(),
                'id'    => (string) $paynetId,
            ));
        }
        catch (\Throwable $e)
        {
            Mage::log("Order '" . $mageOrder->getIncrementId() . "': the payment id was not kept in the session: " . self::safeErrorText($e), Zend_Log::ERR, null, true);
        }

        try
        {
            $payment = Mage::getModel('sales/order_payment')->load($mageOrder->getPayment()->getId());
            if ($payment->getId() && (string) $payment->getLastTransId() === '')
            {
                $payment->setAdditionalInformation('paynet_order_id', (string) $paynetId)->save();
            }
        }
        catch (\Throwable $e)
        {
            Mage::log("Order '" . $mageOrder->getIncrementId() . "': the payment id was not kept with the payment: " . self::safeErrorText($e), Zend_Log::ERR, null, true);
        }
    }

    /**
     * Blocks the automatic attachment of a payment to the order (the lookup by the order number,
     * a payment id taken from a notification): the sale answer had no valid payment id. Kept in
     * the payment of the order read again (its other data stay as saved) and in the checkout
     * session in case the database fails.
     *
     * @param       MageOrder       $mageOrder          Magento order
     */
    protected function blockAutoAttach(MageOrder $mageOrder)
    {
        // For the rest of this request too, whatever could be saved
        $this->autoAttachBlockedOrders[(string) $mageOrder->getIncrementId()] = true;

        try
        {
            Mage::getSingleton('checkout/session')->setPaynetEasyNoAutoAttach((string) $mageOrder->getIncrementId());
        }
        catch (\Throwable $e)
        {
            Mage::log("Order '" . $mageOrder->getIncrementId() . "': the block of the automatic attachment was not kept in the session: " . self::safeErrorText($e), Zend_Log::ERR, null, true);
        }

        try
        {
            $payment = Mage::getModel('sales/order_payment')->load($mageOrder->getPayment()->getId());
            if ($payment->getId())
            {
                $payment->setAdditionalInformation('paynet_no_auto_attach', 1)->save();
            }
        }
        catch (\Throwable $e)
        {
            Mage::log("Order '" . $mageOrder->getIncrementId() . "': the block of the automatic attachment was not saved: " . self::safeErrorText($e), Zend_Log::ERR, null, true);
        }
    }

    /**
     * True if a payment must not be attached to the order automatically (see blockAutoAttach())
     *
     * @param       MageOrder       $mageOrder          Magento order
     *
     * @return      bool
     */
    protected function isAutoAttachBlocked(MageOrder $mageOrder)
    {
        if (    isset($this->autoAttachBlockedOrders[(string) $mageOrder->getIncrementId()])
            ||  $mageOrder->getPayment()->getAdditionalInformation('paynet_no_auto_attach'))
        {
            return true;
        }

        // The cron job has no customer session: only the saved block counts
        if ($this->background)
        {
            return false;
        }

        try
        {
            return (string) Mage::getSingleton('checkout/session')->getPaynetEasyNoAutoAttach() === (string) $mageOrder->getIncrementId();
        }
        catch (\Throwable $e)
        {
            // The session can not be read. The gateway's notification is answered with 503 and
            // comes again (a "blocked" answer would end it); a customer return takes nothing.
            if ($this->serverCallback)
            {
                throw new RuntimeException('The checkout session can not be read: ' . self::safeErrorText($e), self::TEMPORARY_ERROR_CODE);
            }

            return true;
        }
    }

    /**
     * Marks the requests of this model as the gateway's server notification (callback=1)
     *
     * @param       bool        $serverCallback
     *
     * @return      $this
     */
    public function setServerCallback($serverCallback)
    {
        $this->serverCallback = (bool) $serverCallback;

        return $this;
    }

    /**
     * True for a payment id of the gateway: 1 to 19 digits without a leading zero. The same check
     * for every path that takes an id (the sale answer, the lookup, a notification).
     *
     * @param       mixed       $paynetId
     *
     * @return      bool
     */
    public static function isPaynetId($paynetId)
    {
        return is_scalar($paynetId) && (bool) preg_match('/^[1-9][0-9]{0,18}$/D', (string) $paynetId);
    }

    /**
     * The payment id the gateway gave for the sale of the order, kept by keepStartedPaymentId(),
     * or an empty string
     *
     * @param       MageOrder       $mageOrder          Magento order
     *
     * @return      string
     */
    protected function getStartedPaymentId(MageOrder $mageOrder)
    {
        $known = (string) $mageOrder->getPayment()->getAdditionalInformation('paynet_order_id');
        if ($known !== '')
        {
            return $known;
        }

        return $this->getSessionStartedPaymentId($mageOrder);
    }

    /**
     * The payment id of the sale kept in the checkout session only (the payment of the order could
     * not be saved with it), or an empty string. It only narrows what is attached: the session is
     * never the only proof for attaching a payment.
     *
     * @param       MageOrder       $mageOrder          Magento order
     *
     * @return      string
     */
    protected function getSessionStartedPaymentId(MageOrder $mageOrder)
    {
        // The cron job has no customer session
        if ($this->background)
        {
            return '';
        }

        try
        {
            $kept = Mage::getSingleton('checkout/session')->getPaynetEasyStartedPayment();
        }
        catch (\Throwable $e)
        {
            return '';
        }

        return is_array($kept) && isset($kept['order'], $kept['id'])
            && (string) $kept['order'] === (string) $mageOrder->getIncrementId()
            ? (string) $kept['id']
            : '';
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
        // the order is changed by one of them only. While another request has the order,
        // the result shown is the state of the order: a paid order, or the wait page.
        if (!$this->lockOrder($mageOrder))
        {
            return $this->waitOrStateResponse($orderId, $response);
        }

        try
        {
            // The state is read again: another request may have changed the order
            $mageOrder = $this->getMageOrder($orderId);

            if ($mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT)
            {
                return $this->waitOrStateResponse($orderId, $response);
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
     * Marks the requests of this model as made by the cron job: there is no customer session
     *
     * @param       bool        $background
     *
     * @return      $this
     */
    public function setBackground($background)
    {
        $this->background = (bool) $background;

        return $this;
    }

    /**
     * Settles a card sale without an answer for the cron job (see PaynetEasy_Paynet_Model_Cron).
     * The order waits for payment, its sale is marked and has no payment id:
     * - the mark is younger than UNKNOWN_RELEASE_SECONDS: nothing is done ("young");
     * - the gateway has a matching sale with the order number: it is attached and its status is
     *   asked as on the status page ("attached");
     * - the gateway has no sale with the order number (exact ORDER_NOT_FOUND): the sale was not
     *   made, the order is cancelled with a private note ("cancelled"). The mark stays, so a late
     *   approval of the gateway is still noted for the merchant;
     * - the gateway answer decides nothing (several sales with the number, no answer): the order
     *   waits; after UNKNOWN_NOTE_SECONDS the merchant is told once ("noted", otherwise "waiting").
     *
     * @param       string|int      $orderId        Order increment ID
     *
     * @return      string                          What was done
     */
    public function reconcileUnknownOrder($orderId)
    {
        $mageOrder = $this->getMageOrder($orderId);
        $this->assertOwnOrder($mageOrder, $orderId);

        $magePayment = $mageOrder->getPayment();
        $since       = (int) $magePayment->getAdditionalInformation('paynet_unknown_result');
        if (    $mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT
            ||  $since <= 0
            ||  (string) $magePayment->getLastTransId() !== '')
        {
            return 'skipped';
        }

        if (time() - $since < self::UNKNOWN_RELEASE_SECONDS)
        {
            return 'young';
        }

        // After a day the merchant has been told: the gateway is asked once an hour then
        if (    time() - $since >= self::UNKNOWN_NOTE_SECONDS
            &&  $magePayment->getAdditionalInformation('paynet_unresolved_noted')
            &&  (int) date('i') >= 15)
        {
            return 'waiting';
        }

        if ($this->lookupLostSale($orderId))
        {
            try
            {
                $this->updateStatus($orderId);
            }
            catch (\Throwable $e)
            {
                // The payment is attached: its notification or the status page settles the order
                Mage::log("Order '{$orderId}': the status of the attached payment was not read (" . get_class($e) . ')', Zend_Log::ERR, null, true);
            }

            return 'attached';
        }

        if ($this->lastLookupNotFound)
        {
            if (!$this->lockOrder($mageOrder))
            {
                return 'busy';
            }
            $locked = true;

            try
            {
                // Read again: a notification may have brought the payment meanwhile
                $mageOrder   = $this->getMageOrder($orderId);
                $magePayment = $mageOrder->getPayment();
                if (    $mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT
                    ||  !$magePayment->getAdditionalInformation('paynet_unknown_result')
                    ||  (string) $magePayment->getLastTransId() !== ''
                    ||  (string) $magePayment->getAdditionalInformation('paynet_order_id') !== ''
                    ||  $this->isAutoAttachBlocked($mageOrder))
                {
                    return 'skipped';
                }

                // The gateway was asked with other settings than the sale (another login, endpoint
                // or mode, or a mark of an earlier version): its answer does not prove that the sale
                // was not made, the order is left to the merchant
                if ((string) $magePayment->getAdditionalInformation('paynet_unknown_config') !== $this->getGatewayConfigKey())
                {
                    $this->unlockOrder($mageOrder);
                    $locked = false;

                    return $this->noteUnresolved($orderId, 'PaynetEasy: the result of the card payment of this order is not known, and the gateway settings have changed since the payment was sent. '
                        . 'Check the payment in the PaynetEasy merchant interface before any action with the order.') ? 'noted' : 'waiting';
                }

                $this->cancelOrder($mageOrder, 'PaynetEasy: the card payment request of this order got no answer, and the gateway has no payment with the order number '
                    . round((time() - $since) / 60) . ' minutes later. The payment was not made: the order is cancelled.');
            }
            finally
            {
                if ($locked)
                {
                    $this->unlockOrder($mageOrder);
                }
            }

            return 'cancelled';
        }

        if (time() - $since >= self::UNKNOWN_NOTE_SECONDS)
        {
            return $this->noteUnresolved($orderId, 'PaynetEasy: the result of the card payment of this order is still not known. '
                . 'Check the payment in the PaynetEasy merchant interface before any action with the order.') ? 'noted' : 'waiting';
        }

        return 'waiting';
    }

    /**
     * One private note for an order whose card payment result is still not known: under the order
     * lock, only while the order still waits for payment with the mark and without a payment id
     *
     * @param       string|int      $orderId        Order increment ID
     * @param       string          $text           Note text
     *
     * @return      bool                            True if the note was written now
     */
    protected function noteUnresolved($orderId, $text)
    {
        $mageOrder = $this->getMageOrder($orderId);
        if (!$this->lockOrder($mageOrder))
        {
            return false;
        }

        try
        {
            $mageOrder   = $this->getMageOrder($orderId);
            $magePayment = $mageOrder->getPayment();
            if (    $mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT
                ||  !$magePayment->getAdditionalInformation('paynet_unknown_result')
                ||  (string) $magePayment->getLastTransId() !== ''
                ||  $magePayment->getAdditionalInformation('paynet_unresolved_noted'))
            {
                return false;
            }

            $mageOrder->addStatusHistoryComment($text)
                ->setIsCustomerNotified(false)
                ->setIsVisibleOnFront(0)
                ->save();
            $magePayment->setAdditionalInformation('paynet_unresolved_noted', 1)->save();

            return true;
        }
        finally
        {
            $this->unlockOrder($mageOrder);
        }
    }

    /**
     * Short key of the gateway settings the requests are sent with (login, endpoint, mode and the
     * gateway address): a sale and a later lookup with another key went to different places
     *
     * @return      string
     */
    protected function getGatewayConfigKey()
    {
        $mode = (string) $this->getConfigData('gateway_mode');

        return substr(sha1(implode('|', array(
            (string) $this->getConfigData('merchant_login'),
            (string) $this->getConfigData('endpoint_mode'),
            (string) $this->getConfigData('endpoint_id'),
            $mode,
            (string) $this->getConfigData($mode === 'production' ? 'production_api_url' : 'sandbox_api_url'),
        ))), 0, 16);
    }

    /**
     * A card sale of the order without an answer (marked, no payment id): the gateway is asked for
     * the sale by the order number (a status request without the payment id). A sale of this order,
     * of the order total and currency, a sale operation created around the time of the mark, becomes
     * the payment of the order (TRUE): its status is asked as usual then. Any other answer changes
     * nothing (FALSE): the order waits as before.
     *
     * When the gateway gave the payment id of the sale but the order could not be saved with it
     * (see keepStartedPaymentId()), the status of exactly this payment is asked instead, and only
     * an answer that names this order and this payment id is attached.
     *
     * @param       string|int  $orderId        Order increment ID
     *
     * @return      bool
     */
    public function lookupLostSale($orderId)
    {
        $this->lastLookupNotFound = false;
        $mageOrder   = $this->getMageOrder($orderId);
        if (!$mageOrder || !$mageOrder->getId() || $mageOrder->getPayment()->getMethod() != $this->_code)
        {
            return false;
        }

        $magePayment = $mageOrder->getPayment();
        $since       = (int) $magePayment->getAdditionalInformation('paynet_unknown_result');
        $knownId     = $this->getStartedPaymentId($mageOrder);
        if (    ($since <= 0 && $knownId === '')
            ||  ($knownId !== '' && !self::isPaynetId($knownId))
            ||  $this->isAutoAttachBlocked($mageOrder)
            ||  (string) $magePayment->getLastTransId() !== ''
            ||  $mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT)
        {
            return false;
        }

        $orderId     = (string) $mageOrder->getIncrementId();

        try
        {
            // The known payment id is asked by its id; otherwise the sale is asked by the order number
            $answer  = $this->requestStatusAnswer($orderId, $knownId);
        }
        catch (\Throwable $e)
        {
            Mage::log("Order '{$orderId}': the sale was not looked up by the order number (" . get_class($e) . ')', Zend_Log::ERR, null, true);
            return false;
        }

        $field = function ($name) use ($answer)
        {
            return isset($answer[$name]) && is_scalar($answer[$name]) ? trim((string) $answer[$name]) : '';
        };
        $paynetId = $field('paynet-order-id');

        if ($field('type') !== 'status-response' || $field('merchant-order-id') !== $orderId || !self::isPaynetId($paynetId))
        {
            // The gateway has no sale with the order number (only asked by the order number)
            $this->lastLookupNotFound = $knownId === '' && $field('merchant-order-id') === $orderId
                && $field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND';

            if ($field('merchant-order-id') === $orderId && !($field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND'))
            {
                // Only the code of the answer goes to the log
                Mage::log("Order '{$orderId}': the sale was not found by the order number: "
                    . (preg_match('/^[a-z-]{1,20}$/', $field('status')) ? $field('status') : '?') . ' '
                    . (preg_match('/^[A-Z_]{1,64}$/', $field('error-message')) ? $field('error-message') : ''), Zend_Log::ERR, null, true);
            }
            return false;
        }

        // The same order number may belong to another shop on the endpoint or to an old database:
        // only the sale of the order total and currency, created around the time of the mark, is
        // taken (the gateway gives the time with its zone)
        $created = strtotime($field('transaction-date'));
        // When the gateway gave the payment id of the sale (the order was not saved with it), only
        // the sale with exactly this id is taken; the time of the mark is not needed then
        $timeOk  = $knownId !== '' || ($created && $created >= $since - 600 && $created <= $since + 3600);
        if (    strtolower($field('transaction-type')) !== 'sale' || !is_numeric($field('amount'))
            ||  round((float) $field('amount') * 100) != round(round((float) $mageOrder->getGrandTotal(), 2) * 100)
            ||  strtoupper($field('currency')) !== strtoupper(trim((string) $mageOrder->getOrderCurrencyCode()))
            ||  !$timeOk
            ||  ($knownId !== '' && $knownId !== $paynetId))
        {
            $reasons = array();
            if ($knownId !== '' && $knownId !== $paynetId)
            {
                $reasons[] = 'not the payment id the gateway gave for the sale';
            }
            if (strtolower($field('transaction-type')) !== 'sale')
            {
                $reasons[] = 'not a sale';
            }
            if (    !is_numeric($field('amount'))
                ||  round((float) $field('amount') * 100) != round(round((float) $mageOrder->getGrandTotal(), 2) * 100))
            {
                $reasons[] = 'another amount';
            }
            if (strtoupper($field('currency')) !== strtoupper(trim((string) $mageOrder->getOrderCurrencyCode())))
            {
                $reasons[] = 'another currency';
            }
            if (!$timeOk)
            {
                $reasons[] = 'created at another time';
            }
            $reason = implode(', ', $reasons);

            Mage::log("Order '{$orderId}': the payment {$paynetId} found in the gateway is not the sale of this order ({$reason}), not attached", Zend_Log::ERR, null, true);
            $this->noteUnmatchedSale($orderId, $paynetId, $reason);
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
            // The payment id the gateway gave for the sale may have been kept meanwhile: only
            // the sale with exactly this id is attached
            $lockedKnownId = $this->getStartedPaymentId($mageOrder);
            if (    (string) $magePayment->getLastTransId() !== ''
                ||  !($magePayment->getAdditionalInformation('paynet_unknown_result') || $lockedKnownId !== '')
                ||  $this->isAutoAttachBlocked($mageOrder)
                ||  $mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT
                ||  ($lockedKnownId !== '' && $lockedKnownId !== $paynetId))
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
            $mageOrder->addStatusHistoryComment('PaynetEasy: the payment ' . $paynetId
                . ', which the order was not saved with, was found in the gateway and attached to the order');
            $mageOrder->save();
        }
        finally
        {
            $this->unlockOrder($mageOrder);
        }

        return true;
    }

    /**
     * Asks the gateway for the status of a payment of the order: by the payment id, or, without it,
     * by the order number. Only the settings of the shop are sent (no customer or card data).
     *
     * @param       string      $orderId        Order increment ID
     * @param       string      $paynetId       Payment id, or an empty string
     *
     * @return      mixed                       The answer fields
     */
    protected function requestStatusAnswer($orderId, $paynetId = '')
    {
        $queryTransaction = new PaynetTransaction;
        $this->addQueryConfigData($queryTransaction);
        $config  = $queryTransaction->getQueryConfig();

        $fields  = array
        (
            'login'          => $config->getLogin(),
            'client_orderid' => (string) $orderId,
        );
        if ((string) $paynetId !== '')
        {
            $fields['orderid'] = (string) $paynetId;
        }

        $request = new \PaynetEasy\PaynetEasyApi\Transport\Request($fields);
        $request
            ->setApiMethod('status')
            ->setEndPoint($config->getEndPoint())
            ->setEndPointGroup($config->getEndPointGroup())
            ->setGatewayUrl($config->getGatewayUrl())
            ->setSignature(sha1($config->getLogin() . $orderId . $paynetId . $config->getSigningKey()));

        return $this->getPaymentProcessor()->makeRequest($request);
    }

    /**
     * Checks a payment id of a signed notification before it becomes the payment of an order that
     * has none recorded (a card sale without an answer): the gateway is asked for the status of
     * exactly this id, and the answer must name this order and this id and be a sale of the order
     * amount and currency.
     *
     * @param       MageOrder       $mageOrder          Magento order
     * @param       string          $paynetId           Payment id of the notification
     *
     * @return      string                              Why it is not the sale of the order, or an empty string
     *
     * @throws      RuntimeException                    With TEMPORARY_ERROR_CODE: the status can not be read now
     */
    protected function checkNotifiedSale(MageOrder $mageOrder, $paynetId)
    {
        $orderId = (string) $mageOrder->getIncrementId();

        try
        {
            $answer = $this->requestStatusAnswer($orderId, $paynetId);
        }
        catch (\Throwable $e)
        {
            throw new RuntimeException('The status of the notified payment can not be read: ' . get_class($e), self::TEMPORARY_ERROR_CODE);
        }

        $field = function ($name) use ($answer)
        {
            return isset($answer[$name]) && is_scalar($answer[$name]) ? trim((string) $answer[$name]) : '';
        };

        // An answer that is not the status of the payment (an error answer): it can not be read now
        if ($field('type') !== 'status-response')
        {
            throw new RuntimeException('The status of the notified payment can not be read', self::TEMPORARY_ERROR_CODE);
        }

        $reasons = array();
        if ($field('merchant-order-id') !== $orderId || $field('paynet-order-id') !== (string) $paynetId)
        {
            $reasons[] = 'another order or payment id';
        }
        if (strtolower($field('transaction-type')) !== 'sale')
        {
            $reasons[] = 'not a sale';
        }
        if (    !is_numeric($field('amount'))
            ||  round((float) $field('amount') * 100) != round(round((float) $mageOrder->getGrandTotal(), 2) * 100))
        {
            $reasons[] = 'another amount';
        }
        if (strtoupper($field('currency')) !== strtoupper(trim((string) $mageOrder->getOrderCurrencyCode())))
        {
            $reasons[] = 'another currency';
        }

        return implode(', ', $reasons);
    }

    /**
     * A sale found by the order number that is not the sale of this order: it is not attached, the
     * merchant gets one private note for this payment id (the customer is not notified).
     *
     * @param       string      $orderId        Order increment ID
     * @param       string      $paynetId       ID of the payment found
     * @param       string      $reason         Why it is not the sale of the order
     */
    protected function noteUnmatchedSale($orderId, $paynetId, $reason)
    {
        try
        {
            $mageOrder = $this->getMageOrder($orderId);
            if (!$mageOrder || !$mageOrder->getId() || !$this->lockOrder($mageOrder))
            {
                return;
            }
        }
        catch (\Throwable $e)
        {
            Mage::log("Order '{$orderId}': the found payment {$paynetId} was not noted: " . self::safeErrorText($e), Zend_Log::ERR, null, true);
            return;
        }

        try
        {
            // Read again under the lock: the payment of the order is saved with the note mark
            $mageOrder   = $this->getMageOrder($orderId);
            $magePayment = $mageOrder->getPayment();
            $noted       = (string) $magePayment->getAdditionalInformation('paynet_unmatched_noted');
            // The note names the payment id: a note saved earlier whose mark was not saved is found
            // in the history of the order, so the note is written once
            $marker      = 'The gateway has the payment ' . $paynetId . ' with this order number';
            if (    $mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT
                ||  (string) $magePayment->getLastTransId() !== ''
                ||  in_array($paynetId, explode(',', $noted), true)
                ||  $this->hasHistoryNote($mageOrder, $marker))
            {
                return;
            }

            // The mark is saved only after the note: a note that failed is written next time
            if ($this->addPrivateNote($mageOrder, 'PaynetEasy: the card payment of this order got no answer. ' . $marker
                . ', but it is not the sale of this order (' . $reason . '): it was not attached.'
                . ' Check the payments in the PaynetEasy merchant interface before any action with the order.'))
            {
                $magePayment->setAdditionalInformation('paynet_unmatched_noted', ltrim($noted . ',' . $paynetId, ','))->save();
            }
        }
        catch (\Throwable $e)
        {
            Mage::log("Order '{$orderId}': the found payment {$paynetId} was not noted: " . self::safeErrorText($e), Zend_Log::ERR, null, true);
        }
        finally
        {
            $this->unlockOrder($mageOrder);
        }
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

        // A key that can not be read now is a temporary failure, not a signature mismatch
        $this->getMerchantKey();

        // The type of the notification is read here: the library replaces it for the check. A
        // refund, a chargeback or any other operation than the sale does not change the order:
        // the merchant gets a note. The customer sees the paid page or "result not known".
        $type = isset($callback['type']) ? strtolower(trim((string) $callback['type'])) : '';
        if ($type !== '' && $type !== 'sale')
        {
            $this->noteOtherOperation($mageOrder, $callback, $type);

            return $this->isOrderFullyPaid($mageOrder)
                ? $this->orderStateResponse($mageOrder)
                : new CallbackResponse(array('status' => PaynetTransaction::STATUS_PROCESSING));
        }

        // Only an order waiting for payment changes its state. For any other order the
        // result shown is the state of the order, never the status field of the request.
        if ($mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT)
        {
            // A signed approval of a cancelled order: the payment may need the merchant, the
            // customer is not told that it failed
            if ($this->noteLateApproval($mageOrder, $callback))
            {
                return new CallbackResponse(array('status' => PaynetTransaction::STATUS_PROCESSING));
            }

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
            // The payment id the gateway gave for the sale, kept when the order could not be saved
            // with it: only a notification of exactly this payment is taken then.
            //
            // Only what is saved with the payment of the order allows the attachment: the payment id
            // of the sale (paynet_order_id) is the only id taken; without it, the "no answer" mark
            // allows only an id whose status the gateway confirms for this order, amount and
            // currency. The checkout session only narrows it, and a blocked order takes no id.
            $magePayment = $mageOrder->getPayment();
            $adoptedId   = null;
            $knownId     = (string) $magePayment->getAdditionalInformation('paynet_order_id');
            $sessionId   = $this->getSessionStartedPaymentId($mageOrder);
            if (    (string) $magePayment->getLastTransId() === ''
                &&  ($magePayment->getAdditionalInformation('paynet_unknown_result') || $knownId !== ''))
            {
                // A request without the gateway signature changes nothing and gets no note
                if (!$this->hasGatewaySignature($mageOrder, $callback))
                {
                    throw new ValidationException('Invalid control code');
                }

                $notifiedId = isset($callback['orderid']) && self::isPaynetId($callback['orderid']) ? (string) $callback['orderid'] : '';
                $reason     = '';

                if ($this->isAutoAttachBlocked($mageOrder))
                {
                    $reason = 'no payment is attached to this order automatically';
                }
                elseif ($notifiedId === '')
                {
                    $reason = 'the notification has no valid payment id';
                }
                elseif (    ($knownId !== '' && $knownId !== $notifiedId)
                        ||  ($sessionId !== '' && $sessionId !== $notifiedId))
                {
                    $reason = 'not the payment id the gateway gave for the sale';
                }
                elseif ($knownId === '')
                {
                    $reason = $this->checkNotifiedSale($mageOrder, $notifiedId);
                }

                if ($reason !== '')
                {
                    // Left for the merchant: one private note per payment id and status
                    $status = isset($callback['status']) && preg_match('/^[a-z-]{1,20}$/', (string) $callback['status']) ? (string) $callback['status'] : '?';
                    $shown  = $notifiedId !== '' ? $notifiedId : '?';
                    $marker = 'A notification of the payment ' . $shown . ' (status ' . $status . ') came for this order';
                    if (!$this->hasHistoryNote($mageOrder, $marker) && !$this->addPrivateNote($mageOrder, 'PaynetEasy: ' . $marker
                        . ', but it is not attached (' . $reason . '). Check the payment in the PaynetEasy merchant interface'
                        . ' before any action with the order.'))
                    {
                        throw new RuntimeException('The notification was not noted', self::TEMPORARY_ERROR_CODE);
                    }

                    Mage::log("Order '{$orderId}': the notified payment {$shown} is not attached ({$reason})", Zend_Log::ERR, null, true);

                    return new CallbackResponse(array('status' => PaynetTransaction::STATUS_PROCESSING));
                }

                $adoptedId = $notifiedId;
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
     *
     * @return      bool                                True for a signed approval of this cancelled order (noted now or before)
     */
    protected function noteLateApproval(MageOrder $mageOrder, array $callback)
    {
        $magePayment = $mageOrder->getPayment();

        if (    $mageOrder->getState() !== MageOrder::STATE_CANCELED
            ||  !isset($callback['status']) || $callback['status'] !== PaynetTransaction::STATUS_APPROVED
            ||  !(   $magePayment->getAdditionalInformation('paynet_unknown_result')
                  || (string) $magePayment->getLastTransId() !== ''))
        {
            return false;
        }

        // Only a request signed with the key of the shop is noted. A signature that does not match
        // is final; a failure of the processing (the key, the lock, the database) is temporary:
        // the notification is answered with 503 and comes again.
        if (!$this->hasGatewaySignature($mageOrder, $callback))
        {
            return false;
        }

        if ($magePayment->getAdditionalInformation('paynet_late_approval_noted'))
        {
            return true;
        }

        $text = 'PaynetEasy: an approval of the payment came for this cancelled order. '
              . 'Check the payment in the PaynetEasy merchant interface: it may need a refund or the order a restore.';

        if ($this->addNoteOnce($mageOrder, $text, 'paynet_late_approval_noted'))
        {
            Mage::log("PaynetEasy: an approval came for the cancelled order '" . $mageOrder->getIncrementId() . "'", Zend_Log::ERR, 'exception.log', true);
        }

        return true;
    }

    /**
     * Writes a private note once for the order: under the lock of the order, after reading the
     * order, its payment and its history again. The mark (when given) is saved after the note; a
     * note saved earlier without its mark is not repeated. A busy lock or a failure is temporary
     * (the notification is answered with 503 and comes again).
     *
     * @param       MageOrder       $mageOrder          Magento order
     * @param       string          $text               Note text
     * @param       string|null     $mark               Additional information key of the payment that marks the note
     *
     * @return      bool                                True if the note was written now
     *
     * @throws      RuntimeException                    With LOCK_ERROR_CODE or TEMPORARY_ERROR_CODE
     */
    protected function addNoteOnce(MageOrder $mageOrder, $text, $mark = null)
    {
        try
        {
            $locked = $this->lockOrder($mageOrder);
        }
        catch (\Throwable $e)
        {
            throw new RuntimeException('The note was not written: ' . self::safeErrorText($e), self::TEMPORARY_ERROR_CODE);
        }

        if (!$locked)
        {
            throw new RuntimeException('The order is being processed by another request', self::LOCK_ERROR_CODE);
        }

        try
        {
            $mageOrder   = $this->getMageOrder((string) $mageOrder->getIncrementId());
            $magePayment = $mageOrder->getPayment();

            if (($mark !== null && $magePayment->getAdditionalInformation($mark)) || $this->hasHistoryNote($mageOrder, $text))
            {
                if ($mark !== null && !$magePayment->getAdditionalInformation($mark))
                {
                    $magePayment->setAdditionalInformation($mark, 1)->save();
                }

                return false;
            }

            $mageOrder->addStatusHistoryComment($text)
                ->setIsCustomerNotified(false)
                ->setIsVisibleOnFront(0)
                ->save();

            if ($mark !== null)
            {
                $magePayment->setAdditionalInformation($mark, 1)->save();
            }

            return true;
        }
        catch (\Throwable $e)
        {
            throw new RuntimeException('The note was not written: ' . self::safeErrorText($e), self::TEMPORARY_ERROR_CODE);
        }
        finally
        {
            $this->unlockOrder($mageOrder);
        }
    }

    /**
     * A signed notification of another operation than the sale (a refund, a chargeback, any
     * other type): the order is not changed, the merchant gets one private note per payment id,
     * type and status.
     *
     * @param       MageOrder       $mageOrder          Magento order
     * @param       array           $callback           Request fields
     * @param       string          $type               Type of the notification
     *
     * @throws      ValidationException                 The request is not signed by the gateway
     */
    protected function noteOtherOperation(MageOrder $mageOrder, array $callback, $type)
    {
        if (!$this->hasGatewaySignature($mageOrder, $callback))
        {
            throw new ValidationException('Invalid control code');
        }

        $paynetId = isset($callback['orderid']) && self::isPaynetId($callback['orderid']) ? (string) $callback['orderid'] : '?';
        $status   = isset($callback['status']) && preg_match('/^[a-z-]{1,20}$/', (string) $callback['status']) ? (string) $callback['status'] : '?';
        $shown    = preg_match('/^[a-z_-]{1,32}$/', $type) ? $type : '?';
        $amount   = isset($callback['amount']) && is_numeric($callback['amount']) ? ' for ' . (string) $callback['amount'] : '';

        if ($this->addNoteOnce($mageOrder, 'PaynetEasy: a ' . $shown . ' notification of the payment ' . $paynetId
            . ' (status ' . $status . ')' . $amount . ' came for this order. The order is not changed: check the payment'
            . ' in the PaynetEasy merchant interface and update the order if needed.'))
        {
            Mage::log("Order '" . $mageOrder->getIncrementId() . "': a {$shown} notification of the payment {$paynetId} ({$status}) was noted", Zend_Log::ERR, null, true);
        }
    }

    /**
     * True if the request is signed with the key of the shop for this order (status, payment id
     * and order id). A key that can not be read throws (temporary failure).
     *
     * @param       MageOrder       $mageOrder          Magento order
     * @param       array           $callback           Request fields
     *
     * @return      bool
     */
    protected function hasGatewaySignature(MageOrder $mageOrder, array $callback)
    {
        return $this->isGatewaySignedFor((string) $mageOrder->getIncrementId(), $callback);
    }

    /**
     * True if the request is signed with the key of the shop for this order number (status,
     * payment id and order id). The order is not read: the kind of a result request is found
     * before the order is touched. A key that can not be read throws (temporary failure).
     *
     * @param       string          $orderId            Order increment ID of the request
     * @param       array           $callback           Request fields
     *
     * @return      bool
     *
     * @throws      RuntimeException                    With TEMPORARY_ERROR_CODE
     */
    public function isGatewaySignedFor($orderId, array $callback)
    {
        $response = new CallbackResponse(array_filter($callback, 'is_scalar'));
        $key      = $this->getMerchantKey();
        $control  = (string) $response->getControlCode();

        return $control !== '' && (string) $orderId !== ''
            && (string) $response->getPaymentClientId() === (string) $orderId
            && hash_equals(sha1($response->getStatus() . $response->getPaymentPaynetId() . $response->getPaymentClientId() . $key), $control);
    }

    /**
     * Return token of the order: the first 32 hex digits of HMAC-SHA256("return:" + order number)
     * with the control key of the shop. Nothing is stored; a new control key makes old tokens
     * invalid (the customer is then recognised by the session only). An empty string when the
     * key can not be read.
     *
     * @param       string          $orderId            Order increment ID
     *
     * @return      string
     */
    public function getReturnToken($orderId)
    {
        if ((string) $orderId === '')
        {
            return '';
        }

        try
        {
            $key = $this->getMerchantKey();
        }
        catch (\Throwable $e)
        {
            return '';
        }

        return substr(hash_hmac('sha256', 'return:' . (string) $orderId, $key), 0, 32);
    }

    /**
     * True if the token is the return token of the order (see getReturnToken())
     *
     * @param       string          $orderId            Order increment ID
     * @param       mixed           $token              Token from the request
     *
     * @return      bool
     */
    public function isReturnTokenValid($orderId, $token)
    {
        if (!is_string($token) || !preg_match('/^[0-9a-f]{32}$/D', $token))
        {
            return false;
        }

        $expected = $this->getReturnToken($orderId);

        return $expected !== '' && hash_equals($expected, $token);
    }

    /**
     * Takes the window of a key (the gateway requests of an order for its customer, one
     * notification): FALSE when the key was taken less than $seconds ago or its lock was not
     * received in time, TRUE otherwise (the key is taken now). The window is kept in the cache
     * of Magento; when the cache can not be used the request is not limited.
     *
     * @param       string          $key                Window key
     * @param       int             $seconds            Window length
     *
     * @return      bool
     */
    public function claimWindow($key, $seconds)
    {
        $connection = null;
        $lockName   = null;

        try
        {
            $connection = $this->getLockConnection();
            $config     = $connection->getConfig();
            $scope      = is_array($config) && isset($config['dbname']) ? $config['dbname'] : '';
            $lockName   = 'paynet_w_' . sha1($scope . '|' . $key);

            // The read and the write of the window are made under a short lock of the key. It is
            // taken while no lock of an order is held (MySQL before 5.7 keeps one lock per connection)
            if (!(int) $connection->fetchOne('SELECT GET_LOCK(?, ?)', array($lockName, 1)))
            {
                return false;
            }
        }
        catch (\Throwable $e)
        {
            // No lock: the window is still read and written
            $connection = null;
        }

        try
        {
            $cacheId = 'PAYNET_WINDOW_' . sha1((string) $key);
            $now     = microtime(true);
            $last    = Mage::app()->loadCache($cacheId);

            if (is_numeric($last) && $now >= (float) $last && $now - (float) $last < $seconds)
            {
                return false;
            }

            Mage::app()->saveCache(sprintf('%.6F', $now), $cacheId, array('PAYNET_WINDOW'), (int) $seconds + 5);
        }
        catch (\Throwable $e)
        {
            Mage::log('PaynetEasy: the request window can not be used, the request is not limited: ' . self::safeErrorText($e), Zend_Log::ERR);
        }
        finally
        {
            if ($connection !== null)
            {
                try
                {
                    $connection->fetchOne('SELECT RELEASE_LOCK(?)', array($lockName));
                }
                catch (\Throwable $e)
                {
                    // The lock is released when the connection is closed
                }
            }
        }

        return true;
    }

    /**
     * True if the order with this increment ID belongs to the customer (read-only)
     *
     * @param       string          $orderId            Order increment ID
     * @param       int             $customerId         Customer ID
     *
     * @return      bool
     */
    public function isCustomerOrder($orderId, $customerId)
    {
        if ((string) $orderId === '' || (int) $customerId <= 0)
        {
            return false;
        }

        $mageOrder = $this->getMageOrder($orderId);

        return $mageOrder && $mageOrder->getId() && (int) $mageOrder->getCustomerId() === (int) $customerId;
    }

    /**
     * The signing key of the shop settings. A key that can not be read now (empty, or the
     * decryption failed) is a temporary failure: a notification is answered with 503 and comes
     * again once the settings are fixed; it is never taken as a signature mismatch.
     *
     * @return      string
     *
     * @throws      RuntimeException                With TEMPORARY_ERROR_CODE
     */
    protected function getMerchantKey()
    {
        try
        {
            $key = (string) Mage::helper('paynet')->decryptMerchantKey($this->getConfigData('merchant_key'));
        }
        catch (\Throwable $e)
        {
            throw new RuntimeException('The merchant key can not be read: ' . self::safeErrorText($e), self::TEMPORARY_ERROR_CODE);
        }

        if ($key === '')
        {
            throw new RuntimeException('The merchant key is not set', self::TEMPORARY_ERROR_CODE);
        }

        return $key;
    }

    /**
     * True if the request carries the gateway signature for the order: the status, the payment
     * id and the order id are signed with the key of the shop, and the payment id is the payment
     * of the order (a card sale without an answer has no id yet). A request without it is not
     * from the gateway. When the check itself fails (the order or the settings can not be read),
     * the answer is TRUE: the request may be genuine and must come again.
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
            // The key of the settings: building the transaction would load the quote (direct sale).
            // A key that can not be read throws: the check failed, the answer is TRUE below.
            $key      = $this->getMerchantKey();
            $control  = (string) $response->getControlCode();

            if (    $control === ''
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
        catch (\Throwable $e)
        {
            // Not a signature mismatch: the order, the settings or the database can not be read
            // now (or an error of PHP). The request may be a genuine notification that must come
            // again; a forged one gets the same answer and changes nothing.
            Mage::log("Order '" . (int) $orderId . "': the notification signature was not checked: " . self::safeErrorText($e), Zend_Log::ERR, null, true);

            return true;
        }
    }

    /**
     * True if a signed request could not be processed now and the result may still come: the
     * order lock is busy, the status request failed, the gateway does not confirm the approval
     * yet or the shop failed (database). Data that do not match the payment are final.
     *
     * @param       \Throwable      $e
     *
     * @return      bool
     */
    public static function isTemporaryFailure(\Throwable $e)
    {
        // Not an exception (an error of PHP): a failure of the shop, not of the request data
        if (!$e instanceof Exception)
        {
            return true;
        }

        if (    $e->getCode() === self::LOCK_ERROR_CODE || $e->getCode() === self::TEMPORARY_ERROR_CODE
            ||  $e instanceof PDOException || $e instanceof Zend_Db_Exception)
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
     * True if the order is paid (read from the database now)
     *
     * @param       string      $orderId        Order ID
     *
     * @return      bool
     */
    public function isOrderPaid($orderId)
    {
        $mageOrder = $this->getMageOrder($orderId);

        return $mageOrder && $mageOrder->getId() && $mageOrder->getPayment()->getMethod() == $this->_code
            && $this->isOrderFullyPaid($mageOrder);
    }

    /**
     * True if the order is paid in full: processing or complete, with a payment and no balance
     *
     * @param       MageOrder       $mageOrder          Magento order
     *
     * @return      bool
     */
    protected function isOrderFullyPaid(MageOrder $mageOrder)
    {
        if (!$this->orderStateResponse($mageOrder)->isApproved())
        {
            return false;
        }

        // Fully paid only: a partly paid order still has a balance
        return (float) $mageOrder->getTotalDue() <= 0.0001
            || (float) $mageOrder->getBaseTotalPaid() >= (float) $mageOrder->getBaseGrandTotal();
    }

    /**
     * The outcome of the order for the customer after an error, from one reading of the order:
     * 'paid' (paid in full), 'failed' (new, nothing started, or cancelled: it can be paid
     * again), or 'unknown' for anything else (waiting for its payment, partly paid, not found,
     * not paid with this method, or can not be read)
     *
     * @param       string|int      $orderId        Order increment ID
     *
     * @return      string
     */
    public function getOrderOutcome($orderId)
    {
        try
        {
            $mageOrder = $this->getMageOrder($orderId);
            if (!$mageOrder || !$mageOrder->getId() || $mageOrder->getPayment()->getMethod() != $this->_code)
            {
                return 'unknown';
            }

            if ($this->isOrderFullyPaid($mageOrder))
            {
                return 'paid';
            }

            return in_array($mageOrder->getState(), array(MageOrder::STATE_NEW, MageOrder::STATE_CANCELED), true)
                ? 'failed'
                : 'unknown';
        }
        catch (\Throwable $e)
        {
            return 'unknown';
        }
    }

    /**
     * The answer for the customer while the order is not changed by this request, from the order
     * read again: a paid order is shown as paid, an order that still waits for its payment gets
     * the wait page. Any other order gets the gateway answer; the page checks the order itself.
     *
     * @param       string|int                                      $orderId        Order ID
     * @param       \PaynetEasy\PaynetEasyApi\Transport\Response    $response       Gateway answer
     *
     * @return      \PaynetEasy\PaynetEasyApi\Transport\Response
     */
    protected function waitOrStateResponse($orderId, $response)
    {
        $mageOrder = $this->getMageOrder($orderId);

        if ($mageOrder->getState() == MageOrder::STATE_PENDING_PAYMENT)
        {
            $wait = new \PaynetEasy\PaynetEasyApi\Transport\Response(array('status' => PaynetTransaction::STATUS_PROCESSING));

            return $wait->setNeededAction(\PaynetEasy\PaynetEasyApi\Transport\Response::NEEDED_STATUS_UPDATE);
        }

        if ($this->orderStateResponse($mageOrder)->isApproved())
        {
            return $this->orderStateResponse($mageOrder);
        }

        return $response;
    }

    /**
     * Takes the lock of the order by its increment ID (see lockOrder()).
     *
     * @param       string      $orderId        Order increment ID
     *
     * @return      bool                        False if there is no such order or the lock was not received in time
     */
    public function lockOrderById($orderId)
    {
        $mageOrder = $this->getMageOrder($orderId);

        return $mageOrder && $mageOrder->getId() && $this->lockOrder($mageOrder);
    }

    /**
     * Releases the lock of the order taken with lockOrderById()
     *
     * @param       string      $orderId        Order increment ID
     */
    public function unlockOrderById($orderId)
    {
        try
        {
            $mageOrder = $this->getMageOrder($orderId);
            if ($mageOrder && $mageOrder->getId())
            {
                $this->unlockOrder($mageOrder);
            }
        }
        catch (\Throwable $e)
        {
            // The lock is released when the connection is closed
        }
    }

    /**
     * True if the history of the order (read from the database) has a note with this text
     *
     * @param       MageOrder       $mageOrder          Magento order
     * @param       string          $text               Text the note contains
     *
     * @return      bool
     */
    protected function hasHistoryNote(MageOrder $mageOrder, $text)
    {
        foreach ($mageOrder->getStatusHistoryCollection(true) as $history)
        {
            if (strpos((string) $history->getComment(), (string) $text) !== false)
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Adds a private note to the order history: the customer is not notified and does not see it.
     * Only the note is saved, not the order. A failure to save it goes to the log.
     *
     * @param       MageOrder       $mageOrder          Magento order
     * @param       string          $text               Note text
     *
     * @return      bool                                True if the note was saved
     */
    protected function addPrivateNote(MageOrder $mageOrder, $text)
    {
        try
        {
            $mageOrder->addStatusHistoryComment($text)
                ->setIsCustomerNotified(false)
                ->setIsVisibleOnFront(0)
                ->save();

            return true;
        }
        catch (\Throwable $e)
        {
            Mage::log("Order '" . $mageOrder->getIncrementId() . "': a note was not saved: " . self::safeErrorText($e), Zend_Log::ERR, null, true);

            return false;
        }
    }

    /**
     * Adds the card data for the first request of the payment (only the sale request needs it).
     *
     * @param       PaynetTransaction       $paynetTransaction      PaynetEasy payment transaction
     * @param       MageOrder               $mageOrder              Magento order
     */
    protected function addSaleData(PaynetTransaction $paynetTransaction, MageOrder $mageOrder)
    {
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
        catch (\Throwable $e)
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
        if (!$this->background)
        {
            $order->addStatusToHistory(MageOrder::STATE_CANCELED, Mage::helper('paynet')->__('cutomer_returned'));
        }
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
        if (!$this->background)
        {
            $order->addStatusToHistory(MageOrder::STATE_PROCESSING, Mage::helper('paynet')->__('cutomer_returned'));
        }
        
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
     * @param       \Throwable      $e
     *
     * @return      string
     */
    public static function safeErrorText(\Throwable $e)
    {
        $message = preg_replace("/Value '[^']*'/i", "Value '***'", $e->getMessage());
        $message = preg_replace('/\d{6,}/', '***', $message);

        return get_class($e) . ': ' . $message;
    }
}
