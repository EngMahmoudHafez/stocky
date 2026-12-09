<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\product_warehouse;
use App\Models\ProductPack;
use App\Models\ProductVariant;
use App\Models\Setting;
use Illuminate\Http\Request;

/**
 * Verbatim copy of PosController::GetProductsByParametre as it was before the
 * phase-4 rewrite (one ProductVariant query + one lazy productVariant load per
 * stock row). Used only as the oracle for Phase4PosProductListTest: the new
 * implementation must return identical JSON for the same data.
 */
final class LegacyPosProductList
{
    public static function build(Request $request): array
    {
    $data = [];

    $product_warehouse_query = product_warehouse::where('warehouse_id', $request->warehouse_id)
        ->with('product', 'product.unitSale')
        ->where('deleted_at', '=', null)
        ->where(function ($query) use ($request) {
            return $query->whereHas('product', function ($q) {
                $q->where('not_selling', '=', 0);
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

                    } else {
                        return $query->where('manage_stock', true);
                    }
                });
        })

    // Filter
        ->where(function ($query) use ($request) {
            return $query->when($request->filled('category_id'), function ($query) use ($request) {
                return $query->whereHas('product', function ($q) use ($request) {
                    $q->where('category_id', '=', $request->category_id);
                });
            });
        })
        ->where(function ($query) use ($request) {
            return $query->when($request->filled('brand_id'), function ($query) use ($request) {
                return $query->whereHas('product', function ($q) use ($request) {
                    $q->where('brand_id', '=', $request->brand_id);
                });
            });
        })
        ->orderBy('product_id', 'desc');

    $totalRows = $product_warehouse_query->count();

    $product_warehouse_data = $product_warehouse_query->get();

    // Multi-Pack Selling: preload active packs (one query) when the feature
    // is enabled, keyed per (product, variant) — "productId:variantId" with 0
    // for the no-variant scope. Empty map otherwise, so POS is unchanged.
    $packsByKey = [];
    $mpSetting = Setting::whereNull('deleted_at')->first();
    if ((bool) ($mpSetting->enable_multi_pack_selling ?? false)) {
        $productIds = $product_warehouse_data->pluck('product_id')->unique()->values()->all();
        if (! empty($productIds)) {
            $packRows = ProductPack::whereIn('product_id', $productIds)
                ->where('is_active', 1)
                ->whereNull('deleted_at')
                ->orderBy('is_default', 'desc')
                ->orderBy('id')
                ->get();
            foreach ($packRows as $pr) {
                $packsByKey[$pr->product_id.':'.($pr->product_variant_id ?? 0)][] = [
                    'id' => $pr->id,
                    'name' => $pr->name,
                    'barcode' => $pr->barcode, // added with pack barcodes (2026-12)
                    'multiplier' => (float) $pr->multiplier,
                    'price' => (float) $pr->price,
                    'is_default' => (bool) $pr->is_default,
                ];
            }
        }
    }

    foreach ($product_warehouse_data as $product_warehouse) {
        if ($product_warehouse->product_variant_id) {
            $productsVariants = ProductVariant::where('product_id', $product_warehouse->product_id)
                ->where('id', $product_warehouse->product_variant_id)
                ->where('deleted_at', null)
                ->first();

            $item['product_variant_id'] = $product_warehouse->product_variant_id;
            $item['Variant'] = '['.$productsVariants->name.']'.$product_warehouse['product']->name;
            $item['name'] = '['.$productsVariants->name.']'.$product_warehouse['product']->name;

            $item['code'] = $productsVariants->code;
            $item['barcode'] = $productsVariants->code;

            $product_price = $product_warehouse['productVariant']->price;

        } else {
            $item['product_variant_id'] = null;
            $item['Variant'] = null;
            $item['code'] = $product_warehouse['product']->code;
            $item['name'] = $product_warehouse['product']->name;
            $item['barcode'] = $product_warehouse['product']->code;

            $product_price = $product_warehouse['product']->price;

        }
        $item['id'] = $product_warehouse->product_id;
        $firstimage = explode(',', (string) $product_warehouse['product']->image);
        $item['image'] = $firstimage[0];
        // Variant rows show their own uploaded image; the parent product's
        // image stays as the fallback when the variant has none.
        if ($product_warehouse->product_variant_id
            && ! empty($productsVariants)
            && $productsVariants->image
            && $productsVariants->image !== 'no-image.png') {
            $item['image'] = $productsVariants->image;
        }

        // Common product flags & meta
        $item['product_type'] = $product_warehouse['product']->type;
        $item['is_imei'] = $product_warehouse['product']->is_imei;
        $item['is_batch_tracked'] = (bool) ($product_warehouse['product']->is_batch_tracked ?? false);
        $item['not_selling'] = $product_warehouse['product']->not_selling;
        $item['hide_from_online_store'] = $product_warehouse['product']->hide_from_online_store ?? 0;

        // Multi-Pack Selling: each POS tile carries the packs of its own
        // (product, variant) scope.
        $item['packs'] = $packsByKey[$product_warehouse->product_id.':'.($item['product_variant_id'] ?? 0)] ?? [];

        // Persist tax/discount metadata so the POS can work without per‑click calls
        $item['tax_method'] = $product_warehouse['product']->tax_method;
        $item['tax_percent'] = $product_warehouse['product']->TaxNet;
        $item['discount_method'] = $product_warehouse['product']->discount_method;
        // Legacy camel-cased name used in some existing JS
        $item['discount_Method'] = $product_warehouse['product']->discount_method;
        $item['discount'] = $product_warehouse['product']->discount;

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

        $item['unitSale'] = $product_warehouse['product']['unitSale'] ? $product_warehouse['product']['unitSale']->ShortName : '';
        $item['sale_unit_id'] = $product_warehouse['product']['unitSale'] ? $product_warehouse['product']['unitSale']->id : null;
        $item['qte'] = $product_warehouse['product']->type != 'is_service' ? $product_warehouse->qte : '---';

        // Base (retail) price per sale unit and original/base price (fix_price)
        $item['Unit_price'] = $price;
        $item['fix_price'] = $product_price;

        // --- Compute wholesale price per sale unit (min_price is returned raw from DB) ---
        // For variant products, prefer variant-level wholesale/min prices when available.
        $baseWholesale = null;
        $baseMinPrice = null;

        if ($product_warehouse->product_variant_id && isset($productsVariants)) {
            // Variant wholesale column is `wholesale` (NOT wholesale_price)
            if (isset($productsVariants->wholesale) && $productsVariants->wholesale > 0) {
                $baseWholesale = $productsVariants->wholesale;
            }
            if (isset($productsVariants->min_price) && $productsVariants->min_price > 0) {
                $baseMinPrice = $productsVariants->min_price;
            }
        }

        // Fallbacks for non-variant products or when variant values are empty/zero
        if ($baseWholesale === null || $baseWholesale <= 0) {
            if (isset($product_warehouse['product']->wholesale_price) && $product_warehouse['product']->wholesale_price > 0) {
                $baseWholesale = $product_warehouse['product']->wholesale_price;
            } else {
                // If no explicit wholesale is configured, use the regular product price
                $baseWholesale = $product_price;
            }
        }

        if ($baseMinPrice === null || $baseMinPrice <= 0) {
            $baseMinPrice = $product_warehouse['product']->min_price ?? 0;
        }

        $wholesale_product_price = $baseWholesale;

        if ($product_warehouse['product']['unitSale']) {
            if ($product_warehouse['product']['unitSale']->operator == '/') {
                $wholesale_unit_price = $wholesale_product_price / $product_warehouse['product']['unitSale']->operator_value;
            } else {
                $wholesale_unit_price = $wholesale_product_price * $product_warehouse['product']['unitSale']->operator_value;
            }
        } else {
            $wholesale_unit_price = $wholesale_product_price;
        }

        // ---------------- Discount for base (retail) price ----------------
        if ($product_warehouse['product']->discount !== 0.0) {
            // percent %
            if ($product_warehouse['product']->discount_method == '1') {
                $discount_price = $price * $product_warehouse['product']->discount / 100;
                $price_discounted = $price - $discount_price;
            } else {
                // fixed
                $discount_price = $product_warehouse['product']->discount;
                $price_discounted = $price - $product_warehouse['product']->discount;
            }
        } else {
            $discount_price = 0;
            $price_discounted = $price;
        }

        // Expose effective discount amount and meta so frontend can work without extra calls
        $item['DiscountNet'] = $discount_price;

        // ---------------- Tax & Net/Total price (base / retail) ----------------
        if ($product_warehouse['product']->TaxNet !== 0.0) {
            // Exclusive
            if ($product_warehouse['product']->tax_method == '1') {
                $tax_price = $price_discounted * $product_warehouse['product']->TaxNet / 100;
                $item['Net_price'] = $price_discounted;
                $item['tax_price'] = $tax_price;
                $item['Total_price'] = $price_discounted + $tax_price;

                // Inclusive
            } else {
                $tax_price = $price_discounted * $product_warehouse['product']->TaxNet / 100;
                $item['Total_price'] = $price_discounted;
                $item['Net_price'] = $price_discounted - $tax_price;
                $item['tax_price'] = $tax_price;
            }
        } else {
            $tax_price = 0;
            $item['Net_price'] = $price_discounted;
            $item['Total_price'] = $price_discounted;
            $item['tax_price'] = 0;
        }

        // ---------------- Wholesale discount/tax/net ----------------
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
        // Return raw min price from DB without discount/tax/unit conversion
        $item['min_price'] = $baseMinPrice;
        $item['tier_prices'] = []; // added with price levels (2026-12); no level prices in this fixture

        $data[] = $item;
    }

        return [
            'products' => $data,
            'totalRows' => $totalRows,
        ];
    }
}
