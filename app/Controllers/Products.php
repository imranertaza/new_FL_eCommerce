<?php

namespace App\Controllers;

use App\Libraries\Filter;
use App\Models\CategoryproductsModel;
use App\Models\ProductsSearchModel;

class Products extends BaseController {

    protected $validation;
    protected $session;
    protected $categoryproductsModel;
    protected $productsSearchModel;
    protected $filter;

    public function __construct()
    {
        $this->validation = \Config\Services::validation();
        $this->session = \Config\Services::session();
        $this->categoryproductsModel = new CategoryproductsModel();
        $this->productsSearchModel = new ProductsSearchModel();
        $this->filter = new Filter();
    }

    /**
     * @description This method provides product search page view
     * @return void
     */


public function search(){
        // ==========================================
        // 1. GET REQUEST PARAMETERS
        // ==========================================

        $cat_id = (int) $this->request->getGetPost('cat');

        $requestedCategoryId = (int) $this->request->getGetPost('category');

        $categoryId = ($requestedCategoryId > 0)
            ? $requestedCategoryId
            : $cat_id;

        $keyword = trim((string) $this->request->getGetPost('keywordTop'));

        $data['top_category'] = $cat_id;
        $data['keywordTop'] = $keyword;
        $data['keywordSearch'] = $keyword;

        $settings = get_settings();

        // ==========================================
        // 2. PAGINATION LIMIT
        // ==========================================

        $limitInput = $this->request->getGetPost('show');

        $limit = (int) (
            !empty($limitInput)
                ? $limitInput
                : ($settings['category_product_limit'] ?? 12)
        );

        $lemit = max(1, min($limit, 100));

        // ==========================================
        // 3. SORTING (WHITELIST)
        // ==========================================

        $sortInput = $this->request->getGetPost('shortBy');

        $sortOptions = [
            'name'       => ['cc_products.name', 'ASC'],
            'price_asc'  => ['cc_products.price', 'ASC'],
            'price_desc' => ['cc_products.price', 'DESC'],
        ];

        if (isset($sortOptions[$sortInput])) {
            $sortBy = $sortOptions[$sortInput];
        } else {
            $sortBy = ['cc_products.product_id', 'DESC'];
        }

        // ==========================================
        // 4. FILTER INPUTS
        // ==========================================

        $parseIds = function ($value) {
            if (!is_string($value) || $value === '') {
                return [];
            }

            $ids = array_map('intval', explode(',', $value));

            $ids = array_filter($ids, function ($id) {
                return $id > 0;
            });

            return array_values(array_unique($ids));
        };

        $brand = $parseIds(
            $this->request->getGetPost('manufacturer')
        );

        $options = $parseIds(
            $this->request->getGetPost('option')
        );

        $rating = $parseIds(
            $this->request->getGetPost('rating')
        );

        // ==========================================
        // 5. PRICE FILTER
        // ==========================================

        $price = [];

        $priceInput = $this->request->getGetPost('price');

        if (is_string($priceInput) && $priceInput !== '') {

            $priceParts = explode(',', $priceInput);

            if (
                count($priceParts) >= 2 &&
                is_numeric($priceParts[0]) &&
                is_numeric($priceParts[1])
            ) {
                $minPrice = (float) $priceParts[0];
                $maxPrice = (float) $priceParts[1];

                if (
                    $minPrice >= 0 &&
                    $maxPrice >= $minPrice
                ) {
                    $price = [$minPrice, $maxPrice];
                }
            }
        }

        // ==========================================
        // 6. VIEW FILTER VALUES
        // ==========================================

        $data['optionval'] = $options;
        $data['brandval'] = $brand;
        $data['ratingval'] = $rating;

        // ==========================================
        // 7. MODEL SELECTION
        // ==========================================

        $searchModel = ($categoryId > 0)
            ? 'categoryproductsModel'
            : 'productsSearchModel';

        // ==========================================
        // 8. REUSABLE SAFE FILTER FUNCTION
        // ==========================================

        $applyFilters = function ($builder, $includeKeyword = true) use (
            $categoryId,
            $brand,
            $rating,
            $price,
            $keyword
        ) {

            // Category
            if ($categoryId > 0) {
                $builder->where('cc_product_to_category.category_id', $categoryId);
            }

            // Manufacturer / Brand
            if (!empty($brand)) {
                $builder->whereIn('cc_products.brand_id', $brand);
            }

            // Rating
            if (!empty($rating)) {
                $builder->whereIn('cc_products.average_feedback', $rating);
            }

            // Price
            if (!empty($price)) {

                $builder->where(
                    'cc_products.price >=',
                    $price[0]
                );

                $builder->where(
                    'cc_products.price <=',
                    $price[1]
                );
            }

            // Keyword
            if ($includeKeyword && !empty($keyword)) {
                $builder->like('cc_products.name', $keyword);
            }

            return $builder;
        };

        // ==========================================
        // 9. OPTION FILTER IDS
        // ==========================================

        $countOption = [];

        if (!empty($options)) {

            foreach ($options as $valOp) {

                $optId = get_data_by_id(
                    'option_id',
                    'cc_product_option',
                    'option_value_id',
                    $valOp
                );

                if (!empty($optId)) {

                    // Supports a single returned option_id
                    $countOption[] = (int) $optId;
                }
            }

            $countOption = array_values(
                array_unique($countOption)
            );
        }

        // ==========================================
        // 10. PRODUCT SEARCH
        // ==========================================

        $data['products'] = [];

        if ($categoryId > 0 || !empty($keyword)) {

            $builder = $this->$searchModel;

            if (!empty($options)) {

                $builder->all_join();
                $builder->whereIn('cc_product_option.option_value_id', $options);

                if (!empty($countOption)) {

                    $builder->having(
                        'COUNT(DISTINCT cc_product_option.option_id) >=',
                        count($countOption)
                    );
                } else {

                    // No valid option IDs found
                    $builder->where('1 =', 0);
                }
            } else {

                $builder->query();
            }

            $applyFilters($builder);

            $data['products'] = $builder
                ->orderBy($sortBy[0], $sortBy[1])
                ->paginate($lemit);
        }

        // ==========================================
        // 11. GET PRODUCTS FOR FILTER SIDEBAR
        // ==========================================

        $productsArr = [];
        $productsBas = [];

        if ($categoryId > 0 || !empty($keyword)) {

            // Base query without manufacturer filter
            $baseBuilder = $this->$searchModel->query();

            if ($categoryId > 0) {
                $baseBuilder->where('cc_product_to_category.category_id', $categoryId);
            }

            if (!empty($keyword)) {
                $baseBuilder->like('cc_products.name', $keyword);
            }

            $productsBas = $baseBuilder->findAll();

            if (!empty($brand)) {
                // Query with active manufacturer filter
                $filterBuilder = $this->$searchModel->query();

                if ($categoryId > 0) {
                    $filterBuilder->where('cc_product_to_category.category_id', $categoryId);
                }

                if (!empty($keyword)) {
                    $filterBuilder->like('cc_products.name', $keyword);
                }

                $filterBuilder->whereIn('cc_products.brand_id', $brand);

                $productsArr = $filterBuilder->findAll();
            } else {
                $productsArr = $productsBas;
            }
        }

        // ==========================================
        // 12. PAGINATION
        // ==========================================

        if (!empty($data['products'])) {

            $data['pager'] = $this->$searchModel->pager;

            $data['links'] = $data['pager']->links(
                'default',
                'custome_link'
            );

            $data['totalPro'] = $data['pager']->getTotal();

        } else {

            $data['pager'] = '';
            $data['links'] = '';
            $data['totalPro'] = 0;
        }

        // ==========================================
        // 13. FILTER SIDEBAR
        // ==========================================

        $filter = $this->filter->getSettings($productsArr);

        $data['price'] = $filter->product_array_by_price_range();

        $data['optionView'] = $filter->product_array_by_options(
            $data['optionval']
        );

        $data['brandView'] = $filter->product_array_by_brand(
            $data['brandval']
        );

        $data['ratingView'] = $filter->product_array_by_rating_view(
            $data['ratingval']
        );

        $data['productsArr'] = $productsArr;

        // Manufacturer filter should display all available brands
        // in the current category/search results.

        if (!empty($brand)) {

            $baseFilter = $this->filter->getSettings($productsBas);

            $data['brandView'] = $baseFilter->product_array_by_brand(
                $data['brandval']
            );
        }

        // ==========================================
        // 14. PRICE VIEW
        // ==========================================

        $data['searchPrice'] = $price[0] ?? '';

        $data['fstprice'] = $price[0]
            ?? ($data['price']['minPrice'] ?? 0);

        $data['lstPrice'] = $price[1]
            ?? ($data['price']['maxPrice'] ?? 0);

        // ==========================================
        // 15. CATEGORY DATA
        // ==========================================

        $table = DB()->table('cc_product_category');

        $data['parent_Cat'] = [];

        if ($cat_id > 0) {

            $data['parent_Cat'] = $table
                ->where('parent_id', $cat_id)
                ->where('status', '1')
                ->get()
                ->getResult();
        }

        $table = DB()->table('cc_product_category');

        $data['main_Cat'] = $table
            ->where('parent_id', null)
            ->get()
            ->getResult();

        // ==========================================
        // 16. PAGE META DATA
        // ==========================================

        $data['prod_cat_id'] = $cat_id;

        $data['page_title'] = 'Category products';

        $data['keywords'] = $settings['meta_keyword'];

        $data['description'] = $settings['meta_description'];

        $data['title'] = !empty($cat_id)
            ? get_data_by_id(
                'category_name',
                'cc_product_category',
                'prod_cat_id',
                $cat_id
            )
            : 'Search';

        // ==========================================
        // 17. LOAD VIEW
        // ==========================================

        echo view(
            'Theme/' . $settings['Theme'] . '/Category/index',
            $data
        );
    }


}
