<?php

namespace App\Libraries;

class CheckoutService
{
    protected $zoneShipping;
    protected $flatShipping;
    protected $weightShipping;
    protected $zoneRateShipping;
    protected $offerCalculate;

    public function __construct()
    {
        $this->zoneShipping     = new Zone_shipping();
        $this->flatShipping     = new Flat_shipping();
        $this->weightShipping   = new Weight_shipping();
        $this->zoneRateShipping = new Zone_rate_shipping();
        $this->offerCalculate   = new Offer_calculate();
    }

    /**
     * Validate cart contents and refresh unit prices from the database.
     */
    public function refreshCartFromDatabase(Mycart $cart): bool
    {
        $contents = $cart->contents();
        if (empty($contents)) {
            return false;
        }

        $allOptions = get_all_data_array('cc_option');

        foreach ($contents as $rowid => $item) {
            $productId = (int) ($item['id'] ?? 0);
            $qty       = (int) ($item['qty'] ?? 0);

            if ($productId <= 0 || $qty <= 0) {
                return false;
            }

            $product = DB()->table('cc_products')
                ->where('product_id', $productId)
                ->where('status', 'Active')
                ->get()
                ->getRow();

            if (empty($product) || (int) $product->quantity < $qty) {
                return false;
            }

            $unitPrice    = (float) $product->price;
            $specialPrice = get_data_by_id('special_price', 'cc_product_special', 'product_id', $productId);
            if (!empty($specialPrice)) {
                $unitPrice = (float) $specialPrice;
            }

            $optionDelta = 0.0;
            foreach ($allOptions as $opt) {
                $key = 'op_' . strtolower(str_replace(' ', '', $opt->name));
                if (!empty($item[$key])) {
                    $optionRow = DB()->table('cc_product_option')
                        ->where('option_value_id', (int) $item[$key])
                        ->where('product_id', $productId)
                        ->get()
                        ->getRow();

                    if (!empty($optionRow)) {
                        if (empty($optionRow->subtract)) {
                            $optionDelta += (float) $optionRow->price;
                        } else {
                            $optionDelta -= (float) $optionRow->price;
                        }
                    }
                }
            }

            $dbPrice = max(0.0, round($unitPrice + $optionDelta, 2));
            if (abs((float) ($item['price'] ?? 0) - $dbPrice) > 0.001 || (int) $item['qty'] !== $qty) {
                $cart->update([
                    'rowid' => $rowid,
                    'qty'   => $qty,
                    'price' => $dbPrice,
                ]);
            }
        }

        return !empty($cart->contents()) && (float) $cart->total() > 0;
    }

    /**
     * Calculate shipping charge strictly server-side.
     */
    public function calculateShippingCharge($cityId, $shipCityId, ?string $shippingMethod, array $box = []): float
    {
        $effectiveCity = !empty($shipCityId) ? (int) $shipCityId : (int) $cityId;
        $charge = 0.0;

        if ($shippingMethod === 'flat') {
            $charge = (float) $this->flatShipping->getSettings()->calculateShipping();
        } elseif ($shippingMethod === 'zone') {
            $charge = (float) $this->zoneShipping->getSettings()->calculateShipping($effectiveCity);
        } elseif ($shippingMethod === 'weight') {
            $charge = (float) $this->weightShipping->getSettings()->calculateShipping();
        } elseif ($shippingMethod === 'zone_rate') {
            $charge = (float) $this->zoneRateShipping->getSettingsBox($box)->getSettings($effectiveCity)->calculateShipping();
        }

        return max(0.0, round($charge, 2));
    }

    /**
     * Compute authoritative totals, discounts, and shipping charge from DB state.
     *
     * @throws \RuntimeException when cart or stock is invalid.
     */
    public function calculateTotals(Mycart $cart, array $checkoutData): array
    {
        if (!$this->refreshCartFromDatabase($cart)) {
            throw new \RuntimeException('Your cart is empty or contains invalid product quantities.');
        }

        $session = \Config\Services::session();
        $box     = is_array($checkoutData['box'] ?? null) ? $checkoutData['box'] : [];

        $shippingElse = ($checkoutData['shipping_else'] ?? null) === 'on';
        $shipCityId   = $shippingElse ? ($checkoutData['shipping_city'] ?? null) : null;
        $shippingMethod = $checkoutData['shipping_method'] ?? null;

        $shippingCharge = $this->calculateShippingCharge(
            $checkoutData['payment_city'] ?? 0,
            $shipCityId,
            $shippingMethod,
            $box
        );

        $cartTotal          = (float) $cart->total();
        $discCouponProduct  = 0.0;
        $discCouponShipping = 0.0;
        $couponApplied      = false;
        $couponId           = (int) $session->get('coupon_id');

        if ($couponId > 0) {
            $coupon = $this->getValidActiveCoupon($couponId, $session);
            if (!empty($coupon)) {
                if ($coupon->discount_on === 'Product') {
                    if ($coupon->discount_type === 'Percentage') {
                        $discCouponProduct = ($cartTotal * (float) $coupon->discount) / 100;
                    } else {
                        $discCouponProduct = min($cartTotal, (float) $coupon->discount);
                    }
                    $couponApplied = $discCouponProduct > 0;
                } elseif ($shippingCharge > 0) {
                    $discCouponShipping = $this->calculateCouponShippingDiscount($coupon, $shippingCharge, (string) $shippingMethod);
                    $couponApplied = $discCouponShipping > 0;
                }
            }
        }

        $countryId = (int) ($checkoutData['payment_country_id'] ?? 0);
        $cityId    = (int) ($checkoutData['payment_city'] ?? 0);
        $geoZoneId = $this->zoneRateShipping->zone_id($countryId, $cityId);

        $offer = $this->offerCalculate->offer_discount($cart, $shippingCharge, $geoZoneId);
        $offerDiscountProduct  = (float) ($offer['discount_amount'] ?? 0);
        $offerDiscountShipping = (float) ($offer['discount_shipping_amount'] ?? 0);

        $totalProductDiscount  = $discCouponProduct + $offerDiscountProduct;
        $totalShippingDiscount = $discCouponShipping + $offerDiscountShipping;

        $finalProductDiscount  = min($cartTotal, $totalProductDiscount);
        $finalShippingDiscount = $shippingCharge > 0 ? min($shippingCharge, $totalShippingDiscount) : 0.0;

        $finalAmount = max(
            0.0,
            round(($cartTotal + $shippingCharge) - $finalShippingDiscount - $finalProductDiscount, 2)
        );

        return [
            'cart_total'       => round($cartTotal, 2),
            'shipping_charge'  => $shippingCharge,
            'discount'         => round($finalProductDiscount + $finalShippingDiscount, 2),
            'final_amount'     => $finalAmount,
            'coupon_applied'   => $couponApplied,
            'coupon_id'        => $couponApplied ? $couponId : 0,
            'box'              => $box,
        ];
    }

    /**
     * Re-verify that a session coupon is still active, within dates, and has remaining uses.
     */
    public function getValidActiveCoupon(int $couponId, $session)
    {
        $today  = date('Y-m-d');
        $coupon = DB()->table('cc_coupon')
            ->where('coupon_id', $couponId)
            ->where('status', 'Active')
            ->where('total_useable > total_used', null, false)
            ->where('date_start <=', $today)
            ->where('date_end >=', $today)
            ->get()
            ->getRow();

        if (empty($coupon)) {
            return null;
        }

        $isLoggedIn = $session->get('isLoggedInCustomer') === true;
        $customerId = (int) $session->get('cusUserId');

        if ($coupon->for_registered_user == '1' && (!$isLoggedIn || $customerId <= 0)) {
            return null;
        }

        if ($coupon->for_subscribed_user == '1') {
            if (!$isLoggedIn || $customerId <= 0 || is_exists('cc_newsletter', 'customer_id', $customerId) !== false) {
                return null;
            }
        }

        return $coupon;
    }

    /**
     * Calculate shipping coupon discount from coupon record.
     */
    public function calculateCouponShippingDiscount(object $coupon, float $charge, string $shippingCode): float
    {
        $shippingMethodId = get_data_by_id('shipping_method_id', 'cc_shipping_method', 'code', $shippingCode);

        $hasSpecificShipping = DB()->table('cc_coupon_shipping')
            ->where('coupon_id', $coupon->coupon_id)
            ->countAllResults();

        if (!empty($hasSpecificShipping)) {
            $matchesShipping = DB()->table('cc_coupon_shipping')
                ->where('coupon_id', $coupon->coupon_id)
                ->where('shipping_method_id', $shippingMethodId)
                ->countAllResults();

            if (empty($matchesShipping)) {
                return 0.0;
            }
        }

        if ($coupon->discount_type === 'Percentage') {
            return ($charge * (float) $coupon->discount) / 100;
        }

        return min($charge, (float) $coupon->discount);
    }

    /**
     * Atomically increment coupon usage counter when remaining uses exist.
     */
    public function incrementCouponUsage(int $couponId): bool
    {
        if ($couponId <= 0) {
            return true;
        }

        $db = DB();
        $db->query(
            'UPDATE cc_coupon SET total_used = total_used + 1 WHERE coupon_id = ? AND total_useable > total_used',
            [$couponId]
        );

        return $db->affectedRows() > 0;
    }

    /**
     * Insert order items, options, and decrement product stock atomically with row locks.
     */
    public function persistOrderItemsAndStock(int $orderId, Mycart $cart, array $box): void
    {
        $db         = DB();
        $allOptions = get_all_data_array('cc_option');

        foreach ($cart->contents() as $val) {
            $productId = (int) $val['id'];
            $qty       = (int) $val['qty'];

            if ($productId <= 0 || $qty <= 0) {
                throw new \RuntimeException('Invalid item quantity in cart.');
            }

            $productRow = $db->query(
                'SELECT product_id, quantity FROM cc_products WHERE product_id = ? FOR UPDATE',
                [$productId]
            )->getRow();

            if (empty($productRow) || (int) $productRow->quantity < $qty) {
                throw new \RuntimeException('Insufficient stock for one or more products.');
            }

            $withoutBox = in_array($val['id'], $box) ? '1' : null;
            $subtotal   = round((float) $val['price'] * $qty, 2);

            $dataOrder = [
                'order_id'    => $orderId,
                'product_id'  => $productId,
                'price'       => (float) $val['price'],
                'quantity'    => $qty,
                'without_box' => $withoutBox,
                'total_price' => $subtotal,
                'final_price' => $subtotal,
            ];

            $db->table('cc_order_item')->insert($dataOrder);
            $orderItemId = $db->insertID();

            $db->table('cc_products')
                ->where('product_id', $productId)
                ->update(['quantity' => (int) $productRow->quantity - $qty]);

            foreach ($allOptions as $vl) {
                $name = str_replace(' ', '', $vl->name);
                $key  = 'op_' . strtolower($name);
                if (!empty($val[$key])) {
                    $option = $db->table('cc_product_option')
                        ->where('option_value_id', (int) $val[$key])
                        ->where('product_id', $productId)
                        ->get()
                        ->getRow();

                    if (!empty($option)) {
                        $db->table('cc_order_option')->insert([
                            'order_id'        => $orderId,
                            'order_item_id'   => $orderItemId,
                            'product_id'      => $option->product_id,
                            'option_id'       => $option->option_id,
                            'option_value_id' => $option->option_value_id,
                            'name'            => strtolower($vl->name),
                            'value'           => get_data_by_id('name', 'cc_option_value', 'option_value_id', $option->option_value_id),
                        ]);
                    }
                }
            }
        }
    }

    /**
     * Award loyalty points to a logged-in customer when the point module is enabled.
     */
    public function awardCustomerPointsIfEnabled(int $orderId, float $cartTotal, int $customerId): void
    {
        if ($customerId <= 0) {
            return;
        }

        $query = DB()->table('cc_modules')
            ->join('cc_module_settings', 'cc_module_settings.module_id = cc_modules.module_id')
            ->where('cc_modules.module_key', 'point')
            ->get()
            ->getRow();

        if (!empty($query) && $query->status == '1') {
            $oldPoint  = (int) get_data_by_id('point', 'cc_customer', 'customer_id', $customerId);
            $point     = $cartTotal * (float) $query->value;
            $restPoint = $oldPoint + $point;

            DB()->table('cc_customer')
                ->where('customer_id', $customerId)
                ->update(['point' => $restPoint]);

            DB()->table('cc_customer_point_history')->insert([
                'customer_id'      => $customerId,
                'order_id'         => $orderId,
                'particulars'      => 'product purchase point',
                'trangaction_type' => 'Cr.',
                'point'            => $point,
                'rest_point'       => $restPoint,
            ]);

            DB()->table('cc_order')
                ->where('order_id', $orderId)
                ->update(['total_point' => $point]);
        }
    }
}
