<?php

namespace App\Controllers;

use App\Libraries\CheckoutService;
use App\Libraries\Mycart;
use App\Libraries\Paypalexpress;
use CodeIgniter\HTTP\RedirectResponse;

class Paypal extends BaseController
{
    protected $validation;
    protected $session;
    protected $cart;
    protected $checkoutService;

    public function __construct()
    {
        $this->validation      = \Config\Services::validation();
        $this->session         = \Config\Services::session();
        $this->cart            = new Mycart();
        $this->checkoutService = new CheckoutService();
    }

    /**
     * @description This method provides paypal page view
     * @return RedirectResponse|void
     */
    public function index()
    {
        $array = $this->session_data();

        try {
            $totals = $this->checkoutService->calculateTotals($this->cart, $array);
        } catch (\RuntimeException $e) {
            $this->session->setFlashdata('message', $e->getMessage());
            return redirect()->to('checkout');
        }

        if ($totals['final_amount'] <= 0) {
            $this->session->setFlashdata('message', 'Invalid order amount.');
            return redirect()->to('checkout');
        }

        $array['shipping_charge'] = $totals['shipping_charge'];
        $this->session->set($array);

        $amount        = number_format($totals['final_amount'], 2, '.', '');
        $settings      = paypal_settings();
        $paypalexpress = new Paypalexpress($settings);

        if (!isset($_GET['token'])) {
            $L_NAME0   = 'Order Payment';
            $L_AMT0    = $amount;
            $L_QTY0    = '1';
            $returnURL = base_url('payment_paypal_checkout_action');
            $cancelURL = base_url('checkout_canceled');
            $itemamt   = $amount;
            $amt       = $amount;
            $nvpstr    = "&L_NAME0=" . urlencode($L_NAME0) . "&L_AMT0=" . $L_AMT0 . "&L_QTY0=" . $L_QTY0 . "&AMT=" . $amt . "&ITEMAMT=" . $itemamt . "&L_NUMBER0=1000&L_DESC0=Order&ReturnUrl=" . urlencode($returnURL) . "&CANCELURL=" . urlencode($cancelURL) . "&CURRENCYCODE=" . $settings['currency'] . "&PAYMENTACTION=" . $settings['payment_type'];

            $initresult = $paypalexpress->process_payment($nvpstr);
            $ack        = strtoupper((string) ($initresult['ACK'] ?? ''));

            if (($ack === 'SUCCESS' || $ack === 'SUCCESSWITHWARNING') && !empty($initresult['TOKEN'])) {
                $token  = trim((string) $initresult['TOKEN']);
                $this->session->set([
                    'paypal_token'           => $token,
                    'paypal_expected_amount' => $totals['final_amount'],
                ]);
                $payurl = $settings['api_url'] . $token;

                return redirect()->to($payurl);
            }

            $this->session->setFlashdata('message', '<div class="alert alert-danger alert-dismissible" role="alert">Please check your details and try again </div>');
            return redirect()->to('checkout_failed');
        }
    }

    /**
     * @description This method provides session data
     * @return array
     */
    private function session_data()
    {
        $data['payment_firstname'] = $this->request->getGet('payment_firstname');
        $data['payment_lastname'] = $this->request->getGet('payment_lastname');
        $data['payment_phone'] = $this->request->getGet('payment_phone');
        $data['payment_email'] = $this->request->getGet('payment_email');
        $data['payment_country_id'] = $this->request->getGet('payment_country_id');
        $data['payment_city'] = $this->request->getGet('payment_city');
        $data['payment_postcode'] = $this->request->getGet('payment_postcode');
        $data['payment_address_1'] = $this->request->getGet('payment_address_1');
        $data['payment_address_2'] = $this->request->getGet('payment_address_2');

        $data['shipping_method'] = $this->request->getGet('shipping_method');
        $data['payment_method'] = $this->request->getGet('payment_method');
        $data['box'] = $this->request->getGet('box[]') ?? [];

        $data['store_id'] = get_data_by_id('store_id', 'cc_stores', 'is_default', '1');
        $data['new_acc_create'] = $this->request->getGet('new_acc_create');
        $data['shipping_else'] = $this->request->getGet('shipping_else');

        $data['shipping_firstname'] = $this->request->getGet('shipping_firstname');
        $data['shipping_lastname'] = $this->request->getGet('shipping_lastname');
        $data['shipping_phone'] = $this->request->getGet('shipping_phone');
        $data['shipping_country_id'] = $this->request->getGet('shipping_country_id');
        $data['shipping_city'] = $this->request->getGet('shipping_city');
        $data['shipping_postcode'] = $this->request->getGet('shipping_postcode');
        $data['shipping_address_1'] = $this->request->getGet('shipping_address_1');
        $data['shipping_address_2'] = $this->request->getGet('shipping_address_2');

        return $data;
    }

    /**
     * @description This method provides paypal checkout action
     * @return RedirectResponse
     */
    public function paypal_checkout_action()
    {
        $token         = trim((string) $this->request->getGet('token'));
        $expectedToken = (string) $this->session->get('paypal_token');

        if ($token === '' || $expectedToken === '' || !hash_equals($expectedToken, $token)) {
            $this->session->setFlashdata('message', '<div class="alert alert-danger alert-dismissible" role="alert">Invalid payment session. Please try again.</div>');
            return redirect()->to('checkout_failed');
        }

        try {
            $totals = $this->checkoutService->calculateTotals($this->cart, $this->session->get());
        } catch (\RuntimeException $e) {
            $this->session->setFlashdata('message', '<div class="alert alert-danger alert-dismissible" role="alert">' . esc($e->getMessage()) . '</div>');
            return redirect()->to('checkout_failed');
        }

        $settings      = paypal_settings();
        $paypalexpress = new Paypalexpress($settings);
        $result        = $paypalexpress->make_payment(urlencode($token));
        $ack           = strtoupper((string) ($result['ACK'] ?? ''));

        if (!in_array($ack, ['SUCCESS', 'SUCCESSWITHWARNING'], true)) {
            $this->session->setFlashdata('message', '<div class="alert alert-danger alert-dismissible" role="alert">Please check your details and try again </div>');
            return redirect()->to('checkout_failed');
        }

        $paidAmount   = (float) ($result['PAYMENTINFO_0_AMT'] ?? $result['AMT'] ?? 0);
        $paidCurrency = strtoupper((string) ($result['PAYMENTINFO_0_CURRENCYCODE'] ?? $result['CURRENCYCODE'] ?? $settings['currency']));

        if (
            abs($paidAmount - $totals['final_amount']) > 0.01
            || $paidCurrency !== strtoupper((string) $settings['currency'])
        ) {
            $this->session->setFlashdata('message', '<div class="alert alert-danger alert-dismissible" role="alert">Payment amount mismatch.</div>');
            return redirect()->to('checkout_failed');
        }

        $transactionId = (string) ($result['PAYMENTINFO_0_TRANSACTIONID'] ?? $token);
        $existing      = DB()->table('cc_order')->where('PM_transaction_id', $transactionId)->countAllResults();
        if ($existing > 0) {
            $this->session->remove(['paypal_token', 'paypal_expected_amount']);
            return redirect()->to('checkout_failed');
        }

        $data['payment_firstname'] = $this->session->payment_firstname;
        $data['payment_lastname'] = $this->session->payment_lastname;
        $data['payment_phone'] = $this->session->payment_phone;
        $data['payment_email'] = $this->session->payment_email;
        $data['payment_country_id'] = $this->session->payment_country_id;
        $data['payment_city'] = $this->session->payment_city;
        $data['payment_postcode'] = $this->session->payment_postcode;
        $data['payment_address_1'] = $this->session->payment_address_1;
        $data['payment_address_2'] = $this->session->payment_address_2;

        $data['shipping_method'] = $this->session->shipping_method;
        $data['shipping_charge'] = $totals['shipping_charge'];
        $data['payment_method'] = $this->session->payment_method;
        $box = $totals['box'];

        $data['store_id'] = $this->session->store_id;
        $shipping_else = $this->session->shipping_else;

        $db = DB();
        $db->transStart();

        if ($shipping_else == 'on') {
            $data['shipping_firstname'] = $this->session->shipping_firstname;
            $data['shipping_lastname'] = $this->session->shipping_lastname;
            $data['shipping_phone'] = $this->session->shipping_phone;
            $data['shipping_country_id'] = $this->session->shipping_country_id;
            $data['shipping_city'] = $this->session->shipping_city;
            $data['shipping_postcode'] = $this->session->shipping_postcode;
            $data['shipping_address_1'] = $this->session->shipping_address_1;
            $data['shipping_address_2'] = $this->session->shipping_address_2;
        } else {
            $data['shipping_firstname'] = $data['payment_firstname'];
            $data['shipping_lastname'] = $data['payment_lastname'];
            $data['shipping_phone'] = $data['payment_phone'];
            $data['shipping_country_id'] = $data['payment_country_id'];
            $data['shipping_city'] = $data['payment_city'];
            $data['shipping_postcode'] = $this->session->payment_postcode;
            $data['shipping_address_1'] = $data['payment_address_1'];
            $data['shipping_address_2'] = $data['payment_address_2'];
        }

        if ($this->session->get('isLoggedInCustomer') === true && !empty($this->session->get('cusUserId'))) {
            $data['customer_id'] = (int) $this->session->get('cusUserId');
        }

        if (!empty($totals['coupon_applied'])) {
            $this->checkoutService->incrementCouponUsage((int) $totals['coupon_id']);
        }

        $order_status_id = get_data_by_id('order_status_id', 'cc_order_status', 'name', 'Pending');

        $data['payment_status']    = 'Paid';
        $data['PM_transaction_id'] = $transactionId;
        $data['status']            = $order_status_id;
        $data['total']             = $totals['cart_total'];
        $data['discount']          = $totals['discount'];
        $data['final_amount']      = $totals['final_amount'];

        $table = $db->table('cc_order');
        $table->insert($data);
        $order_id = $db->insertID();

        $tabHistOr = $db->table('cc_order_history');
        $tabHistOr->insert([
            'order_id'        => $order_id,
            'order_status_id' => $order_status_id,
        ]);

        try {
            $this->checkoutService->persistOrderItemsAndStock($order_id, $this->cart, $box);
        } catch (\RuntimeException $e) {
            $db->transRollback();
            return redirect()->to('checkout_failed');
        }

        if (!empty($data['customer_id'])) {
            $this->checkoutService->awardCustomerPointsIfEnabled($order_id, $totals['cart_total'], (int) $data['customer_id']);
        }

        $db->transComplete();
        if ($db->transStatus() === false) {
            return redirect()->to('checkout_failed');
        }

        //email send customer
        $temMes = order_email_template($order_id);
        $subject = 'Product order';
        $message = $temMes;
        email_send($data['payment_email'], $subject, $message);

        //email send admin
        $email = get_lebel_by_value_in_settings('email');
        $subjectAd = 'Product order';
        $messageAd = $temMes;
        email_send($email, $subjectAd, $messageAd);

        $this->cart->destroy();
        $this->sessionDestry();

        $this->session->setFlashdata('message', '<div class="alert-success-m alert-success alert-dismissible" role="alert">Your order has been successfully placed </div>');
        return redirect()->to('checkout_success');
    }

    /**
     * @description This method provides session destroy
     * @return void
     */
    private function sessionDestry()
    {
        $this->session->remove([
            'payment_firstname',
            'payment_lastname',
            'payment_phone',
            'payment_email',
            'payment_country_id',
            'payment_city',
            'payment_postcode',
            'payment_address_1',
            'payment_address_2',
            'shipping_method',
            'shipping_charge',
            'shipping_discount_charge',
            'payment_method',
            'box',
            'store_id',
            'new_acc_create',
            'shipping_else',
            'shipping_firstname',
            'shipping_lastname',
            'shipping_phone',
            'shipping_country_id',
            'shipping_city',
            'shipping_postcode',
            'shipping_address_1',
            'shipping_address_2',
            'coupon_discount_shipping',
            'coupon_discount',
            'coupon_id',
            'discount_type',
            'paypal_token',
            'paypal_expected_amount',
        ]);
    }
}
