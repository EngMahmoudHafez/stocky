<?php

namespace App\Http\Controllers\Reports;

use Illuminate\Support\Facades\Schema;
use App\Models\Account;
use App\Models\Adjustment;
use App\Models\AdjustmentDetail;
use App\Models\Attendance;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Client;
use App\Models\Company;
use App\Models\Deposit;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\PaymentMethod;
use App\Models\PaymentOpeningBalance;
use App\Models\PaymentPurchase;
use App\Models\PaymentPurchaseReturns;
use App\Models\PaymentSale;
use App\Models\PaymentSaleReturns;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductWarehouseLocation;
use App\Models\WarehouseLocation;
use App\Models\ProductVariant;
use App\Models\Provider;
use App\Models\ProviderPaymentOpeningBalance;
use App\Models\Purchase;
use App\Models\PurchaseDetail;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnDetails;
use App\Models\Quotation;
use App\Models\QuotationDetail;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleReturn;
use App\Models\SaleReturnDetails;
use App\Models\ServiceJobPayment;
use App\Models\Setting;
use App\Models\Transfer;
use App\Models\TransferDetail;
use App\Models\Unit;
use App\Models\User;
use App\Models\ProductBatch;
use App\Models\UserWarehouse;
use App\Models\Warehouse;
use App\Models\Staff;
use App\Http\Controllers\Reports\Concerns\SortsReportRows;
use App\Traits\CalculatesCogsAndAverageCost;
use App\utils\helpers;
use ArPHP\I18N\Arabic;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\BaseController;

/**
 * Product reports: per-product documents (sales, quotations, purchases, returns,
 * transfers, adjustments), product report, product sales / purchases details, average cost.
 *
 * Moved verbatim from ReportController, which keeps thin delegating actions so
 * the routes and their names stay unchanged.
 */
class ProductReportController extends BaseController
{
    use SortsReportRows;

    // -------------------- Get Sales By product -------------\\

    public function get_sales_by_product(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'stock_report', Product::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Keep request filter but ensure it's allowed (optional, if your UI sends warehouse_id)
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null; // ignore invalid warehouse filter (prevents data leak)
        }

        $sale_details_data = SaleDetail::with('product', 'sale', 'sale.client', 'sale.warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    $query->whereHas('sale', function ($q) {
                        $q->where('user_id', Auth::id());
                    });
                }
            })
            // ✅ warehouse restriction via related sale.warehouse_id
            ->where(function ($query) use ($is_all_warehouses, $allowedWarehouseIds, $warehouse_id) {
                if (! $is_all_warehouses) {
                    $query->whereHas('sale', function ($q) use ($allowedWarehouseIds) {
                        $q->whereIn('warehouse_id', $allowedWarehouseIds);
                    });
                }
                if ($warehouse_id) {
                    $query->whereHas('sale', function ($q) use ($warehouse_id) {
                        $q->where('warehouse_id', $warehouse_id);
                    });
                }
            })
            ->where('product_id', $request->id)
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('sale.client', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('sale.warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('sale', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('product', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $sale_details_data->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $sale_details = $sale_details_data->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        $data = [];
        foreach ($sale_details as $detail) {

            // check if detail has sale_unit_id Or Null
            if ($detail->sale_unit_id !== null) {
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
            } else {
                $product_unit_sale_id = Product::with('unitSale')
                    ->where('id', $detail->product_id)
                    ->first();

                if ($product_unit_sale_id['unitSale']) {
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }
                $unit = null;
            }

            if ($detail->product_variant_id) {
                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $product_name = '[' . $productsVariants->name . ']' . $detail['product']['name'];
            } else {
                $product_name = $detail['product']['name'];
            }

            $item['date'] = $detail->date;
            $item['Ref'] = $detail['sale']->Ref;
            $item['sale_id'] = $detail['sale']->id;
            $item['client_name'] = $detail['sale']['client']->name;
            $item['unit_sale'] = $unit ? $unit->ShortName : '';
            $item['warehouse_name'] = $detail['sale']['warehouse']->name;
            $item['quantity'] = $detail->quantity . ' ' . $item['unit_sale'];
            $item['total'] = $detail->total;
            $item['product_name'] = $product_name;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'sales' => $data,
        ]);
    }

    // -------------------- Get quotations By product -------------\\

    public function get_quotations_by_product(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'stock_report', Product::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Optional filter (if UI sends it) + validate it
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        $quotation_details_data = QuotationDetail::with('product', 'quotation', 'quotation.client', 'quotation.warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    $query->whereHas('quotation', function ($q) {
                        $q->where('user_id', Auth::id());
                    });
                }
            })
            // ✅ warehouse restriction via related quotation.warehouse_id
            ->where(function ($query) use ($is_all_warehouses, $allowedWarehouseIds, $warehouse_id) {
                if (! $is_all_warehouses) {
                    $query->whereHas('quotation', function ($q) use ($allowedWarehouseIds) {
                        $q->whereIn('warehouse_id', $allowedWarehouseIds);
                    });
                }
                if ($warehouse_id) {
                    $query->whereHas('quotation', function ($q) use ($warehouse_id) {
                        $q->where('warehouse_id', $warehouse_id);
                    });
                }
            })
            ->where('product_id', $request->id)
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('quotation.client', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('quotation.warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('quotation', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('product', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $quotation_details_data->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $quotation_details = $quotation_details_data->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        $data = [];
        foreach ($quotation_details as $detail) {

            // check if detail has sale_unit_id Or Null
            if ($detail->sale_unit_id !== null) {
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
            } else {
                $product_unit_sale_id = Product::with('unitSale')
                    ->where('id', $detail->product_id)
                    ->first();
                if ($product_unit_sale_id['unitSale']) {
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }
                $unit = null;
            }

            if ($detail->product_variant_id) {
                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $product_name = '[' . $productsVariants->name . ']' . $detail['product']['name'];
            } else {
                $product_name = $detail['product']['name'];
            }

            $item['date'] = $detail['quotation']->date;
            $item['Ref'] = $detail['quotation']->Ref;
            $item['quotation_id'] = $detail['quotation']->id;
            $item['client_name'] = $detail['quotation']['client']->name;
            $item['warehouse_name'] = $detail['quotation']['warehouse']->name;
            $item['unit_sale'] = $unit ? $unit->ShortName : '';
            $item['quantity'] = $detail->quantity . ' ' . $item['unit_sale'];
            $item['total'] = $detail->total;
            $item['product_name'] = $product_name;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'quotations' => $data,
        ]);
    }

    // -------------------- Get purchases By product -------------\\

 
    public function get_purchases_by_product(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'stock_report', Product::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Optional filter (if UI sends it) + validate it
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        $purchase_details_data = PurchaseDetail::with('product', 'purchase', 'purchase.provider', 'purchase.warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    $query->whereHas('purchase', function ($q) {
                        $q->where('user_id', Auth::id());
                    });
                }
            })
            // ✅ warehouse restriction via related purchase.warehouse_id
            ->where(function ($query) use ($is_all_warehouses, $allowedWarehouseIds, $warehouse_id) {
                if (! $is_all_warehouses) {
                    $query->whereHas('purchase', function ($q) use ($allowedWarehouseIds) {
                        $q->whereIn('warehouse_id', $allowedWarehouseIds);
                    });
                }
                if ($warehouse_id) {
                    $query->whereHas('purchase', function ($q) use ($warehouse_id) {
                        $q->where('warehouse_id', $warehouse_id);
                    });
                }
            })
            ->where('product_id', $request->id)
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('purchase.provider', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('purchase.warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('purchase', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('product', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $purchase_details_data->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $purchase_details = $purchase_details_data->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        $data = [];
        foreach ($purchase_details as $detail) {

            // -------check if detail has purchase_unit_id Or Null
            if ($detail->purchase_unit_id !== null) {
                $unit = Unit::where('id', $detail->purchase_unit_id)->first();
            } else {
                $product_unit_purchase_id = Product::with('unitPurchase')
                    ->where('id', $detail->product_id)
                    ->first();
                $unit = Unit::where('id', $product_unit_purchase_id['unitPurchase']->id)->first();
            }

            if ($detail->product_variant_id) {
                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $product_name = '[' . $productsVariants->name . ']' . $detail['product']['name'];
            } else {
                $product_name = $detail['product']['name'];
            }

            $item['date'] = $detail['purchase']->date;
            $item['Ref'] = $detail['purchase']->Ref;
            $item['purchase_id'] = $detail['purchase']->id;
            $item['provider_name'] = $detail['purchase']['provider']->name;
            $item['warehouse_name'] = $detail['purchase']['warehouse']->name;
            $item['quantity'] = $detail->quantity . ' ' . $unit->ShortName;
            $item['total'] = $detail->total;
            $item['product_name'] = $product_name;
            $item['unit_purchase'] = $unit->ShortName;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'purchases' => $data,
        ]);
    }

    // -------------------- Get purchases return By product -------------\\

    public function get_purchase_return_by_product(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'stock_report', Product::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Optional filter (if UI sends it) + validate it
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        $purchase_return_details_data = PurchaseReturnDetails::with(
                'product',
                'PurchaseReturn',
                'PurchaseReturn.provider',
                'PurchaseReturn.warehouse'
            )
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    $query->whereHas('PurchaseReturn', function ($q) {
                        $q->where('user_id', Auth::id());
                    });
                }
            })
            // ✅ warehouse restriction via related PurchaseReturn.warehouse_id
            ->where(function ($query) use ($is_all_warehouses, $allowedWarehouseIds, $warehouse_id) {
                if (! $is_all_warehouses) {
                    $query->whereHas('PurchaseReturn', function ($q) use ($allowedWarehouseIds) {
                        $q->whereIn('warehouse_id', $allowedWarehouseIds);
                    });
                }
                if ($warehouse_id) {
                    $query->whereHas('PurchaseReturn', function ($q) use ($warehouse_id) {
                        $q->where('warehouse_id', $warehouse_id);
                    });
                }
            })
            ->where('quantity', '>', 0)
            ->where('product_id', $request->id)
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('PurchaseReturn.provider', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('PurchaseReturn.warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('PurchaseReturn', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('product', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $purchase_return_details_data->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $purchase_return_details = $purchase_return_details_data->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        $data = [];
        foreach ($purchase_return_details as $detail) {

            // -------check if detail has purchase_unit_id Or Null
            if ($detail->purchase_unit_id !== null) {
                $unit = Unit::where('id', $detail->purchase_unit_id)->first();
            } else {
                $product_unit_purchase_id = Product::with('unitPurchase')
                    ->where('id', $detail->product_id)
                    ->first();
                $unit = Unit::where('id', $product_unit_purchase_id['unitPurchase']->id)->first();
            }

            if ($detail->product_variant_id) {
                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $product_name = '[' . $productsVariants->name . ']' . $detail['product']['name'];
            } else {
                $product_name = $detail['product']['name'];
            }

            $item['date'] = $detail['PurchaseReturn']->date;
            $item['Ref'] = $detail['PurchaseReturn']->Ref;
            $item['return_purchase_id'] = $detail['PurchaseReturn']->id;
            $item['provider_name'] = $detail['PurchaseReturn']['provider']->name;
            $item['warehouse_name'] = $detail['PurchaseReturn']['warehouse']->name;
            $item['quantity'] = $detail->quantity . ' ' . $unit->ShortName;
            $item['total'] = $detail->total;
            $item['product_name'] = $product_name;
            $item['unit_purchase'] = $unit->ShortName;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'purchases_return' => $data,
        ]);
    }

    // -------------------- Get sales return By product -------------\\


    public function get_sales_return_by_product(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'stock_report', Product::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Optional filter (if UI sends it) + validate it
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        $Sale_Return_details_data = SaleReturnDetails::with(
                'product',
                'SaleReturn',
                'SaleReturn.client',
                'SaleReturn.warehouse'
            )
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    $query->whereHas('SaleReturn', function ($q) {
                        $q->where('user_id', Auth::id());
                    });
                }
            })
            // ✅ warehouse restriction via related SaleReturn.warehouse_id
            ->where(function ($query) use ($is_all_warehouses, $allowedWarehouseIds, $warehouse_id) {
                if (! $is_all_warehouses) {
                    $query->whereHas('SaleReturn', function ($q) use ($allowedWarehouseIds) {
                        $q->whereIn('warehouse_id', $allowedWarehouseIds);
                    });
                }
                if ($warehouse_id) {
                    $query->whereHas('SaleReturn', function ($q) use ($warehouse_id) {
                        $q->where('warehouse_id', $warehouse_id);
                    });
                }
            })
            ->where('quantity', '>', 0)
            ->where('product_id', $request->id)
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('SaleReturn.client', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('SaleReturn.warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('SaleReturn', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('product', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $Sale_Return_details_data->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $Sale_Return_details = $Sale_Return_details_data->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        $data = [];
        foreach ($Sale_Return_details as $detail) {

            // check if detail has sale_unit_id Or Null
            if ($detail->sale_unit_id !== null) {
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
            } else {
                $product_unit_sale_id = Product::with('unitSale')
                    ->where('id', $detail->product_id)
                    ->first();

                if ($product_unit_sale_id['unitSale']) {
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }
                $unit = null;
            }

            if ($detail->product_variant_id) {
                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $product_name = '[' . $productsVariants->name . ']' . $detail['product']['name'];
            } else {
                $product_name = $detail['product']['name'];
            }

            $item['date'] = $detail['SaleReturn']->date;
            $item['Ref'] = $detail['SaleReturn']->Ref;
            $item['return_sale_id'] = $detail['SaleReturn']->id;
            $item['client_name'] = $detail['SaleReturn']['client']->name;
            $item['warehouse_name'] = $detail['SaleReturn']['warehouse']->name;
            $item['unit_sale'] = $unit ? $unit->ShortName : '';
            $item['quantity'] = $detail->quantity . ' ' . $item['unit_sale'];
            $item['total'] = $detail->total;
            $item['product_name'] = $product_name;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'sales_return' => $data,
        ]);
    }

    // -------------------- Get transfers By product -------------\\


    public function get_transfer_by_product(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'stock_report', Product::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         * For transfers: user can see transfers where (from_warehouse_id OR to_warehouse_id) is in allowed warehouses
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Optional filter (if UI sends it) + validate it
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        $transfer_details_data = TransferDetail::with('product', 'transfer', 'transfer.from_warehouse', 'transfer.to_warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    $query->whereHas('transfer', function ($q) {
                        $q->where('user_id', Auth::id());
                    });
                }
            })
            // ✅ warehouse restriction via related transfer from/to warehouse
            ->where(function ($query) use ($is_all_warehouses, $allowedWarehouseIds, $warehouse_id) {
                if (! $is_all_warehouses) {
                    $query->whereHas('transfer', function ($q) use ($allowedWarehouseIds) {
                        $q->where(function ($qq) use ($allowedWarehouseIds) {
                            $qq->whereIn('from_warehouse_id', $allowedWarehouseIds)
                            ->orWhereIn('to_warehouse_id', $allowedWarehouseIds);
                        });
                    });
                }

                if ($warehouse_id) {
                    $query->whereHas('transfer', function ($q) use ($warehouse_id) {
                        $q->where(function ($qq) use ($warehouse_id) {
                            $qq->where('from_warehouse_id', $warehouse_id)
                            ->orWhere('to_warehouse_id', $warehouse_id);
                        });
                    });
                }
            })
            ->where('product_id', $request->id)
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('transfer.from_warehouse', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('transfer.to_warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('transfer', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('product', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $transfer_details_data->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $transfer_details = $transfer_details_data->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        $data = [];
        foreach ($transfer_details as $detail) {

            if ($detail->product_variant_id) {
                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)
                    ->first();

                $product_name = '[' . $productsVariants->name . ']' . $detail['product']['name'];
            } else {
                $product_name = $detail['product']['name'];
            }

            $item['date'] = $detail['transfer']->date;
            $item['Ref'] = $detail['transfer']->Ref;
            $item['from_warehouse'] = $detail['transfer']['from_warehouse']->name;
            $item['to_warehouse'] = $detail['transfer']['to_warehouse']->name;
            $item['product_name'] = $product_name;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'transfers' => $data,
        ]);
    }

    // -------------------- Get adjustments By product -------------\\

    public function get_adjustment_by_product(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'stock_report', Product::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Optional filter (if UI sends it) + validate it
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        $adjustment_details_data = AdjustmentDetail::with('product', 'adjustment', 'adjustment.warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    $query->whereHas('adjustment', function ($q) {
                        $q->where('user_id', Auth::id());
                    });
                }
            })
            // ✅ warehouse restriction via related adjustment.warehouse_id
            ->where(function ($query) use ($is_all_warehouses, $allowedWarehouseIds, $warehouse_id) {
                if (! $is_all_warehouses) {
                    $query->whereHas('adjustment', function ($q) use ($allowedWarehouseIds) {
                        $q->whereIn('warehouse_id', $allowedWarehouseIds);
                    });
                }
                if ($warehouse_id) {
                    $query->whereHas('adjustment', function ($q) use ($warehouse_id) {
                        $q->where('warehouse_id', $warehouse_id);
                    });
                }
            })
            ->where('product_id', $request->id)
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('adjustment.warehouse', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('adjustment', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('product', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $adjustment_details_data->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $adjustment_details = $adjustment_details_data->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        $data = [];
        foreach ($adjustment_details as $detail) {

            if ($detail->product_variant_id) {
                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)
                    ->first();

                $product_name = '[' . $productsVariants->name . ']' . $detail['product']['name'];
            } else {
                $product_name = $detail['product']['name'];
            }

            $item['date'] = $detail['adjustment']->date;
            $item['Ref'] = $detail['adjustment']->Ref;
            $item['warehouse_name'] = $detail['adjustment']['warehouse']->name;
            $item['product_name'] = $product_name;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'adjustments' => $data,
        ]);
    }

    // -------------------- product_report -------------\\

    public function product_report(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'product_report', Product::class);

        $Role = Auth::user()->roles()->first();
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        // Default range: last 30 days (a null whereBetween matched nothing).
        $today = Carbon::today();
        $from = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : $today->copy()->subDays(29)->toDateString();
        $to = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : $today->toDateString();
        if ($from > $to) {
            $from = $to;
        }

        // get warehouses assigned to user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
            $array_warehouses_id = Warehouse::where('deleted_at', '=', null)->pluck('id')->toArray();
        } else {
            $array_warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $array_warehouses_id)->get(['id', 'name']);
        }

        $products_data = Product::where('deleted_at', '=', null)->select('id', 'name', 'code', 'is_variant', 'unit_id', 'type')
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('name', 'LIKE', "%{$request->search}%")
                        ->orWhere('code', 'LIKE', "%{$request->search}%");
                });
            });

        $totalRows = $products_data->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $products = $products_data->offset($offSet)
            ->limit($perPage)
            ->get();

        $product_details = [];
        $total_sales = 0;
        foreach ($products as $product) {

            if ($product->type != 'is_service') {
                $nestedData['id'] = $product->id;
                $nestedData['name'] = $product->name;
                $nestedData['code'] = $product->code;

                $nestedData['sold_amount'] = SaleDetail::with('sale')->where('product_id', $product->id)
                    ->where(function ($query) use ($view_records) {
                        if (! $view_records) {
                            return $query->whereHas('sale', function ($q) {
                                $q->where('user_id', '=', Auth::user()->id);
                            });

                        }
                    })
                    ->where(function ($query) use ($request, $array_warehouses_id) {
                        if ($request->warehouse_id) {
                            return $query->whereHas('sale', function ($q) use ($request) {
                                $q->where('warehouse_id', $request->warehouse_id);
                            });
                        } else {
                            return $query->whereHas('sale', function ($q) use ($array_warehouses_id) {
                                $q->whereIn('warehouse_id', $array_warehouses_id);
                            });

                        }
                    })
                    ->whereBetween('date', [$from, $to])
                    ->sum('total');

                $lims_product_sale_data = SaleDetail::select('sale_unit_id', 'quantity')->with('sale')->where('product_id', $product->id)
                    ->where(function ($query) use ($view_records) {
                        if (! $view_records) {
                            return $query->whereHas('sale', function ($q) {
                                $q->where('user_id', '=', Auth::user()->id);
                            });

                        }
                    })
                    ->where(function ($query) use ($request, $array_warehouses_id) {
                        if ($request->warehouse_id) {
                            return $query->whereHas('sale', function ($q) use ($request) {
                                $q->where('warehouse_id', $request->warehouse_id);
                            });
                        } else {
                            return $query->whereHas('sale', function ($q) use ($array_warehouses_id) {
                                $q->whereIn('warehouse_id', $array_warehouses_id);
                            });

                        }
                    })
                    ->whereBetween('date', [$from, $to])
                    ->get();

                $sold_qty = 0;
                if (count($lims_product_sale_data)) {
                    foreach ($lims_product_sale_data as $product_sale) {
                        $unit = Unit::find($product_sale->sale_unit_id);

                        // Lines without a sale unit (POS/imports, deleted units)
                        // count as base quantity instead of crashing.
                        if (! $unit) {
                            $sold_qty += $product_sale->quantity;
                        } elseif ($unit->operator == '*') {
                            $sold_qty += $product_sale->quantity * $unit->operator_value;
                        } elseif ($unit->operator == '/') {
                            $sold_qty += $product_sale->quantity / $unit->operator_value;
                        }

                    }
                }

                $unit_shortname = Unit::where('id', $product->unit_id)->first();

                $nestedData['sold_qty'] = $sold_qty.' '.($unit_shortname->ShortName ?? '');

                $product_details[] = $nestedData;

            } else {

                $nestedData['id'] = $product->id;
                $nestedData['name'] = $product->name;
                $nestedData['code'] = $product->code;

                $nestedData['sold_amount'] = SaleDetail::with('sale')->where('product_id', $product->id)
                    ->where(function ($query) use ($view_records) {
                        if (! $view_records) {
                            return $query->whereHas('sale', function ($q) {
                                $q->where('user_id', '=', Auth::user()->id);
                            });

                        }
                    })
                    ->where(function ($query) use ($request, $array_warehouses_id) {
                        if ($request->warehouse_id) {
                            return $query->whereHas('sale', function ($q) use ($request) {
                                $q->where('warehouse_id', $request->warehouse_id);
                            });
                        } else {
                            return $query->whereHas('sale', function ($q) use ($array_warehouses_id) {
                                $q->whereIn('warehouse_id', $array_warehouses_id);
                            });

                        }
                    })
                    ->whereBetween('date', [$from, $to])
                    ->sum('total');

                $sold_qty = SaleDetail::select('sale_unit_id', 'quantity')->with('sale')->where('product_id', $product->id)
                    ->where(function ($query) use ($view_records) {
                        if (! $view_records) {
                            return $query->whereHas('sale', function ($q) {
                                $q->where('user_id', '=', Auth::user()->id);
                            });

                        }
                    })
                    ->where(function ($query) use ($request, $array_warehouses_id) {
                        if ($request->warehouse_id) {
                            return $query->whereHas('sale', function ($q) use ($request) {
                                $q->where('warehouse_id', $request->warehouse_id);
                            });
                        } else {
                            return $query->whereHas('sale', function ($q) use ($array_warehouses_id) {
                                $q->whereIn('warehouse_id', $array_warehouses_id);
                            });

                        }
                    })
                    ->whereBetween('date', [$from, $to])
                    ->sum('quantity');

                $nestedData['sold_qty'] = $sold_qty;

                $product_details[] = $nestedData;
            }
        }

        // ---- Whole-set stats + top-10 chart (cheap aggregates over the range).
        $agg = DB::table('sale_details as sd')
            ->join('sales as s', 's.id', '=', 'sd.sale_id')
            ->whereNull('s.deleted_at')
            ->whereBetween('sd.date', [$from, $to])
            ->when($request->warehouse_id, fn ($q) => $q->where('s.warehouse_id', $request->warehouse_id))
            ->when(! $request->warehouse_id, fn ($q) => $q->whereIn('s.warehouse_id', $array_warehouses_id))
            ->when(! $view_records, fn ($q) => $q->where('s.user_id', Auth::id()));

        $tot = (clone $agg)
            ->selectRaw('COUNT(DISTINCT sd.product_id) as sold_products, COALESCE(SUM(sd.quantity),0) as qty, COALESCE(SUM(sd.total),0) as revenue')
            ->first();
        $stats = [
            'products' => (int) $totalRows,
            'sold_products' => (int) ($tot->sold_products ?? 0),
            'qty' => round((float) ($tot->qty ?? 0), 2),
            'revenue' => round((float) ($tot->revenue ?? 0), 2),
        ];

        $chart = (clone $agg)
            ->join('products as p', 'p.id', '=', 'sd.product_id')
            ->groupBy('p.id', 'p.name')
            ->orderByDesc(DB::raw('SUM(sd.total)'))
            ->limit(10)
            ->selectRaw('p.name as name, COALESCE(SUM(sd.total),0) as amount, COALESCE(SUM(sd.quantity),0) as qty')
            ->get();

        return response()->json([
            'products' => $product_details,
            'stats' => $stats,
            'chart' => $chart,
            'totalRows' => $totalRows,
            'warehouses' => $warehouses,
        ]);

    }

    // -------------------- sale product details -------------\\

    public function sale_products_details(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'product_report', Product::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Optional UI filter + validate it
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        $sale_details_data = SaleDetail::with('product', 'sale', 'sale.client', 'sale.warehouse', 'sale.user')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->whereHas('sale', function ($q) {
                        $q->where('user_id', '=', Auth::id());
                    });
                }
            })
            // ✅ warehouse restriction via related sale.warehouse_id
            ->where(function ($query) use ($is_all_warehouses, $allowedWarehouseIds) {
                if (! $is_all_warehouses) {
                    $query->whereHas('sale', function ($q) use ($allowedWarehouseIds) {
                        $q->whereIn('warehouse_id', $allowedWarehouseIds);
                    });
                }
            })
            ->whereBetween('date', [$request->from, $request->to])
            ->where('product_id', $request->id)

            // Filters
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('Ref'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('sale', function ($q) use ($request) {
                            $q->where('Ref', 'LIKE', "{$request->Ref}");
                        });
                    });
                });
            })

            ->where(function ($query) use ($request) {
                return $query->when($request->filled('client_id'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('sale.client', function ($q) use ($request) {
                            $q->where('client_id', $request->client_id);
                        });
                    });
                });
            })

            ->where(function ($query) use ($warehouse_id) {
                // ✅ keep existing UI warehouse filter but validated
                return $query->when($warehouse_id, function ($query) use ($warehouse_id) {
                    return $query->where(function ($query) use ($warehouse_id) {
                        return $query->whereHas('sale', function ($q) use ($warehouse_id) {
                            $q->where('warehouse_id', $warehouse_id);
                        });
                    });
                });
            })

            ->where(function ($query) use ($request) {
                return $query->when($request->filled('user_id'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('sale.user', function ($q) use ($request) {
                            $q->where('user_id', $request->user_id);
                        });
                    });
                });
            })

            // search
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('sale.client', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('sale.warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('sale', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('product', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $sale_details_data->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $sale_details = $sale_details_data->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        $data = [];
        foreach ($sale_details as $detail) {

            // check if detail has sale_unit_id Or Null
            if ($detail->sale_unit_id !== null) {
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
            } else {
                $product_unit_sale_id = Product::with('unitSale')
                    ->where('id', $detail->product_id)
                    ->first();

                if ($product_unit_sale_id['unitSale']) {
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }
                $unit = null;
            }

            if ($detail->product_variant_id) {
                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $product_name = '[' . $productsVariants->name . ']' . $detail['product']['name'];
            } else {
                $product_name = $detail['product']['name'];
            }

            $item['date'] = $detail->date;
            $item['Ref'] = $detail['sale']->Ref;
            $item['created_by'] = $detail['sale']['user']->username;
            $item['sale_id'] = $detail['sale']->id;
            $item['client_name'] = $detail['sale']['client']->name;
            $item['warehouse_name'] = $detail['sale']['warehouse']->name;
            $item['unit_sale'] = $unit ? $unit->ShortName : '';
            $item['quantity'] = $detail->quantity . ' ' . $item['unit_sale'];
            $item['total'] = $detail->total;
            $item['product_name'] = $product_name;

            $data[] = $item;
        }

        $customers = client::where('deleted_at', '=', null)->get(['id', 'name']);
        $users = User::get(['id', 'username']);

        // get warehouses assigned to user (your existing logic unchanged)
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        return response()->json([
            'totalRows' => $totalRows,
            'sales' => $data,
            'customers' => $customers,
            'warehouses' => $warehouses,
            'users' => $users,
        ]);
    }

    // -------------------- product_sales_report  -------------\\

    public function product_sales_report(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'product_sales_report', Sale::class);

        // Normalize date filter to Y-m-d (avoid timezone/invalid input issues)
        $today = Carbon::today();
        $from = $request->filled('from')
            ? Carbon::parse($request->from)->toDateString()
            : $today->copy()->subDays(29)->toDateString();
        $to = $request->filled('to')
            ? Carbon::parse($request->to)->toDateString()
            : $today->toDateString();
        if ($from > $to) {
            $from = $to;
        }

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Optional filter (if UI sends it) + validate it
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        // How many items do you want to display.
        $perPage = $request->limit;

        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;
        $helpers = new helpers;

        // Ref / client_name / warehouse_name / product_name come from relations,
        // so they are not real `sale_details` columns (date/quantity/total are).
        // Order the SQL query by a real column and sort derived fields afterwards.
        $realCols = ['id', 'date', 'quantity', 'total', 'price', 'sale_id', 'product_id', 'sale_unit_id', 'created_at'];
        $sqlOrder = in_array($order, $realCols, true) ? $order : 'id';

        // Filter fields With Params to retrieve
        $param = [
            0 => '=',
            1 => '=',
        ];
        $columns = [
            0 => 'client_id',
            1 => 'warehouse_id',
        ];
        $data = [];

        $sale_details_data = SaleDetail::with('product', 'variant', 'sale', 'sale.client', 'sale.warehouse')
            ->where(function ($query) use ($view_records) {
                if (! $view_records) {
                    return $query->whereHas('sale', function ($q) {
                        $q->where('user_id', '=', Auth::id());
                    });
                }
            })
            // ✅ warehouse restriction via related sale.warehouse_id
            ->where(function ($query) use ($is_all_warehouses, $allowedWarehouseIds) {
                if (! $is_all_warehouses) {
                    $query->whereHas('sale', function ($q) use ($allowedWarehouseIds) {
                        $q->whereIn('warehouse_id', $allowedWarehouseIds);
                    });
                }
            })
            ->whereBetween('date', [$from, $to]);

        // Filter
        $sale_details_Filtred = $sale_details_data
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('client_id'), function ($query) use ($request) {
                    return $query->whereHas('sale.client', function ($q) use ($request) {
                        // kept your logic as-is
                        $q->where('client_id', '=', $request->client_id);
                    });
                });
            })
            ->where(function ($query) use ($warehouse_id) {
                // ✅ keep existing UI filter but now validated (and does nothing if not provided)
                return $query->when($warehouse_id, function ($query) use ($warehouse_id) {
                    return $query->whereHas('sale', function ($q) use ($warehouse_id) {
                        $q->where('warehouse_id', '=', $warehouse_id);
                    });
                });
            })

            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('sale.client', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('sale.warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('sale', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('product', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        \App\Services\CatalogAttributes::filterSales($sale_details_Filtred, \App\Services\CatalogAttributes::filters($request));
        $totalRows = $sale_details_Filtred->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $sale_details = $sale_details_Filtred
            ->offset($offSet)
            ->limit($perPage)
            ->orderBy($sqlOrder, $dir ?: 'desc')
            ->get();

        foreach ($sale_details as $detail) {

            // check if detail has sale_unit_id Or Null
            if ($detail->sale_unit_id !== null) {
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
            } else {
                $product_unit_sale_id = Product::with('unitSale')
                    ->where('id', $detail->product_id)
                    ->first();

                if ($product_unit_sale_id['unitSale']) {
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }
                $unit = null;
            }

            $product_name = $detail->variant ? '[' . $detail->variant->name . '] ' . $detail->product->name : $detail->product->name;
            $item['id'] = $detail->id;
            $item['color'] = $detail->variant?->color;
            $item['size'] = $detail->variant?->size;
            $item['material'] = $detail->product->material;
            $item['season'] = $detail->product->season;

            $item['date'] = $detail->date;
            $item['Ref'] = $detail['sale']->Ref;
            $item['client_name'] = $detail['sale']['client']->name;
            $item['warehouse_name'] = $detail['sale']['warehouse']->name;
            $item['quantity'] = $detail->quantity;
            $item['total'] = $detail->total;
            $item['product_name'] = $product_name;
            $item['unit_sale'] = $unit ? $unit->ShortName : '';

            $data[] = $item;
        }

        // get warehouses assigned to user (your existing logic unchanged)
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        $customers = client::where('deleted_at', '=', null)->get(['id', 'name']);

        // Sort the built page for a derived column (Ref/product_name).
        if (!in_array($order, $realCols, true)) {
            $data = $this->sortRowsByKey($data, $order, $dir);
        }

        return response()->json([
            'totalRows' => $totalRows,
            'sales' => $data,
            'catalog_options' => \App\Services\CatalogAttributes::options(),
            'customers' => $customers,
            'warehouses' => $warehouses,
        ]);
    }

    // -------------------- product_purchases_report  -------------\\

    public function product_purchases_report(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'product_purchases_report', Purchase::class);

        // Normalize date filter to Y-m-d (avoid timezone/invalid input issues)
        $today = Carbon::today();
        $from = $request->filled('from')
            ? Carbon::parse($request->from)->toDateString()
            : $today->copy()->subDays(29)->toDateString();
        $to = $request->filled('to')
            ? Carbon::parse($request->to)->toDateString()
            : $today->toDateString();
        if ($from > $to) {
            $from = $to;
        }

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Optional filter (if UI sends it) + validate it
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        // How many items do you want to display.
        $perPage = $request->limit;

        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;
        $helpers = new helpers;

        // date / Ref / provider_name / warehouse_name / product_name come from
        // relations and are assembled in PHP below, so they are not real
        // `purchase_details` columns. Order the SQL query by a real column and
        // sort the built rows afterwards for the derived fields.
        $realCols = ['id', 'quantity', 'total', 'cost', 'purchase_id', 'product_id', 'created_at'];
        $sqlOrder = in_array($order, $realCols, true) ? $order : 'id';

        // Filter fields With Params to retrieve
        $param = [
            0 => '=',
            1 => '=',
        ];
        $columns = [
            0 => 'provider_id',
            1 => 'warehouse_id',
        ];
        $data = [];

        $purchase_details_data = PurchaseDetail::with('product', 'purchase', 'purchase.provider', 'purchase.warehouse')
            ->where(function ($query) use ($view_records) {
                if (! $view_records) {
                    return $query->whereHas('purchase', function ($q) {
                        $q->where('user_id', '=', Auth::id());
                    });
                }
            })
            // ✅ warehouse restriction via related purchase.warehouse_id
            ->where(function ($query) use ($is_all_warehouses, $allowedWarehouseIds) {
                if (! $is_all_warehouses) {
                    $query->whereHas('purchase', function ($q) use ($allowedWarehouseIds) {
                        $q->whereIn('warehouse_id', $allowedWarehouseIds);
                    });
                }
            })
            ->where(function ($query) use ($from, $to) {
                return $query->whereHas('purchase', function ($q) use ($from, $to) {
                    $q->whereBetween('date', [$from, $to]);
                });
            });

        // Filter
        $purchase_details_Filtred = $purchase_details_data
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('provider_id'), function ($query) use ($request) {
                    return $query->whereHas('purchase.provider', function ($q) use ($request) {
                        // kept your logic as-is
                        $q->where('provider_id', '=', $request->provider_id);
                    });
                });
            })
            ->where(function ($query) use ($warehouse_id) {
                // ✅ keep existing UI filter but validated
                return $query->when($warehouse_id, function ($query) use ($warehouse_id) {
                    return $query->whereHas('purchase', function ($q) use ($warehouse_id) {
                        $q->where('warehouse_id', '=', $warehouse_id);
                    });
                });
            })

            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('purchase.provider', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('purchase', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('product', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('purchase.warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $purchase_details_Filtred->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $purchase_details = $purchase_details_Filtred
            ->offset($offSet)
            ->limit($perPage)
            ->orderBy($sqlOrder, $dir ?: 'desc')
            ->get();

        foreach ($purchase_details as $detail) {

            // -------check if detail has purchase_unit_id Or Null
            if ($detail->purchase_unit_id !== null) {
                $unit = Unit::where('id', $detail->purchase_unit_id)->first();
            } else {
                $product_unit_purchase_id = Product::with('unitPurchase')
                    ->where('id', $detail->product_id)
                    ->first();
                $unit = Unit::where('id', $product_unit_purchase_id['unitPurchase']->id)->first();
            }

            if ($detail->product_variant_id) {
                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $product_name = '[' . $productsVariants->name . ']' . $detail['product']['name'];
            } else {
                $product_name = $detail['product']['name'];
            }

            $item['date'] = $detail['purchase']->date;
            $item['Ref'] = $detail['purchase']->Ref;
            $item['provider_name'] = $detail['purchase']['provider']->name;
            $item['warehouse_name'] = $detail['purchase']['warehouse']->name;
            $item['quantity'] = $detail->quantity;
            $item['total'] = $detail->total;
            $item['product_name'] = $product_name;
            $item['unit_purchase'] = $unit->ShortName;

            $data[] = $item;
        }

        // get warehouses assigned to user (your existing logic unchanged)
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        $suppliers = Provider::where('deleted_at', '=', null)->get(['id', 'name']);

        // Sort the built page for a derived column (date/Ref/product_name). Y-m-d
        // dates and text sort as strings; numeric columns compare numerically.
        if (!in_array($order, $realCols, true)) {
            $data = $this->sortRowsByKey($data, $order, $dir);
        }

        return response()->json([
            'totalRows' => $totalRows,
            'purchases' => $data,
            'suppliers' => $suppliers,
            'warehouses' => $warehouses,
        ]);
    }

    // Calculate the average cost of a product.
    public function get_average_cost_by_product($product_id, $product_variant_id, $warehouse_id)
    {
        // Get the cost of the product
        if ($product_variant_id) {
            $product = ProductVariant::where('product_id', $product_id)->find($product_variant_id);
            $product_cost = $product->cost;
        } else {
            $product = Product::find($product_id);
            $product_cost = $product->cost;
        }

        $array_warehouses_id = Warehouse::where('deleted_at', '=', null)->pluck('id')->toArray();

        $purchases = PurchaseDetail::where('product_id', $product_id)
            ->where('product_variant_id', $product_variant_id)
            ->join('purchases', 'purchases.id', '=', 'purchase_details.purchase_id')
            ->where('purchases.statut', 'received')
            ->where(function ($query) use ($warehouse_id, $array_warehouses_id) {
                if ($warehouse_id !== 0) {
                    return $query->where('purchases.warehouse_id', $warehouse_id);
                } else {
                    return $query->whereIn('purchases.warehouse_id', $array_warehouses_id);

                }
            })
            ->select('purchase_details.quantity as quantity',
                'purchase_details.cost as cost',
                'purchase_details.purchase_unit_id as purchase_unit_id')
            ->get();

        $purchase_cost = 0;
        $purchase_quantity = 0;
        foreach ($purchases as $purchase) {

            $unit = Unit::where('id', $purchase->purchase_unit_id)->first();

            if ($unit) {
                if ($unit->operator == '/') {
                    $purchase_quantity += $purchase->quantity / $unit->operator_value;
                    $purchase_cost += ($purchase->quantity / $unit->operator_value) * ($purchase->cost / $unit->operator_value);
                } else {
                    $purchase_quantity += $purchase->quantity * $unit->operator_value;
                    $purchase_cost += ($purchase->quantity * $unit->operator_value) * ($purchase->cost * $unit->operator_value);

                }
            } else {
                $purchase_quantity += $purchase->quantity;
                $purchase_cost += $purchase->quantity * $purchase->cost;
            }

        }

        // Get the total cost and quantity for all adjustments of the product
        $adjustments = AdjustmentDetail::with('adjustment')
            ->where(function ($query) use ($warehouse_id, $array_warehouses_id) {
                if ($warehouse_id !== 0) {
                    return $query->whereHas('adjustment', function ($q) use ($warehouse_id) {
                        $q->where('warehouse_id', $warehouse_id);
                    });
                } else {
                    return $query->whereHas('adjustment', function ($q) use ($array_warehouses_id) {
                        $q->whereIn('warehouse_id', $array_warehouses_id);
                    });

                }
            })
            ->where('product_id', $product_id)
            ->where('product_variant_id', $product_variant_id)
            ->get();

        $adjustment_cost = 0;
        $adjustment_quantity = 0;
        foreach ($adjustments as $adjustment) {
            if ($adjustment->type == 'add') {
                $adjustment_quantity += $adjustment->quantity;
            } else {
                $adjustment_quantity -= $adjustment->quantity;
            }
        }

        // Calculate the average cost of purchase

        if ($purchase_quantity === 0 || $purchase_quantity == 0 || $purchase_quantity == '0') {
            $average_cost_purchase = $product_cost;
        } else {
            $average_cost_purchase = $purchase_cost / $purchase_quantity;
        }

        // Calculate adjustment_cost multiply by the average cost of purchase
        if ($adjustment_quantity === 0 || $adjustment_quantity == 0 || $adjustment_quantity == '0') {
            $adjustment_cost = 0;
        } else {
            $adjustment_cost = $adjustment_quantity * $average_cost_purchase;
        }

        // Calculate the total  average cost
        $total_cost = $purchase_cost + $adjustment_cost;
        $total_quantity = $purchase_quantity + $adjustment_quantity;

        if ($total_quantity === 0 || $total_quantity == 0 || $total_quantity == '0') {
            $average_cost = $product_cost;
        } else {
            $average_cost = $total_cost / $total_quantity;
        }

        return $average_cost;
    }
}
