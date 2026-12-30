<?php

namespace App\Controllers;

use App\Libraries\CheckoutService;
use App\Libraries\Mycart;
use CodeIgniter\HTTP\RedirectResponse;
use Stripe;

class StripeController extends BaseController {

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
     * @description This method provides stripe page view
     * @return RedirectResponse|void
     */
    public function payment_stripe(){
        $settings = get_settings();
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

        try {
            $secretKey = get_all_row_data_by_id('cc_payment_settings', 'label', 'secret_key');
            $publishableKey = get_all_row_data_by_id('cc_payment_settings', 'label', 'key');
            if (empty($secretKey->value) || empty($publishableKey->value)) {
                throw new \RuntimeException('Stripe keys are missing from payment settings.');
            }
            Stripe\Stripe::setApiKey($secretKey->value);
            $intent = Stripe\PaymentIntent::create([
                'amount' => (int) round($totals['final_amount'] * 100),
                'currency' => 'usd',
                'automatic_payment_methods' => ['enabled' => true],
                'description' => $this->buildStripeDescription($array),
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Stripe PaymentIntent creation failed: {message}', ['message' => $e->getMessage()]);
            $this->session->setFlashdata('message', 'Stripe setup error: ' . $e->getMessage());
            return redirect()->to('checkout_failed');
        }

        $array['shipping_charge'] = $totals['shipping_charge'];
        $array['t_amount']        = $totals['final_amount'];
        $this->session->set($array);
        $this->session->set([
            'stripe_payment_intent_id' => $intent->id,
            'stripe_expected_amount_cents' => (int) round($totals['final_amount'] * 100),
        ]);

        $data['keywords']    = $settings['meta_keyword'];
        $data['description'] = $settings['meta_description'];
        $data['title']       = 'Stripe payment';
        $data['stripe_client_secret'] = $intent->client_secret;
        $data['stripe_publishable_key'] = $publishableKey->value;

        echo view('Theme/'.$settings['Theme'].'/Checkout/stripe',$data);
    }

    /**
     * @description This method provides stripe checkout action execute
     * @return RedirectResponse
     */
    public function stripe_action(){
        $paymentIntentId = (string) $this->session->get('stripe_payment_intent_id');
        if ($paymentIntentId === '') {
            $this->session->setFlashdata('message', 'Payment confirmation was missing. Please try checkout again.');
            return redirect()->to('checkout_failed');
        }

        $existing = DB()->table('cc_order')->where('PM_transaction_id', $paymentIntentId)->countAllResults();
        if ($existing > 0) {
            $this->session->remove(['stripe_payment_intent_id', 'stripe_expected_amount_cents']);
            $this->session->setFlashdata('message', 'This Stripe payment was already used for an order.');
            return redirect()->to('checkout_failed');
        }

        try {
            $totals = $this->checkoutService->calculateTotals($this->cart, $this->session->get());
        } catch (\RuntimeException $e) {
            $this->session->setFlashdata('message', $e->getMessage());
            return redirect()->to('checkout_failed');
        }

        $expectedCents = (int) round($totals['final_amount'] * 100);
        try {
            $secret_key = get_all_row_data_by_id('cc_payment_settings', 'label', 'secret_key');
            if (empty($secret_key->value)) {
                throw new \RuntimeException('Stripe secret key is missing from payment settings.');
            }
            Stripe\Stripe::setApiKey($secret_key->value);
            $paymentIntent = Stripe\PaymentIntent::retrieve($paymentIntentId);
        } catch (\Throwable $e) {
            log_message('error', 'Stripe payment verification failed: {message}', ['message' => $e->getMessage()]);
            $this->session->setFlashdata('message', 'Stripe payment verification failed. Please contact support before trying again.');
            return redirect()->to('checkout_failed');
        }

        if (
            empty($paymentIntent)
            || $paymentIntent->status !== 'succeeded'
            || strtolower((string) $paymentIntent->currency) !== 'usd'
            || (int) $paymentIntent->amount !== $expectedCents
            || (int) $paymentIntent->amount_received < $expectedCents
        ) {
            log_message('error', 'Stripe payment verification rejected PaymentIntent {intent_id}.', ['intent_id' => $paymentIntentId]);
            $this->session->setFlashdata('message', 'Stripe payment details did not match this order. Please contact support.');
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
        $data['PM_transaction_id'] = $paymentIntentId;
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
            $this->session->setFlashdata('message', $e->getMessage());
            return redirect()->to('checkout_failed');
        }

        if (!empty($data['customer_id'])) {
            $this->checkoutService->awardCustomerPointsIfEnabled($order_id, $totals['cart_total'], (int) $data['customer_id']);
        }

        $db->transComplete();
        if ($db->transStatus() === false) {
            $this->session->setFlashdata('message', 'Payment was received, but order creation failed. Please contact support before paying again.');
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

        $this->session->setFlashdata('message', 'Your order has been successfully placed ');
        return redirect()->to('checkout_success');
    }

    /**
     * @description This method provides all data store session array.
     * @return array
     */
    private function session_data()
    {
        $data['payment_firstname'] = $this->request->getPost('payment_firstname');
        $data['payment_lastname'] = $this->request->getPost('payment_lastname');
        $data['payment_phone'] = $this->request->getPost('payment_phone');
        $data['payment_email'] = $this->request->getPost('payment_email');
        $data['payment_country_id'] = $this->request->getPost('payment_country_id');
        $data['payment_city'] = $this->request->getPost('payment_city');
        $data['payment_postcode'] = $this->request->getPost('payment_postcode');
        $data['payment_address_1'] = $this->request->getPost('payment_address_1');
        $data['payment_address_2'] = $this->request->getPost('payment_address_2');

        $data['shipping_method'] = $this->request->getPost('shipping_method');
        $data['payment_method'] = $this->request->getPost('payment_method');
        $data['box'] = $this->request->getPost('box[]') ?? [];

        $data['store_id'] = get_data_by_id('store_id', 'cc_stores', 'is_default', '1');
        $data['new_acc_create'] = $this->request->getPost('new_acc_create');
        $data['shipping_else'] = $this->request->getPost('shipping_else');

        $data['shipping_firstname'] = $this->request->getPost('shipping_firstname');
        $data['shipping_lastname'] = $this->request->getPost('shipping_lastname');
        $data['shipping_phone'] = $this->request->getPost('shipping_phone');
        $data['shipping_country_id'] = $this->request->getPost('shipping_country_id');
        $data['shipping_city'] = $this->request->getPost('shipping_city');
        $data['shipping_postcode'] = $this->request->getPost('shipping_postcode');
        $data['shipping_address_1'] = $this->request->getPost('shipping_address_1');
        $data['shipping_address_2'] = $this->request->getPost('shipping_address_2');

        return $data;
    }

    /**
     * Build a Stripe payment description containing the customer's name and email.
     */
    private function buildStripeDescription(array $checkoutData): string
    {
        $firstName = trim((string) ($checkoutData['payment_firstname'] ?? ''));
        $lastName  = trim((string) ($checkoutData['payment_lastname'] ?? ''));
        $fullName  = trim($firstName . ' ' . $lastName);
        $email     = trim((string) ($checkoutData['payment_email'] ?? ''));

        if ($fullName !== '' && $email !== '') {
            $description = "{$fullName} ({$email})";
        } elseif ($fullName !== '') {
            $description = $fullName;
        } elseif ($email !== '') {
            $description = $email;
        } else {
            $description = get_lebel_by_value_in_settings('meta_keyword') . ' Payment';
        }

        return mb_substr($description, 0, 1000);
    }

    /**
     * @description This method provides all data remove session array.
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
            'coupon_discount',
            'coupon_discount_shipping',
            'coupon_id',
            'discount_type',
            't_amount',
            'charge_id',
            'stripe_payment_intent_id',
            'stripe_expected_amount_cents',
        ]);
    }
}
