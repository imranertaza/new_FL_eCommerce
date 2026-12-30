<?php

namespace App\Controllers;

use App\Libraries\CheckoutService;
use App\Libraries\Mycart;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

class OisbizcraftController extends BaseController {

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
     * @description This method provides oisbizcraft page view
     * @return RedirectResponse
     */
    public function payment_oisbizcraft(){
        $array = $this->session_data();

        $firstname     = trim((string) ($array['payment_firstname'] ?? ''));
        $lastname      = trim((string) ($array['payment_lastname'] ?? ''));
        $payment_email = trim((string) ($array['payment_email'] ?? ''));

        if ($firstname === '' || $lastname === '' || $payment_email === '') {
            $this->session->setFlashdata('message', 'Please fill in your billing name and email.');
            return redirect()->to('checkout');
        }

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

        $sgdRates = (float) $this->usdToSgdRates();
        if ($sgdRates <= 0) {
            $this->session->setFlashdata('message', 'Unable to fetch currency conversion rate.');
            return redirect()->to('checkout_failed');
        }

        $totalCent = (int) round($sgdRates * $totals['final_amount'] * 100);
        if ($totalCent <= 0) {
            return redirect()->to('checkout_failed');
        }

        $array['shipping_charge'] = $totals['shipping_charge'];
        $this->session->set($array);

        $orderId = $this->createPendingOrder($totals, $totalCent);
        if ($orderId <= 0) {
            return redirect()->to('checkout_failed');
        }

        $api_u = get_all_row_data_by_id('cc_payment_settings', 'label', 'ois_bizcraft_api_url');
        $api_url = $api_u->value;
        $api_k = get_all_row_data_by_id('cc_payment_settings', 'label', 'api_key');
        $api_key = $api_k->value;

        $merchant_outlet_id = get_all_row_data_by_id('cc_payment_settings', 'label', 'merchant_outlet_id');
        $terminal_id        = get_all_row_data_by_id('cc_payment_settings', 'label', 'terminal_id');
        $cust_code          = get_all_row_data_by_id('cc_payment_settings', 'label', 'cust_code');

        $data = [
            'amount'              => $totalCent,
            'merchant_outlet_id'  => $merchant_outlet_id->value,
            'terminal_id'         => $terminal_id->value,
            'cust_code'           => $cust_code->value,
            'user_fullname'       => $firstname . ' ' . $lastname,
            'user_email'          => $payment_email,
            'description'         => 'Sale',
            'currency'            => 'SGD',
            'optional_currency'   => 'USD',
            'merchant_return_url' => base_url('oisbizcraft-return-url'),
            'order_id'            => $orderId,
        ];

        $string = $data['cust_code'] . $data['merchant_outlet_id'] . $data['terminal_id'] . $data['merchant_return_url'] . $data['description'] . $data['currency'] . $data['amount'] . $data['order_id'] . $data['user_fullname'];
        $data['hash'] = strtoupper(hash_hmac('SHA256', $string, $api_key));

        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $api_key,
        ];

        $ch = curl_init($api_url);
        curl_setopt($ch, CURLOPT_URL, $api_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);
        curl_close($ch);
        $response_data = json_decode((string) $response);

        if (isset($response_data->status) && ($response_data->status === 200) && !empty($response_data->data->url)) {
            return redirect()->to($response_data->data->url);
        }

        DB()->table('cc_order')->where('order_id', $orderId)->update(['payment_status' => 'Failed']);
        $this->session->remove(['order_id', 'ois_order_id']);

        return redirect()->to('checkout_failed');
    }

    public function usdToSgdRates(){
        $exchange_rates_api = get_all_row_data_by_id('cc_payment_settings', 'label', 'exchange_rates_api');
        $apiKey = $exchange_rates_api->value;
        $url = "https://openexchangerates.org/api/latest.json?app_id=$apiKey";

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);

        $usdToSgd = 0;
        if (!curl_errno($ch)) {
            $data = json_decode((string) $response, true);
            if (isset($data['rates']['SGD'])) {
                $usdToSgd = $data['rates']['SGD'];
            }
        }

        curl_close($ch);

        return $usdToSgd;
    }

    public function notification_webhook(): ResponseInterface
    {
        $api_k      = get_all_row_data_by_id('cc_payment_settings', 'label', 'api_key');
        $secret_key = (string) ($api_k->value ?? '');

        $input = (string) file_get_contents('php://input');
        $data  = json_decode($input, true);

        if (
            !is_array($data)
            || empty($data['order_id'])
            || !isset($data['status'], $data['amount_cent'], $data['currency'], $data['hash'])
            || $secret_key === ''
        ) {
            return $this->response->setStatusCode(400)->setJSON(['status' => 'invalid_payload']);
        }

        $orderId       = (int) $data['order_id'];
        $hashString    = $data['order_id'] . $data['status'] . $data['amount_cent'] . $data['currency'];
        $generatedHash = strtoupper(hash_hmac('SHA256', $hashString, $secret_key));
        $receivedHash  = strtoupper((string) $data['hash']);

        if (!hash_equals($generatedHash, $receivedHash)) {
            return $this->response->setStatusCode(400)->setJSON(['status' => 'invalid_signature']);
        }

        $order = DB()->table('cc_order')->where('order_id', $orderId)->get()->getRow();
        if (empty($order)) {
            return $this->response->setStatusCode(404)->setJSON(['status' => 'order_not_found']);
        }

        // Verify expected amount and currency stored at order creation time
        $parts = explode(':', (string) $order->payment_transection_code);
        $expectedCent     = (count($parts) === 3 && $parts[0] === 'OIS') ? (int) $parts[1] : 0;
        $expectedCurrency = (count($parts) === 3 && $parts[0] === 'OIS') ? strtoupper($parts[2]) : 'SGD';

        if (
            $expectedCent <= 0
            || (int) $data['amount_cent'] !== $expectedCent
            || strtoupper((string) $data['currency']) !== $expectedCurrency
        ) {
            return $this->response->setStatusCode(400)->setJSON(['status' => 'amount_mismatch']);
        }

        if ($data['status'] === 'A') {
            $update = ['payment_status' => 'Paid'];
            if (!empty($data['ref_order_id'])) {
                $update['PM_transaction_id'] = (string) $data['ref_order_id'];
            }
            DB()->table('cc_order')->where('order_id', $orderId)->update($update);
            return $this->response->setStatusCode(200)->setJSON(['status' => 'ok']);
        }

        if ($order->payment_status === 'Pending') {
            DB()->table('cc_order')->where('order_id', $orderId)->update(['payment_status' => 'Failed']);
        }

        return $this->response->setStatusCode(400)->setJSON(['status' => 'payment_failed']);
    }

    public function return_url() {
        $message       = (string) $this->request->getGet('message');
        $order_id      = (int) $this->request->getGet('order_id');
        $sessionOrder  = (int) $this->session->get('ois_order_id');

        if ($order_id <= 0 || $sessionOrder <= 0 || $order_id !== $sessionOrder) {
            return redirect()->to('checkout_failed');
        }

        $order = DB()->table('cc_order')->where('order_id', $order_id)->get()->getRow();
        if (empty($order)) {
            $this->session->remove(['order_id', 'ois_order_id']);
            return redirect()->to('checkout_failed');
        }

        // Never trust GET query parameters alone to mark an order Paid; rely on verified webhook state.
        if ($message === 'success') {
            $this->session->remove(['order_id', 'ois_order_id']);

            if ($order->payment_status === 'Failed') {
                return redirect()->to('checkout_failed');
            }

            if ($order->payment_status === 'Paid') {
                $this->session->setFlashdata('message', 'Your order has been successfully placed');
            } else {
                $this->session->setFlashdata('message', 'Your order has been placed and is awaiting payment confirmation.');
            }
            return redirect()->to('checkout_success');
        }

        if ($order->payment_status === 'Pending') {
            DB()->table('cc_order')->where('order_id', $order_id)->update(['payment_status' => 'Failed']);
        }
        $this->session->remove(['order_id', 'ois_order_id']);

        return redirect()->to('checkout_failed');
    }

    /**
     * Direct access to oisbizcraft_action is disabled; orders are created via payment_oisbizcraft().
     */
    public function oisbizcraft_action(): RedirectResponse
    {
        return redirect()->to('checkout_failed');
    }

    /**
     * Create a Pending order before redirecting to the OIS Bizcraft payment page.
     */
    private function createPendingOrder(array $totals, int $expectedAmountCent): int
    {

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

        $data['payment_status']           = 'Pending';
        $data['payment_transection_code'] = $expectedAmountCent > 0 ? ('OIS:' . $expectedAmountCent . ':SGD') : null;
        $data['status']                   = $order_status_id;
        $data['total']                    = $totals['cart_total'];
        $data['discount']                 = $totals['discount'];
        $data['final_amount']             = $totals['final_amount'];

        $table = $db->table('cc_order');
        $table->insert($data);
        $order_id = (int) $db->insertID();

        $tabHistOr = $db->table('cc_order_history');
        $tabHistOr->insert([
            'order_id'        => $order_id,
            'order_status_id' => $order_status_id,
        ]);

        try {
            $this->checkoutService->persistOrderItemsAndStock($order_id, $this->cart, $box);
        } catch (\RuntimeException $e) {
            $db->transRollback();
            return 0;
        }

        if (!empty($data['customer_id'])) {
            $this->checkoutService->awardCustomerPointsIfEnabled($order_id, $totals['cart_total'], (int) $data['customer_id']);
        }

        $db->transComplete();
        if ($db->transStatus() === false) {
            return 0;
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

        $this->session->set([
            'order_id'     => $order_id,
            'ois_order_id' => $order_id,
        ]);

        return $order_id;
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
        ]);
    }
}
