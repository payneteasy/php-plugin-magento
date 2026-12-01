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
        $paynetTransaction  = $this->getPaynetTransaction($mageOrder, $callbackUrl);

        try
        {
            $response = $this
                ->getPaymentProcessor()
                ->executeQuery($this->_initialApiMethod, $paynetTransaction);
        }
        catch (Exception $e)
        {
            $this->cancelOrder($mageOrder, "Order '{$orderId}' cancelled, error occured", $this->toAdditionalData($e));
            throw $e;
        }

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
        $paynetTransaction  = $this->getPaynetTransaction($mageOrder);

        // An error (network, gateway) says nothing about the payment: the order is not cancelled
        $response = $this
            ->getPaymentProcessor()
            ->executeQuery('status', $paynetTransaction);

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
        $callbackResponse = new CallbackResponse($callback);

        $this->assertOwnOrder($mageOrder, $orderId);

        // Only an order waiting for payment changes its state
        if ($mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT)
        {
            return $callbackResponse;
        }

        // The customer return, the callback and the status page may come together:
        // the order is changed by one of them only
        if (!$this->lockOrder($mageOrder))
        {
            return $callbackResponse;
        }

        try
        {
            // The state is read again: another request may have changed the order
            $mageOrder = $this->getMageOrder($orderId);

            if ($mageOrder->getState() != MageOrder::STATE_PENDING_PAYMENT)
            {
                return $callbackResponse;
            }

            $paynetTransaction = $this->getPaynetTransaction($mageOrder);
            $paynetTransaction->setStatus(PaynetTransaction::STATUS_PROCESSING);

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
            ->setCity($mageAddress->getCity())
            ->setFirstLine($mageAddress->getStreet1())
            ->setZipCode($mageAddress->getPostcode())
            ->setPhone($mageAddress->getTelephone())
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
              : array('number' => '', 'cid' => '');

        $paynetTransaction
            ->getPayment()
            ->getCreditCard()
            ->setCardPrintedName($magePayment->getCcOwner())
            ->setCreditCardNumber($card['number'])
            ->setExpireMonth($magePayment->getCcExpMonth())
            ->setExpireYear(substr($magePayment->getCcExpYear(), 2))
            ->setCvv2($card['cid'])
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
        $message = preg_replace("/Value '[^']*'/", "Value '***'", $e->getMessage());
        $message = preg_replace('/\d{6,}/', '***', $message);

        return get_class($e) . ': ' . $message;
    }
}
