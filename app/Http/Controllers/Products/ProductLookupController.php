<?php

namespace App\Http\Controllers\Products;

use App\Http\Controllers\BaseController;
use App\Models\CombinedProduct;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductPack;
use App\Models\ProductVariant;
use App\Models\ProductWarehouseLocation;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserWarehouse;
use App\Models\Warehouse;
use App\Services\Inventory\WarehouseAccess;
use App\utils\helpers;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

/**
 * Product lookups used by the document and POS forms: product detail, products
 * by warehouse (picker), the line data of one product / variant, stock alerts
 * and the materials list.
 *
 * Moved verbatim from ProductsController, which keeps thin delegating actions
 * so the routes and their names stay unchanged.
 */
class ProductLookupController extends BaseController
{
    // --------------  Show Product Details ---------------\\

    public function Get_Products_Details(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'view', Product::class);
        $helpers = new helpers;

        $Product = Product::with(['category', 'categories', 'subCategory', 'subcategories', 'images', 'sizeGuide'])
            ->where('deleted_at', '=', null)
            ->findOrFail($id);
        // get warehouses assigned to user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        $item['id'] = $Product->id;
        $item['type'] = $Product->type;
        $item['code'] = $Product->code;
        $item['gtin'] = $Product->gtin ?? '';
        $item['points'] = $Product->points;
        $item['Type_barcode'] = $Product->Type_barcode;
        $item['name'] = $Product->name;
        $item['note'] = $Product->note;
        $item['category'] = optional($Product->category)->name;
        $item['categories'] = $Product->apiCategoriesList();
        $item['sub_category'] = optional($Product->subCategory)->name;
        $item['subcategories'] = $Product->apiSubcategoriesList();
        $item['brand'] = $Product['brand'] ? $Product['brand']->name : 'N/D';
        $item['size_guide'] = $Product->sizeGuide ? [
            'id' => $Product->sizeGuide->id,
            'name' => $Product->sizeGuide->name,
            'image' => $Product->sizeGuide->image,
            'columns' => is_array($Product->sizeGuide->columns) ? $Product->sizeGuide->columns : [],
            'rows' => is_array($Product->sizeGuide->rows) ? $Product->sizeGuide->rows : [],
        ] : null;
        $item['price'] = $Product->price;
        $item['wholesale_price'] = $Product->wholesale_price;
        $item['min_price'] = $Product->min_price;
        $item['cost'] = $Product->cost;
        $item['stock_alert'] = $Product->stock_alert;
        $item['weight'] = $Product->weight;
        $item['taxe'] = $Product->TaxNet;
        $item['tax_method'] = $Product->tax_method === 1 ? 'Exclusive' : 'Inclusive';
        $symbol = $helpers->Get_Currency_Code();
        $item['discount'] = $Product->discount_method === 1 ? $Product->discount.' '.'%' : $Product->discount.' '.$symbol;

        // ——— Warranty & Guarantee ———
        $item['warranty_period'] = $Product->warranty_period;
        $item['warranty_unit'] = $Product->warranty_unit;
        $item['warranty_terms'] = $Product->warranty_terms;

        $item['has_guarantee'] = (bool) $Product->has_guarantee;
        $item['guarantee_period'] = $Product->guarantee_period;
        $item['guarantee_unit'] = $Product->guarantee_unit;

        // Pharmacy: surface batch tracking flag so the detail UI can render the Batches section.
        $item['is_batch_tracked'] = (bool) ($Product->is_batch_tracked ?? false);

        if ($Product->type == 'is_single') {
            $item['type_name'] = 'Single';
            $item['unit'] = $Product['unit']->ShortName;

        } elseif ($Product->type == 'is_variant') {
            $item['type_name'] = 'Variable';
            $item['unit'] = $Product['unit']->ShortName;

        } else {
            $item['type_name'] = 'Service';
            $item['unit'] = '----';

        }

        if ($Product->type == 'is_combo') {
            $combined_products = CombinedProduct::where('product_id', $id)->with('product.unit')->get();

            $materiels = $combined_products->map(function ($combinedProduct) {
                return [
                    'name' => $combinedProduct->product->name,
                    'code' => $combinedProduct->product->code,
                    'quantity' => $combinedProduct->quantity,
                ];
            });

            $item['products_combo_data'] = $materiels;

        }

        if ($Product->is_variant) {
            $item['is_variant'] = 'yes';
            $productsVariants = ProductVariant::where('product_id', $id)
                ->where('deleted_at', null)
                ->get();
            foreach ($productsVariants as $variant) {
                $ProductVariant['id'] = (int) $variant->id;
                $ProductVariant['code'] = $variant->code;
                $ProductVariant['gtin'] = $variant->gtin ?? null;
                $ProductVariant['image'] = $variant->image ?: 'no-image.png';
                $ProductVariant['name'] = $variant->name;
                $ProductVariant['cost'] = number_format($variant->cost, helpers::price_decimals(), '.', ',');
                $ProductVariant['price'] = number_format($variant->price, helpers::price_decimals(), '.', ',');
                $ProductVariant['wholesale'] = isset($variant->wholesale)
                    ? number_format((float) $variant->wholesale, helpers::price_decimals(), '.', ',')
                    : number_format(0, helpers::price_decimals(), '.', ',');
                $ProductVariant['min_price'] = isset($variant->min_price)
                    ? number_format((float) $variant->min_price, helpers::price_decimals(), '.', ',')
                    : number_format(0, helpers::price_decimals(), '.', ',');

                $item['products_variants_data'][] = $ProductVariant;

                foreach ($warehouses as $warehouse) {
                    $product_warehouse = DB::table('product_warehouse')
                        ->where('product_id', $id)
                        ->where('deleted_at', '=', null)
                        ->where('warehouse_id', $warehouse->id)
                        ->where('product_variant_id', $variant->id)
                        ->select(DB::raw('SUM(product_warehouse.qte) AS sum'))
                        ->first();

                    $war_var['mag'] = $warehouse->name;
                    $war_var['variant'] = $variant->name;
                    $war_var['qte'] = $product_warehouse->sum;
                    $item['CountQTY_variants'][] = $war_var;
                }

            }
        } else {
            $item['is_variant'] = 'no';
            $item['CountQTY_variants'] = [];
        }

        foreach ($warehouses as $warehouse) {
            $product_warehouse_data = DB::table('product_warehouse')
                ->where('deleted_at', '=', null)
                ->where('product_id', $id)
                ->where('warehouse_id', $warehouse->id)
                ->select(DB::raw('SUM(product_warehouse.qte) AS sum'))
                ->first();

            $war['mag'] = $warehouse->name;
            $war['qte'] = $product_warehouse_data->sum;
            $item['CountQTY'][] = $war;
        }

        $allimages = $Product->productGalleryFilenames();
        $mainImage = $Product->primaryProductImageFilename();
        if ($mainImage !== '' && ($key = array_search($mainImage, $allimages, true)) !== false && $key !== 0) {
            array_splice($allimages, $key, 1);
            array_unshift($allimages, $mainImage);
        }
        $item['image'] = $mainImage !== '' ? $mainImage : ($allimages[0] ?? '');
        $item['images'] = $allimages;

        // Multi-Pack Selling: list the product's packs when the feature is enabled
        // (single and variant products). Empty otherwise, so the detail UI hides
        // the section. Variant packs carry their variant's name for display.
        $item['packs'] = [];
        $setting = Setting::whereNull('deleted_at')->first();
        if ((bool) ($setting->enable_multi_pack_selling ?? false) && in_array($Product->type, ['is_single', 'is_variant'], true)) {
            $packVariantNames = $Product->type == 'is_variant'
                ? ProductVariant::where('product_id', $id)->whereNull('deleted_at')->pluck('name', 'id')
                : collect();
            foreach (ProductPack::where('product_id', $id)
                ->whereNull('deleted_at')
                ->orderBy('product_variant_id')
                ->orderBy('is_default', 'desc')
                ->orderBy('id')
                ->get() as $pack) {
                if ($pack->product_variant_id && ! $packVariantNames->has($pack->product_variant_id)) {
                    continue; // pack of a deleted variant
                }
                $item['packs'][] = [
                    'id' => $pack->id,
                    'name' => $pack->name,
                    'barcode' => $pack->barcode,
                    'multiplier' => (float) $pack->multiplier,
                    'price' => number_format((float) $pack->price, helpers::price_decimals(), '.', ','),
                    'is_active' => (bool) $pack->is_active,
                    'is_default' => (bool) $pack->is_default,
                    'variant_name' => $pack->product_variant_id ? $packVariantNames[$pack->product_variant_id] : null,
                ];
            }
        }

        // Axes, specs, price range, stock as variants × branches, price levels.
        $item += app(\App\Services\Catalog\ProductOverview::class)->build($Product, $warehouses);

        $data[] = $item;

        return response()->json($data[0]);

    }

    // ------------ Get products By Warehouse -----------------\\

    public function Products_by_Warehouse(Request $request, $id)
    {
        // Had no check at all: any signed-in user could list another branch's
        // stock (and pick its rows into a sale/transfer form).
        WarehouseAccess::authorize($request->user('api'), $id);

        $data = [];
        $product_warehouse_query = product_warehouse::with('warehouse', 'product.unitSale', 'product.unitPurchase', 'productVariant')
            ->where(function ($query) use ($request, $id) {
                return $query->where('warehouse_id', $id)
                    ->where('deleted_at', '=', null)
                    ->where(function ($query) use ($request) {
                        return $query->whereHas('product', function ($q) use ($request) {
                            // Only allow active products in all flows (sales, purchases, etc.)
                            $q->where('is_active', 1);
                            if ($request->is_sale == '1') {
                                $q->where('not_selling', '=', 0);
                            }
                        });
                    })

                    ->where(function ($query) use ($request) {
                        return $query->whereHas('product', function ($q) use ($request) {
                            if (isset($request->product_combo) && $request->product_combo == '1') {
                                $q->whereIn('type', ['is_combo', 'is_single', 'is_variant', 'is_service']);
                            } elseif (! isset($request->product_combo) || $request->product_combo == '0') {
                                $q->whereNotIn('type', ['is_combo']);
                            }
                        });
                    })

                    ->where(function ($query) use ($request) {
                        if ($request->stock == '1' && $request->product_service == '1') {
                            return $query->where('qte', '>', 0)->orWhere('manage_stock', false);

                        } elseif ($request->stock == '1' && $request->product_service == '0') {
                            return $query->where('qte', '>', 0)->orWhere('manage_stock', true);

                        } elseif ($request->product_service == '1') {
                            // No stock enforcement, but services requested:
                            // include stock-managed products and non-managed (service) products.
                            return $query;

                        } else {
                            return $query->where('manage_stock', true);
                        }
                    });
            });

        // Invoice forms search on the server instead of downloading every row
        // of the branch. Either param switches to the short, ranked list; with
        // neither the full response stays as it was (Barcode.vue, older screens).
        if ($request->filled('search') || $request->filled('limit')) {
            $this->applyProductPickerSearch($product_warehouse_query, $request);
        }

        $product_warehouse_data = $product_warehouse_query->get();

        // The scanned text is a pack barcode: tell the form which pack to start on.
        $scanPacks = [];
        $search = trim((string) $request->query('search', ''));
        if ($search !== '' && $this->packScanOn($request)) {
            foreach (ProductPack::whereNull('deleted_at')->where('is_active', 1)->where('is_default', 0)->where('barcode', $search)->get() as $pack) {
                $scanPacks[$pack->product_id.':'.($pack->product_variant_id ?? 0)] = $pack->id;
            }
        }

        $tierPricing = app(\App\Services\CustomerTierPricing::class);
        $tierPricing->preloadItemPrices($product_warehouse_data->pluck('product_id')->map(fn ($id) => (int) $id)->all());

        foreach ($product_warehouse_data as $product_warehouse) {

            if ($product_warehouse->product_variant_id) {
                $item['product_variant_id'] = $product_warehouse->product_variant_id;

                $item['code'] = $product_warehouse['productVariant']->code;
                $item['Variant'] = '['.$product_warehouse['productVariant']->name.']'.$product_warehouse['product']->name;
                $item['name'] = '['.$product_warehouse['productVariant']->name.']'.$product_warehouse['product']->name;
                $item['barcode'] = $product_warehouse['productVariant']->code;

                $product_price = $product_warehouse['productVariant']->price;

            } else {
                $item['product_variant_id'] = null;
                $item['Variant'] = null;
                $item['code'] = $product_warehouse['product']->code;
                $item['name'] = $product_warehouse['product']->name;
                $item['barcode'] = $product_warehouse['product']->code;

                $product_price = $product_warehouse['product']->price;
            }

            // The parent product's own code. A variant row exposes only the
            // variant code above, so without this searching by the main code
            // could never match a variant.
            $item['product_code'] = $product_warehouse['product']->code;
            $item['scan_pack_id'] = $scanPacks[$product_warehouse->product_id.':'.($product_warehouse->product_variant_id ?? 0)] ?? null;

            $item['id'] = $product_warehouse->product_id;
            $item['product_type'] = $product_warehouse['product']->type;
            $item['Type_barcode'] = $product_warehouse['product']->Type_barcode;
            $firstimage = explode(',', $product_warehouse['product']->image);
            $item['image'] = $firstimage[0];

            if ($product_warehouse['product']['unitSale']) {

                if ($product_warehouse['product']['unitSale']->operator == '/') {
                    $item['qte_sale'] = $product_warehouse->qte * $product_warehouse['product']['unitSale']->operator_value;
                    $price = $product_price / $product_warehouse['product']['unitSale']->operator_value;
                } else {
                    $item['qte_sale'] = $product_warehouse->qte / $product_warehouse['product']['unitSale']->operator_value;
                    $price = $product_price * $product_warehouse['product']['unitSale']->operator_value;
                }

            } else {
                $item['qte_sale'] = $product_warehouse['product']->type != 'is_service' ? $product_warehouse->qte : '---';
                $price = $product_price;
            }

            // Compute wholesale price per sale unit (min_price is returned raw from DB)
            $wholesale_product_price = isset($product_warehouse['product']->wholesale_price) ? $product_warehouse['product']->wholesale_price : $product_price;

            if ($product_warehouse['product']['unitSale']) {
                if ($product_warehouse['product']['unitSale']->operator == '/') {
                    $wholesale_unit_price = $wholesale_product_price / $product_warehouse['product']['unitSale']->operator_value;
                } else {
                    $wholesale_unit_price = $wholesale_product_price * $product_warehouse['product']['unitSale']->operator_value;
                }
            } else {
                $wholesale_unit_price = $wholesale_product_price;
            }

            if ($product_warehouse['product']['unitPurchase']) {

                if ($product_warehouse['product']['unitPurchase']->operator == '/') {
                    $item['qte_purchase'] = round($product_warehouse->qte * $product_warehouse['product']['unitPurchase']->operator_value, 5);
                } else {
                    $item['qte_purchase'] = round($product_warehouse->qte / $product_warehouse['product']['unitPurchase']->operator_value, 5);
                }

            } else {
                $item['qte_purchase'] = $product_warehouse->qte;
            }

            $item['manage_stock'] = $product_warehouse->manage_stock;
            $item['qte'] = $product_warehouse['product']->type != 'is_service' ? $product_warehouse->qte : '---';
            $item['unitSale'] = $product_warehouse['product']['unitSale'] ? $product_warehouse['product']['unitSale']->ShortName : '';
            $item['unitPurchase'] = $product_warehouse['product']['unitPurchase'] ? $product_warehouse['product']['unitPurchase']->ShortName : '';

            // Discount

            if ($product_warehouse['product']->discount !== 0.0) {
                if ($product_warehouse['product']->discount_method == '1') {
                    $discount = $price * $product_warehouse['product']->discount / 100;
                    $item['discount'] = $product_warehouse['product']->discount;
                    $item['DiscountNet'] = $discount;
                    $price_discounted = $price - $discount;
                    $item['discount_method'] = '1';
                } else {
                    $discount = $product_warehouse['product']->discount;
                    $item['discount'] = $product_warehouse['product']->discount;
                    $item['DiscountNet'] = $product_warehouse['product']->discount;
                    $price_discounted = $price - $product_warehouse['product']->discount;
                    $item['discount_method'] = '2';
                }

            } else {
                $item['discount'] = 0;
                $item['DiscountNet'] = 0;
                $item['discount_method'] = '2';
                $price_discounted = $product_price;

            }

            // Tax
            if ($product_warehouse['product']->TaxNet !== 0.0) {
                // Exclusive
                if ($product_warehouse['product']->tax_method == '1') {
                    $tax_price = $price_discounted * $product_warehouse['product']->TaxNet / 100;
                    $item['Net_price'] = $price_discounted + $tax_price;
                    // Inxclusive
                } else {
                    $item['Net_price'] = $price_discounted;
                }
            } else {
                $item['Net_price'] = $price_discounted;
            }

            // Apply discount/tax to wholesale and min prices as well
            // Wholesale
            if ($product_warehouse['product']->discount !== 0.0) {
                if ($product_warehouse['product']->discount_method == '1') {
                    $wholesale_discount = $wholesale_unit_price * $product_warehouse['product']->discount / 100;
                    $wholesale_price_discounted = $wholesale_unit_price - $wholesale_discount;
                } else {
                    $wholesale_discount = $product_warehouse['product']->discount;
                    $wholesale_price_discounted = $wholesale_unit_price - $wholesale_discount;
                }
            } else {
                $wholesale_discount = 0;
                $wholesale_price_discounted = $wholesale_unit_price;
            }

            if ($product_warehouse['product']->TaxNet !== 0.0) {
                if ($product_warehouse['product']->tax_method == '1') {
                    $wholesale_tax_price = $wholesale_price_discounted * $product_warehouse['product']->TaxNet / 100;
                    $wholesale_net_price = $wholesale_price_discounted + $wholesale_tax_price;
                } else {
                    $wholesale_tax_price = $wholesale_price_discounted * $product_warehouse['product']->TaxNet / 100;
                    $wholesale_net_price = $wholesale_price_discounted;
                }
            } else {
                $wholesale_tax_price = 0;
                $wholesale_net_price = $wholesale_price_discounted;
            }

            $item['Unit_price_wholesale'] = $wholesale_unit_price;
            $item['wholesale_Net_price'] = $wholesale_net_price;
            // return raw min price from DB without discount/tax/unit conversion
            $item['min_price'] = $product_warehouse['product']->min_price ?? 0;
            $item['tier_prices'] = $tierPricing->saleUnitPrices((int) $product_warehouse->product_id, $product_warehouse->product_variant_id ? (int) $product_warehouse->product_variant_id : null, $product_warehouse['product']['unitSale']);

            $data[] = $item;
        }

        return response()->json($data);
    }

    /**
     * Product picker search for get_Products_by_warehouse: product name/code,
     * the row's OWN variant code/name, or a GTIN. An exact code/GTIN hit ranks
     * first (a scanned barcode must never be cut off by the limit), then rows
     * of a product whose parent code matches exactly, then the rest by name.
     */
    /** Pack barcodes are scanned on sale forms when Multi-Pack Selling is on. */
    private function packScanOn(Request $request): bool
    {
        return $request->is_sale == '1' && Schema::hasColumn('product_packs', 'barcode')
            && (bool) (Setting::whereNull('deleted_at')->value('enable_multi_pack_selling') ?? false);
    }

    private function applyProductPickerSearch($query, Request $request): void
    {
        $search = trim((string) $request->query('search', ''));
        $limit = (int) $request->query('limit', 30);
        $limit = $limit > 0 ? min($limit, 100) : 30;

        if ($request->boolean('only_in_stock')) {
            $query->where('product_warehouse.qte', '>', 0);
        }

        if ($search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $packScan = $this->packScanOn($request);
            $query->where(function ($q) use ($like, $search, $packScan) {
                $q->whereHas('product', function ($p) use ($like, $search) {
                    $p->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('gtin', $search);
                })->orWhereHas('productVariant', function ($v) use ($like, $search) {
                    $v->where('code', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('gtin', $search);
                });
                // A box / carton barcode (sale forms): the row of that pack's item.
                if ($packScan) {
                    $q->orWhereExists(fn ($pk) => $pk->from('product_packs')
                        ->whereColumn('product_packs.product_id', 'product_warehouse.product_id')
                        ->whereRaw('(product_packs.product_variant_id = product_warehouse.product_variant_id OR (product_packs.product_variant_id IS NULL AND product_warehouse.product_variant_id IS NULL))')
                        ->whereNull('product_packs.deleted_at')->where('product_packs.is_active', 1)
                        ->where('product_packs.is_default', 0)->where('product_packs.barcode', $search));
                }
            });

            $query->orderByRaw(
                'CASE
                    WHEN product_warehouse.product_variant_id IS NOT NULL AND EXISTS (
                        SELECT 1 FROM product_variants pv_rank
                        WHERE pv_rank.id = product_warehouse.product_variant_id AND (pv_rank.code = ? OR pv_rank.gtin = ?)
                    ) THEN 0
                    WHEN product_warehouse.product_variant_id IS NULL AND EXISTS (
                        SELECT 1 FROM products p_rank
                        WHERE p_rank.id = product_warehouse.product_id AND (p_rank.code = ? OR p_rank.gtin = ?)
                    ) THEN 0
                    WHEN EXISTS (
                        SELECT 1 FROM products p_rank
                        WHERE p_rank.id = product_warehouse.product_id AND p_rank.code = ?
                    ) THEN 1
                    ELSE 2
                END',
                [$search, $search, $search, $search, $search]
            );
        }

        $query->orderBy(
            Product::select('name')->whereColumn('products.id', 'product_warehouse.product_id')->limit(1)
        )->orderBy('product_warehouse.id')->limit($limit);
    }

    // ------------ Get product By ID -----------------\\
    public function show_product_data($id, $variant_id, $warehouse_id = null)
    {

        $Product_data = Product::with('unit')
            ->where('id', $id)
            ->where('deleted_at', '=', null)
            ->where('is_active', 1)
            ->firstOrFail();

        $data = [];
        $item['id'] = $Product_data['id'];
        $item['image'] = $Product_data['image'];
        $item['product_type'] = $Product_data['type'];
        $item['Type_barcode'] = $Product_data['Type_barcode'];

        $item['unit_id'] = $Product_data['unit'] ? $Product_data['unit']->id : '';
        $item['unit'] = $Product_data['unit'] ? $Product_data['unit']->ShortName : '';

        $item['purchase_unit_id'] = $Product_data['unitPurchase'] ? $Product_data['unitPurchase']->id : '';
        $item['unitPurchase'] = $Product_data['unitPurchase'] ? $Product_data['unitPurchase']->ShortName : '';

        $item['sale_unit_id'] = $Product_data['unitSale'] ? $Product_data['unitSale']->id : '';
        $item['unitSale'] = $Product_data['unitSale'] ? $Product_data['unitSale']->ShortName : '';

        $item['tax_method'] = $Product_data['tax_method'];
        $item['tax_percent'] = $Product_data['TaxNet'];

        $item['discount_method'] = $Product_data['discount_method'];
        $item['discount'] = $Product_data['discount'];

        $item['is_imei'] = $Product_data['is_imei'];
        $item['not_selling'] = $Product_data['not_selling'];
        $item['hide_from_online_store'] = $Product_data['hide_from_online_store'] ?? 0;
        $item['is_batch_tracked'] = (bool) ($Product_data['is_batch_tracked'] ?? false);

        // product single
        if ($Product_data['type'] == 'is_single') {
            $product_price = $Product_data['price'];
            $product_cost = $Product_data['cost'];

            $item['code'] = $Product_data['code'];
            $item['name'] = $Product_data['name'];

            // product is_variant
        } elseif ($Product_data['type'] == 'is_variant') {

            $product_variant_data = ProductVariant::where('product_id', $id)
                ->where('id', $variant_id)->first();

            $product_price = $product_variant_data['price'];
            $product_cost = $product_variant_data['cost'];
            $item['code'] = $product_variant_data['code'];
            $item['name'] = '['.$product_variant_data['name'].']'.$Product_data['name'];

            // product is_service
        } else {

            $product_price = $Product_data['price'];
            $product_cost = 0;

            $item['code'] = $Product_data['code'];
            $item['name'] = $Product_data['name'];
        }

        // check if product has Unit sale
        if ($Product_data['unitSale']) {

            if ($Product_data['unitSale']->operator == '/') {
                $price = $product_price / $Product_data['unitSale']->operator_value;

            } else {
                $price = $product_price * $Product_data['unitSale']->operator_value;
            }

        } else {
            $price = $product_price;
        }

        // check if product has Unit Purchase

        if ($Product_data['unitPurchase']) {

            if ($Product_data['unitPurchase']->operator == '/') {
                $cost = $product_cost / $Product_data['unitPurchase']->operator_value;
            } else {
                $cost = $product_cost * $Product_data['unitPurchase']->operator_value;
            }

        } else {
            $cost = 0;
        }

        $item['Unit_cost'] = $cost;
        $item['fix_cost'] = $product_cost;
        $item['Unit_price'] = $price;
        $item['fix_price'] = $product_price;

        // Calculate wholesale price with same unit conversion (min_price returned raw)
        if ($Product_data['type'] == 'is_variant' && isset($product_variant_data)) {
            $wholesale_product_price = isset($product_variant_data['wholesale']) && $product_variant_data['wholesale'] !== null
                ? $product_variant_data['wholesale']
                : $product_price;
        } else {
            $wholesale_product_price = isset($Product_data->wholesale_price) && $Product_data->wholesale_price !== null
                ? $Product_data->wholesale_price
                : $product_price;
        }

        if ($Product_data['unitSale']) {
            if ($Product_data['unitSale']->operator == '/') {
                $wholesale_unit_price = $wholesale_product_price / $Product_data['unitSale']->operator_value;
            } else {
                $wholesale_unit_price = $wholesale_product_price * $Product_data['unitSale']->operator_value;
            }
        } else {
            $wholesale_unit_price = $wholesale_product_price;
        }

        if ($Product_data->discount !== 0.0) {
            if ($Product_data['discount_method'] == '1') {
                $discount = $product_price * $Product_data['discount'] / 100;
                $item['discount'] = $Product_data->discount;
                $item['DiscountNet'] = $discount;
                $price_discount = $product_price - $discount;
                $item['discount_method'] = '1';
            } else {
                $discount = $Product_data->discount;
                $item['discount'] = $Product_data->discount;
                $item['DiscountNet'] = $Product_data->discount;
                $price_discount = $product_price - $Product_data->discount;
                $item['discount_method'] = '2';
            }

        } else {
            $item['discount'] = 0;
            $item['DiscountNet'] = 0;
            $item['discount_method'] = '2';
            $price_discount = $product_price;

        }

        if ($Product_data->TaxNet !== 0.0) {
            // Exclusive
            if ($Product_data['tax_method'] == '1') {
                $tax_price = $price_discount * $Product_data['TaxNet'] / 100;
                $tax_cost = $cost * $Product_data['TaxNet'] / 100;

                $item['Total_cost'] = $cost + $tax_cost;
                $item['Total_price'] = $price_discount + $tax_price;
                $item['Net_cost'] = $cost;
                $item['Net_price'] = $price_discount;
                $item['tax_price'] = $tax_price;
                $item['tax_cost'] = $tax_cost;

                // Inxclusive
            } else {
                $tax_price = $price_discount * $Product_data['TaxNet'] / 100;
                $tax_cost = $cost * $Product_data['TaxNet'] / 100;

                $item['Total_cost'] = $cost;
                $item['Total_price'] = $price_discount;
                $item['Net_cost'] = $cost - $tax_cost;
                $item['Net_price'] = $price_discount - $tax_price;
                $item['tax_price'] = $tax_price;
                $item['tax_cost'] = $tax_cost;
            }
        } else {
            $item['Total_cost'] = $cost;
            $item['Total_price'] = $price_discount;
            $item['Net_cost'] = $cost;
            $item['Net_price'] = $price_discount;
            $item['tax_price'] = 0;
            $item['tax_cost'] = 0;
        }

        // Compute wholesale and min final prices with same discount/tax logic
        // Wholesale
        if ($Product_data->discount !== 0.0) {
            if ($Product_data['discount_method'] == '1') {
                $wholesale_discount = $wholesale_unit_price * $Product_data['discount'] / 100;
                $wholesale_price_discount = $wholesale_unit_price - $wholesale_discount;
            } else {
                $wholesale_discount = $Product_data->discount;
                $wholesale_price_discount = $wholesale_unit_price - $wholesale_discount;
            }
        } else {
            $wholesale_discount = 0;
            $wholesale_price_discount = $wholesale_unit_price;
        }

        if ($Product_data->TaxNet !== 0.0) {
            if ($Product_data['tax_method'] == '1') {
                $wholesale_tax_price = $wholesale_price_discount * $Product_data['TaxNet'] / 100;
                $wholesale_total_price = $wholesale_price_discount + $wholesale_tax_price;
            } else {
                $wholesale_tax_price = $wholesale_price_discount * $Product_data['TaxNet'] / 100;
                $wholesale_total_price = $wholesale_price_discount;
            }
        } else {
            $wholesale_tax_price = 0;
            $wholesale_total_price = $wholesale_price_discount;
        }

        $item['Unit_price_wholesale'] = $wholesale_unit_price;
        $item['wholesale_Net_price'] = $wholesale_total_price;
        $item['tier_prices'] = app(\App\Services\CustomerTierPricing::class)->saleUnitPrices((int) $Product_data->id, $Product_data['type'] == 'is_variant' ? (int) $variant_id : null, $Product_data['unitSale']);

        // Compute min price per sale unit (no discount/tax), to compare with Net_price
        $min_price_raw = ($Product_data['type'] == 'is_variant' && isset($product_variant_data))
            ? ($product_variant_data['min_price'] ?? 0)
            : ($Product_data->min_price ?? 0);

        if ($Product_data['unitSale']) {
            if ($Product_data['unitSale']->operator == '/') {
                $min_unit_price = $min_price_raw / $Product_data['unitSale']->operator_value;
            } else {
                $min_unit_price = $min_price_raw * $Product_data['unitSale']->operator_value;
            }
        } else {
            $min_unit_price = $min_price_raw;
        }
        $item['min_price'] = $min_unit_price ?: 0;

        // Add warehouse stock quantity data
        $item['qte'] = 0;
        $item['qte_sale'] = 0;

        if ($warehouse_id) {
            $query = product_warehouse::where('warehouse_id', $warehouse_id)
                ->where('product_id', $id)
                ->where('deleted_at', '=', null);

            // Only filter by variant if variant_id is provided and not null
            if ($variant_id && $variant_id != 'null') {
                $query->where('product_variant_id', $variant_id);
            } else {
                $query->whereNull('product_variant_id');
            }

            $product_warehouse = $query->first();

            if ($product_warehouse) {
                $item['qte'] = $product_warehouse->qte;

                // Calculate qte_sale based on sale unit if exists
                if ($Product_data['unitSale']) {
                    // '/' sale units are smaller than the base unit (g of kg),
                    // so stock in sale units is base × value — as in the price math above.
                    if ($Product_data['unitSale']->operator == '/') {
                        $item['qte_sale'] = $product_warehouse->qte * $Product_data['unitSale']->operator_value;
                    } else {
                        $item['qte_sale'] = $product_warehouse->qte / $Product_data['unitSale']->operator_value;
                    }
                } else {
                    $item['qte_sale'] = $product_warehouse->qte;
                }
            }
        }

        // Suggested Rack/Location (display-only hint)
        $item['warehouse_location'] = null;
        if ($warehouse_id) {
            $pwl = ProductWarehouseLocation::with('location')
                ->where('product_id', $id)
                ->where('warehouse_id', $warehouse_id)
                ->first();

            if ($pwl && $pwl->location) {
                $item['warehouse_location'] = [
                    'id' => $pwl->location->id,
                    'code' => $pwl->location->code,
                    'name' => $pwl->location->name,
                    'is_active' => (bool) $pwl->location->is_active,
                ];
            }
        }

        // Multi-Pack Selling: expose active packs when the feature is enabled —
        // for single products the flat list, for variant products the packs of
        // the requested variant. Empty otherwise, so non-pack flows are unchanged.
        $item['packs'] = [];
        $setting = Setting::whereNull('deleted_at')->first();
        if ((bool) ($setting->enable_multi_pack_selling ?? false)) {
            $packQuery = null;
            if ($Product_data['type'] == 'is_single') {
                $packQuery = ProductPack::where('product_id', $id)
                    ->whereNull('product_variant_id');
            } elseif ($Product_data['type'] == 'is_variant' && $variant_id && $variant_id != 'null') {
                $packQuery = ProductPack::where('product_id', $id)
                    ->where('product_variant_id', $variant_id);
            }
            if ($packQuery) {
                $packs = $packQuery
                    ->where('is_active', 1)
                    ->whereNull('deleted_at')
                    ->orderBy('is_default', 'desc')
                    ->orderBy('id')
                    ->get();
                foreach ($packs as $pack) {
                    $item['packs'][] = $pack->payload();
                }
            }
        }

        $data[] = $item;

        return response()->json($data[0]);
    }

    // --------------  Product Quantity Alerts ---------------\\

    public function Products_Alert(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Stock_Alerts', Product::class);

        $product_warehouse_data = product_warehouse::with('warehouse', 'product', 'productVariant')
            ->join('products', 'product_warehouse.product_id', '=', 'products.id')
            ->where('manage_stock', true)
            ->whereRaw('qte <= stock_alert')
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('warehouse'), function ($query) use ($request) {
                    return $query->where('warehouse_id', $request->warehouse);
                });
            })->where('product_warehouse.deleted_at', null)->get();

        $data = [];

        if ($product_warehouse_data->isNotEmpty()) {

            foreach ($product_warehouse_data as $product_warehouse) {
                if ($product_warehouse->qte <= $product_warehouse['product']->stock_alert) {
                    if ($product_warehouse->product_variant_id !== null) {
                        $item['code'] = $product_warehouse['productVariant']->code;
                        $item['name'] = '['.$product_warehouse['productVariant']->name.']'.$product_warehouse['product']->name;
                    } else {
                        $item['code'] = $product_warehouse['product']->code;
                        $item['name'] = $product_warehouse['product']->name;
                    }
                    $item['quantity'] = $product_warehouse->qte;
                    $item['warehouse'] = $product_warehouse['warehouse']->name;
                    $item['stock_alert'] = $product_warehouse['product']->stock_alert;
                    $data[] = $item;
                }
            }
        }

        // Whole-set stats for the report's summary cards (before pagination).
        $stats = [
            'total' => count($data),
            'out_of_stock' => count(array_filter($data, fn ($r) => (float) $r['quantity'] <= 0)),
            'critical' => count(array_filter($data, fn ($r) => (float) $r['quantity'] > 0
                && (float) $r['stock_alert'] > 0
                && (float) $r['quantity'] / (float) $r['stock_alert'] <= 0.34)),
            'warehouses' => count(array_unique(array_column($data, 'warehouse'))),
        ];

        $perPage = $request->limit; // How many items do you want to display.
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $collection = collect($data);
        // Get only the items you need using array_slice
        $data_collection = $collection->slice($offSet, $perPage)->values();

        $products = new LengthAwarePaginator($data_collection, count($data), $perPage, Paginator::resolveCurrentPage(), ['path' => Paginator::resolveCurrentPath()]);

        // get warehouses assigned to user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        return response()->json([
            'products' => $products,
            'warehouses' => $warehouses,
            'stats' => $stats,
        ]);
    }

    // -------------- get_products_materiels ------------------\\

    public function get_products_materiels(Request $request)
    {

        $products = Product::where('products.deleted_at', '=', null)
            ->where('products.type', 'is_single')
            ->where('products.is_active', 1)
            ->join('units', 'products.unit_sale_id', '=', 'units.id')
            ->select('products.id as product_id', 'products.name', 'products.cost', 'products.code', 'units.ShortName as unit_name')
            ->get();

        return response()->json($products);
    }
}
