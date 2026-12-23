<?php

class   PaynetEasy_Paynet_SaleformController
extends PaynetEasy_Paynet_Controller_Abstract
{
    /**
     * {@inheritdoc}
     *
     * The payment is started by the common flow of redirectAction() (the lock of the order, the
     * check of its state, the errors); the customer goes to the payment form of the gateway.
     * An answer without the form address: the status page shows the result.
     */
    protected function startedRedirect($orderId, $response)
    {
        if ($response && $response->hasRedirectUrl())
        {
            $this->getResponse()->setRedirect($response->getRedirectUrl());
            return;
        }

        parent::startedRedirect($orderId, $response);
    }
}
