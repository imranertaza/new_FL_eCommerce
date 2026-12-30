<?php namespace App\Controllers\Cart;
use App\Controllers\BaseController;
use App\Libraries\Mycart;
use App\Libraries\Offer_calculate;
use CodeIgniter\HTTP\ResponseInterface;

class Cart extends BaseController {

    protected $validation;
    protected $session;
    protected $cart;
    protected $offer_calculate;

    public function __construct()
    {
        $this->validation = \Config\Services::validation();
        $this->session = \Config\Services::session();
        $this->offer_calculate = new Offer_calculate();
        $this->cart = new Mycart();
    }

    /**
     * @description This method provides cart page view
     * @return void
     */
    public function index()
    {
        $settings = get_settings();
        $data['keywords'] = $settings['meta_keyword'];
        $data['description'] = $settings['meta_description'];
        $data['title'] = 'Shopping Cart';
        $data['offer'] = $this->offer_calculate->offer_discount($this->cart);

        $data['page_title'] = 'Cart';

        echo view('Theme/'.$settings['Theme'].'/Cart/index',$data);

    }

    /**
     * @description This method provides check option
     * @return ResponseInterface
     */
    public function checkoption(){
        $product_id = $this->request->getPost('product_id');
        $table = DB()->table('cc_product_option');
        $check = $table->where('product_id',$product_id)->countAllResults();

        $result = (!empty($check)) ? 'false' : 'true';

        // Return new CSRF token
        return $this->response
            ->setHeader('X-CSRF-TOKEN', csrf_hash())
            ->setBody($result);
    }

    /**
     * @description This method provides cart empty check
     * @return void
     */
    public function cart_empty_check(){
        if (empty($this->cart->contents())){
            $result = false;
        }else{
            $result = true;
        }
        print $result;
    }

    /**
     * @description This method provides add to cart
     * @return ResponseInterface
     */
    public function addToCart(){
        $product_id = (int) $this->request->getPost('product_id');
        $qty = (int) $this->request->getPost('qtyall');

        $size = $this->request->getPost('size');
        $color = $this->request->getPost('color');

        if ($product_id <= 0 || $qty <= 0) {
            return $this->response
                ->setHeader('X-CSRF-TOKEN', csrf_hash())
                ->setBody('Invalid quantity!');
        }

        $name = get_data_by_id('name','cc_products','product_id',$product_id);
        $price = get_data_by_id('price','cc_products','product_id',$product_id);
        $specialprice = get_data_by_id('special_price','cc_product_special','product_id',$product_id);
        if (!empty($specialprice)){
            $price = $specialprice;
        }
        $check = $this->check_qty($product_id , $qty);
        if ($check == true) {
            $data = array(
                'id' => $product_id,
                'name' => strval($name),
                'qty' => $qty,
                'price' => $price,
                'color' => $color,
                'size' => $size,
            );
            $this->cart->insert($data);
            $message = 'Successfully add to cart';
        }else{
            $message = 'not enough quantity!';
        }

        return $this->response
            ->setHeader('X-CSRF-TOKEN', csrf_hash())
            ->setBody($message);
    }

    /**
     * @description This method provides add to cart detail
     * @return ResponseInterface
     */
    public function addtocartdetail(){
        $product_id = (int) $this->request->getPost('product_id');
        $qty = (int) $this->request->getPost('qty');

        if ($product_id <= 0 || $qty <= 0) {
            return $this->response
                ->setHeader('X-CSRF-TOKEN', csrf_hash())
                ->setBody('Invalid quantity!');
        }

        $totalOptionPrice = 0;
        foreach(get_all_data_array('cc_option') as $vl) {
            $data[strtolower($vl->name)] = $this->request->getPost(strtolower($vl->name));

            $table = DB()->table('cc_product_option');
            $option = $table->where('option_value_id',$data[strtolower($vl->name)])->where('product_id',$product_id)->get()->getRow();

            if (!empty($option)) {
                if (empty($option->subtract)){
                    $totalOptionPrice = $totalOptionPrice + $option->price;
                }else{
                    $totalOptionPrice = $totalOptionPrice - $option->price;
                }
            }
        }

        $name = get_data_by_id('name','cc_products','product_id',$product_id);
        $price = get_data_by_id('price','cc_products','product_id',$product_id);
        $specialprice = get_data_by_id('special_price','cc_product_special','product_id',$product_id);
        if (!empty($specialprice)){
            $price = $specialprice;
        }

        $totalPrice = max(0, (float) $price + (float) $totalOptionPrice);
        $data = array(
            'id' => $product_id,
            'name' => strval($name),
            'qty' => $qty,
            'price' => $totalPrice,
        );

        foreach(get_all_data_array('cc_option') as $v) {
            $name = str_replace(' ','',$v->name);
            $data['op_'.strtolower($name)] = $this->request->getPost(strtolower($name));
        }

        $check = $this->check_qty($product_id , $qty);
        if ($check == true) {
            $this->cart->insert($data);
            $message = 'Successfully add to cart';
        }else{
            $message = 'not enough quantity!';
        }

        return $this->response
            ->setHeader('X-CSRF-TOKEN', csrf_hash())
            ->setBody($message);
    }

    /**
     * @description This method provides add to cart group
     * @return ResponseInterface
     */
    public function addToCartGroup(){

        $productId = $this->request->getPost('both_product[]');
        if(!empty($productId) && is_array($productId)) {
            foreach ($productId as $rawId) {
                $product_id = (int) $rawId;
                if ($product_id <= 0 || !$this->check_qty($product_id, 1)) {
                    continue;
                }
                $name = get_data_by_id('name', 'cc_products', 'product_id', $product_id);
                $price = get_data_by_id('price', 'cc_products', 'product_id', $product_id);
                $specialprice = get_data_by_id('special_price', 'cc_product_special', 'product_id', $product_id);
                if (!empty($specialprice)) {
                    $price = $specialprice;
                }
                $data = array(
                    'id' => $product_id,
                    'name' => strval($name),
                    'qty' => 1,
                    'price' => $price
                );
                $this->cart->insert($data);
            }
            $data['message'] = 'Successfully add to cart';
        }else{
            $data['message'] = 'No product selected. Please select any product.';
        }
        $data['csrfToken'] = csrf_hash();
        return $this->response->setJSON($data);
    }

    /**
     * @description This method provides update to cart
     * @return ResponseInterface
     */
    public function updateToCart(){
        $rowid = $this->request->getPost('rowid');
        $qty = (int) $this->request->getPost('qty');
        $data = array(
            'rowid' => $rowid,
            'qty'   => $qty
        );

        if ($qty <= 0) {
            $data['message'] = 'Invalid quantity!';
        } else {
            foreach($this->cart->contents() as $row) {
                if ($row['rowid'] === $rowid) {
                    $check = $this->check_qty((int) $row['id'], $qty);
                    if ($check === true) {
                        $this->cart->update($data);
                        $data['message'] = 'Successfully update to cart';
                    } else {
                        $data['message'] = 'not enough quantity!';
                    }
                }
            }
        }
        $data['cartTotal'] = Cart()->total();
        $data['csrfToken'] = csrf_hash();

        return $this->response->setJSON($data);
    }

    /**
     * @description This method provides remove to cart
     * @return ResponseInterface
     */
    public function removeToCart(){
        $rowid = $this->request->getPost('rowid');
        $this->cart->remove($rowid);

        if (empty($this->cart->contents())){
            unset($_SESSION['coupon_id']);
            unset($_SESSION['coupon_discount']);
            unset($_SESSION['coupon_discount_shipping']);
        }

        $total = Cart()->total();
        return $this->response
            ->setHeader('X-CSRF-TOKEN', csrf_hash())
            ->setBody($total);
    }

    /**
     * @description This method provides check qty
     * @param int $productID
     * @param int $qty
     * @return bool
     */
    private function check_qty($productID , $qty){
        $productID = (int) $productID;
        $qty = (int) $qty;
        if ($productID <= 0 || $qty <= 0) {
            return false;
        }

        $table = DB()->table('cc_products');
        $data = $table->where('product_id', $productID)->where('status', 'Active')->get()->getRow();
        if (!empty($data) && (int) $data->quantity >= $qty){
            return true;
        }else{
            return false;
        }
    }


}
