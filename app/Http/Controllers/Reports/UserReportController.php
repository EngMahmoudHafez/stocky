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
 * User and staff reports: users report, per-user documents (sales, quotations,
 * purchases, returns, transfers, adjustments), seller report, attendance summary.
 *
 * Moved verbatim from ReportController, which keeps thin delegating actions so
 * the routes and their names stay unchanged.
 */
class UserReportController extends BaseController
{
    use SortsReportRows;

    // ----------------- Users Report -----------------------\\

    public function users_Report(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'users_report', User::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;
        $data = [];

        // total_sales / total_purchases / … are counted per user in PHP below, so
        // they are not real `users` columns. Order the SQL query by a real column
        // and sort the built rows afterwards.
        $realCols = ['id', 'username'];
        $sqlOrder = in_array($order, $realCols, true) ? $order : 'id';

        $users = User::where(function ($query) use ($request) {
            return $query->when($request->filled('search'), function ($query) use ($request) {
                return $query->where('username', 'LIKE', "%{$request->search}%");
            });
        });

        $totalRows = $users->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        // ---- Whole-set aggregates (summary + charts) ----------------------
        // Same counting rules as the row loop below, but grouped in SQL over
        // EVERY matching user, then merged per user for the leaderboard.
        $matchingIds = (clone $users)->pluck('id');
        $activityTypes = ['sales', 'purchases', 'quotations', 'sale_returns', 'purchase_returns', 'transfers', 'adjustments'];
        $activity = [];
        $docsByUser = [];
        foreach ($activityTypes as $tbl) {
            $counts = DB::table($tbl)
                ->whereNull('deleted_at')
                ->whereIn('user_id', $matchingIds)
                ->groupBy('user_id')
                ->selectRaw('user_id, COUNT(*) as c')
                ->pluck('c', 'user_id');
            $activity[$tbl] = (int) $counts->sum();
            foreach ($counts as $uid => $c) {
                $docsByUser[$uid] = ($docsByUser[$uid] ?? 0) + (int) $c;
            }
        }
        arsort($docsByUser);

        $nameMap = User::whereIn('id', array_keys($docsByUser))->pluck('username', 'id');
        $top_users = [];
        foreach (array_slice($docsByUser, 0, 8, true) as $uid => $count) {
            $top_users[] = ['name' => $nameMap[$uid] ?? '---', 'count' => $count];
        }

        $summary = [
            'users' => (int) $totalRows,
            'active_users' => count($docsByUser),
            'documents' => array_sum($activity),
            'top_name' => $top_users[0]['name'] ?? null,
            'top_count' => $top_users[0]['count'] ?? 0,
        ];
        // --------------------------------------------------------------------

        $users = $users->offset($offSet)
            ->limit($perPage)
            ->orderBy($sqlOrder, $dir ?: 'desc')
            ->get();

        foreach ($users as $user) {
            $item['total_sales'] = DB::table('sales')
                ->where('deleted_at', '=', null)
                ->where('user_id', $user->id)
                ->count();

            $item['total_purchases'] = DB::table('purchases')
                ->where('deleted_at', '=', null)
                ->where('user_id', $user->id)
                ->count();

            $item['total_quotations'] = DB::table('quotations')
                ->where('deleted_at', '=', null)
                ->where('user_id', $user->id)
                ->count();

            $item['total_return_sales'] = DB::table('sale_returns')
                ->where('deleted_at', '=', null)
                ->where('user_id', $user->id)
                ->count();

            $item['total_return_purchases'] = DB::table('purchase_returns')
                ->where('deleted_at', '=', null)
                ->where('user_id', $user->id)
                ->count();

            $item['total_transfers'] = DB::table('transfers')
                ->where('deleted_at', '=', null)
                ->where('user_id', $user->id)
                ->count();

            $item['total_adjustments'] = DB::table('adjustments')
                ->where('deleted_at', '=', null)
                ->where('user_id', $user->id)
                ->count();

            $item['id'] = $user->id;
            $item['username'] = $user->username;
            $data[] = $item;
        }

        // Sort the built page for a computed column (total_sales, total_purchases, …).
        if (!in_array($order, $realCols, true)) {
            $data = $this->sortRowsByKey($data, $order, $dir);
        }

        return response()->json([
            'report' => $data,
            'totalRows' => $totalRows,
            'summary' => $summary,
            'activity' => $activity,
            'top_users' => $top_users,
        ]);

    }

    // -------------------- Get Sales By user -------------\\

    public function get_sales_by_user(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'users_report', User::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        $sales = Sale::where('deleted_at', '=', null)->with('user', 'client', 'warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
            ->where('user_id', $request->id)
             // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_statut', 'like', "%{$request->search}%")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('client', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $sales->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $sales = $sales->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        $data = [];
        foreach ($sales as $sale) {
            $item['username'] = $sale['user']->username;
            $item['client_name'] = $sale['client']->name;
            $item['warehouse_name'] = $sale['warehouse']->name;
            $item['date'] = $sale->date;
            $item['Ref'] = $sale->Ref;
            $item['sale_id'] = $sale->id;
            $item['statut'] = $sale->statut;
            $item['GrandTotal'] = $sale->GrandTotal;
            $item['paid_amount'] = $sale->paid_amount;
            $item['due'] = $sale->GrandTotal - $sale->paid_amount;
            $item['payment_status'] = $sale->payment_statut;
            $item['shipping_status'] = $sale->shipping_status;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'sales' => $data,
        ]);

    }

    // -------------------- Get Quotations By user -------------\\

    public function get_quotations_by_user(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'users_report', User::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();
        $data = [];

        $Quotations = Quotation::with('client', 'warehouse', 'user')
            ->where('deleted_at', '=', null)
            ->where('user_id', $request->id)
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
             // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('client', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $Quotations->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $Quotations = $Quotations->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($Quotations as $Quotation) {

            $item['id'] = $Quotation->id;
            $item['date'] = $Quotation->date;
            $item['Ref'] = $Quotation->Ref;
            $item['statut'] = $Quotation->statut;
            $item['username'] = $Quotation['user']->username;
            $item['warehouse_name'] = $Quotation['warehouse']->name;
            $item['client_name'] = $Quotation['client']->name;
            $item['GrandTotal'] = $Quotation->GrandTotal;

            $data[] = $item;
        }

        return response()->json([
            'quotations' => $data,
            'totalRows' => $totalRows,
        ]);
    }

    // -------------------- Get Purchases By user -------------\\

    public function get_purchases_by_user(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'users_report', User::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = [];

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        $purchases = Purchase::where('deleted_at', '=', null)
            ->with('user', 'provider', 'warehouse')
            ->where('user_id', $request->id)
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_statut', 'like', "$request->search")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('provider', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $purchases->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $purchases = $purchases->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($purchases as $purchase) {
            $item['Ref'] = $purchase->Ref;
            $item['purchase_id'] = $purchase->id;
            $item['username'] = $purchase['user']->username;
            $item['provider_name'] = $purchase['provider']->name;
            $item['warehouse_name'] = $purchase['warehouse']->name;
            $item['statut'] = $purchase->statut;
            $item['GrandTotal'] = $purchase->GrandTotal;
            $item['paid_amount'] = $purchase->paid_amount;
            $item['due'] = $purchase->GrandTotal - $purchase->paid_amount;
            $item['payment_status'] = $purchase->payment_statut;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'purchases' => $data,
        ]);

    }

    // -------------------- Get sale Returns By user -------------\\

    public function get_sales_return_by_user(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'users_report', User::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = [];

        //  Check If User Has Permission Show All Records
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        $SaleReturn = SaleReturn::where('deleted_at', '=', null)->with('user', 'client', 'warehouse')
            ->where('user_id', $request->id)
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_statut', 'like', "$request->search")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('client', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $SaleReturn->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $SaleReturn = $SaleReturn->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($SaleReturn as $Sale_Return) {
            $item['Ref'] = $Sale_Return->Ref;
            $item['return_sale_id'] = $Sale_Return->id;
            $item['statut'] = $Sale_Return->statut;
            $item['username'] = $Sale_Return['user']->username;
            $item['client_name'] = $Sale_Return['client']->name;
            $item['warehouse_name'] = $Sale_Return['warehouse']->name;
            $item['GrandTotal'] = $Sale_Return->GrandTotal;
            $item['paid_amount'] = $Sale_Return->paid_amount;
            $item['due'] = $Sale_Return->GrandTotal - $Sale_Return->paid_amount;
            $item['payment_status'] = $Sale_Return->payment_statut;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'sales_return' => $data,
        ]);
    }

    // -------------------- Get purchase Returns By user -------------\\

    public function get_purchase_return_by_user(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'users_report', User::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = [];

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        $PurchaseReturn = PurchaseReturn::where('deleted_at', '=', null)
            ->with('user', 'provider', 'warehouse')
            ->where('user_id', $request->id)
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
             // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_statut', 'like', "$request->search")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('provider', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $PurchaseReturn->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $PurchaseReturn = $PurchaseReturn->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($PurchaseReturn as $Purchase_Return) {
            $item['Ref'] = $Purchase_Return->Ref;
            $item['return_purchase_id'] = $Purchase_Return->id;
            $item['statut'] = $Purchase_Return->statut;
            $item['username'] = $Purchase_Return['user']->username;
            $item['provider_name'] = $Purchase_Return['provider']->name;
            $item['warehouse_name'] = $Purchase_Return['warehouse']->name;
            $item['GrandTotal'] = $Purchase_Return->GrandTotal;
            $item['paid_amount'] = $Purchase_Return->paid_amount;
            $item['due'] = $Purchase_Return->GrandTotal - $Purchase_Return->paid_amount;
            $item['payment_status'] = $Purchase_Return->payment_statut;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'purchases_return' => $data,
        ]);

    }

    // -------------------- Get transfers By user -------------\\

    public function get_transfer_by_user(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'users_report', User::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = [];

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        $transfers = Transfer::with('from_warehouse', 'to_warehouse')
            ->with('user')
            ->where('user_id', $request->id)
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('from_warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('to_warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $transfers->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $transfers = $transfers->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($transfers as $transfer) {
            $item['id'] = $transfer->id;
            $item['date'] = $transfer->date;
            $item['Ref'] = $transfer->Ref;
            $item['username'] = $transfer['user']->username;
            $item['from_warehouse'] = $transfer['from_warehouse']->name;
            $item['to_warehouse'] = $transfer['to_warehouse']->name;
            $item['GrandTotal'] = $transfer->GrandTotal;
            $item['items'] = $transfer->items;
            $item['statut'] = $transfer->statut;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'transfers' => $data,
        ]);

    }

    // -------------------- Get adjustment By user -------------\\

    public function get_adjustment_by_user(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'users_report', User::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = [];

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        $Adjustments = Adjustment::with('warehouse')
            ->with('user')
            ->where('user_id', $request->id)
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $Adjustments->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $Adjustments = $Adjustments->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($Adjustments as $Adjustment) {
            $item['id'] = $Adjustment->id;
            $item['username'] = $Adjustment['user']->username;
            $item['date'] = $Adjustment->date;
            $item['Ref'] = $Adjustment->Ref;
            $item['warehouse_name'] = $Adjustment['warehouse']->name;
            $item['items'] = $Adjustment->items;
            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'adjustments' => $data,
        ]);

    }

    public function seller_report(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'seller_report', User::class);

        $start_date = $request->start_date;
        $end_date = $request->end_date;

        // Normalise dates to 'Y-m-d' (database format)
        if (!empty($start_date)) {
            $start_date = date('Y-m-d', strtotime($start_date));
        }

        if (!empty($end_date)) {
            $end_date = date('Y-m-d', strtotime($end_date));
        }

        $start_time = $request->start_time;
        $end_time = $request->end_time;

        // Normalise times to 'H:i:s', accepting both 'HH:MM' and 'HH:MM:SS' from the UI
        if (!empty($start_time) && strlen($start_time) === 5) {
            $start_time .= ':00';
        }

        if (!empty($end_time) && strlen($end_time) === 5) {
            $end_time .= ':59';
        }

        // Build combined datetime strings so we can filter correctly across midnight
        $startDateTime = null;
        $endDateTime = null;

        if (!empty($start_date)) {
            $startDateTime = $start_date . ' ' . (!empty($start_time) ? $start_time : '00:00:00');
        }

        if (!empty($end_date)) {
            $endDateTime = $end_date . ' ' . (!empty($end_time) ? $end_time : '23:59:59');
        }

        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField ?? 'id';
        $dir = $request->SortType ?? 'desc';

        // total_sales and the per-payment-method columns are computed in PHP
        // below, so they are NOT real columns on `users`. Only real columns may
        // reach the SQL orderBy; computed columns are sorted on the built array.
        $dbSortable = ['id', 'username'];
        $sqlOrder = in_array($order, $dbSortable, true) ? $order : 'id';

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $authUser = Auth::user();
        $is_all_warehouses = $authUser->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $authUser->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Keep request filter, but ensure it's within allowed warehouses (if restricted)
        $warehouse_id = $request->warehouse_id; // may be null
        if (! $is_all_warehouses) {
            if ($warehouse_id) {
                // if user picked a warehouse they don't have, force to null (so results won't leak other warehouses)
                if (! in_array((int) $warehouse_id, $allowedWarehouseIds, true)) {
                    $warehouse_id = null;
                }
            }
        }

        // Filter users
        $usersQuery = User::when($request->filled('search'), function ($query) use ($request) {
            $query->where('username', 'LIKE', "%{$request->search}%");
        });

        $totalRows = $usersQuery->count();
        if ($perPage == "-1") {
            $perPage = $totalRows;
        }

        $users = $usersQuery
            ->offset($offSet)
            ->limit($perPage)
            ->orderBy($sqlOrder, $dir)
            ->get();

        // Get all payment method names
        $paymentMethods = DB::table('payment_methods')->whereNull('deleted_at')->pluck('name', 'id');

        $report = [];

        foreach ($users as $user) {

            $salesQuery = DB::table('sales')
                ->whereNull('deleted_at')
                ->where('user_id', $user->id)
                // ✅ user warehouse restriction
                ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
                    $q->whereIn('warehouse_id', $allowedWarehouseIds);
                })
                // ✅ optional explicit warehouse filter (if provided & allowed)
                ->when($warehouse_id, fn($q) => $q->where('warehouse_id', $warehouse_id));

            // If we have full datetime bounds, filter on combined date+time
            if ($startDateTime && $endDateTime) {
                $salesQuery->whereBetween(
                    DB::raw("CONCAT(date, ' ', time)"),
                    [$startDateTime, $endDateTime]
                );
            } elseif ($start_date && $end_date) {
                $salesQuery->whereBetween('date', [$start_date, $end_date]);
            }

            $row = [
                'id' => $user->id,
                'username' => $user->username,
                'total_sales' => number_format($salesQuery->sum('GrandTotal'), helpers::price_decimals(), '.', ','),
            ];

            foreach ($paymentMethods as $methodName) {
                $row[$methodName] = 0;
            }

            $paymentsQuery = DB::table('payment_sales')
                ->join('sales', 'payment_sales.sale_id', '=', 'sales.id')
                ->whereNull('payment_sales.deleted_at')
                ->whereNull('sales.deleted_at')
                ->where('payment_sales.user_id', $user->id)
                // ✅ user warehouse restriction (via sales.warehouse_id)
                ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
                    $q->whereIn('sales.warehouse_id', $allowedWarehouseIds);
                })
                // ✅ optional explicit warehouse filter (if provided & allowed)
                ->when($warehouse_id, function ($q) use ($warehouse_id) {
                    $q->where('sales.warehouse_id', $warehouse_id);
                });

            if ($startDateTime && $endDateTime) {
                $paymentsQuery->whereBetween(
                    DB::raw("CONCAT(payment_sales.date, ' ', sales.time)"),
                    [$startDateTime, $endDateTime]
                );
            } elseif ($start_date && $end_date) {
                $paymentsQuery->whereBetween('payment_sales.date', [$start_date, $end_date]);
            }

            $payments = $paymentsQuery
                ->select('payment_sales.payment_method_id', DB::raw('SUM(payment_sales.montant) as total'))
                ->groupBy('payment_sales.payment_method_id')
                ->get();

            foreach ($payments as $payment) {
                $methodName = $paymentMethods[$payment->payment_method_id] ?? 'Unknown';
                $row[$methodName] = number_format((float) $payment->total, helpers::price_decimals(), '.', ',');
            }

            $report[] = $row;
        }

        // Sort by a computed column (total_sales or a payment-method total) when
        // the requested sort field is not a real `users` column. Values are
        // number_format strings, so strip thousands separators before comparing.
        if (!in_array($order, $dbSortable, true)) {
            $asc = strtolower($dir) === 'asc';
            usort($report, function ($a, $b) use ($order, $asc) {
                $av = isset($a[$order]) ? (float) str_replace(',', '', (string) $a[$order]) : 0.0;
                $bv = isset($b[$order]) ? (float) str_replace(',', '', (string) $b[$order]) : 0.0;
                return $asc ? $av <=> $bv : $bv <=> $av;
            });
        }

        // ✅ warehouses list should also respect user restriction (so UI doesn't show forbidden warehouses)
        if ($is_all_warehouses) {
            $warehouses = Warehouse::whereNull('deleted_at')->get(['id', 'name']);
        } else {
            $warehouses = Warehouse::whereNull('deleted_at')
                ->whereIn('id', $allowedWarehouseIds)
                ->get(['id', 'name']);
        }

        return response()->json([
            'report' => $report,
            'warehouses' => $warehouses,
            'paymentMethods' => array_values($paymentMethods->toArray()),
            'totalRows' => $totalRows,
        ]);
    }

    // ----------------- Attendance Summary (Daily / Monthly) -----------------------\\

    public function attendance_summary(Request $request)
    {
        // Reuse attendance view permission
        $this->authorizeForUser($request->user('api'), 'report_attendance_summary', Attendance::class);

        $scope = strtolower($request->get('scope', 'daily'));
        $date = $request->get('date');
        $monthParam = $request->get('month'); // supports 'YYYY-MM' or 'MM'
        $yearParam = $request->get('year');

        // Resolve date range
        if ($scope === 'monthly') {
            if ($monthParam && strpos($monthParam, '-') !== false) {
                // 'YYYY-MM' supplied
                $from = Carbon::parse($monthParam.'-01')->startOfMonth()->toDateString();
                $to = Carbon::parse($monthParam.'-01')->endOfMonth()->toDateString();
            } else {
                $year = $yearParam ? (int) $yearParam : (int) date('Y');
                $month = $monthParam ? (int) $monthParam : (int) date('m');
                $from = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
                $to = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
            }
        } else { // daily
            $day = $date ? Carbon::parse($date) : Carbon::now();
            $from = $day->toDateString();
            $to = $day->toDateString();
        }

        $companyId = $request->get('company_id');
        $employeeId = $request->get('employee_id');

        $perPage = $request->limit ?? 10;
        $pageStart = (int) ($request->page ?? 1);
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField ?? 'employee_username';
        $dir = $request->SortType ?? 'asc';

        $Role = Auth::user()->roles()->first();
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $viewRecords = $user->hasRecordView();

        $base = DB::table('attendances')
            ->join('employees', 'attendances.employee_id', '=', 'employees.id')
            ->join('companies', 'attendances.company_id', '=', 'companies.id')
            ->whereNull('attendances.deleted_at')
            ->whereBetween('attendances.date', [$from, $to])
            ->when(! $viewRecords, function ($q) {
                $q->where('attendances.user_id', Auth::id());
            })
            ->when($companyId, function ($q) use ($companyId) {
                $q->where('attendances.company_id', $companyId);
            })
            ->when($employeeId, function ($q) use ($employeeId) {
                $q->where('attendances.employee_id', $employeeId);
            })
            ->select(
                'attendances.employee_id',
                DB::raw('employees.username as employee_username'),
                DB::raw('companies.name as company_name'),
                DB::raw('SUM(TIME_TO_SEC(attendances.total_work)) as sum_seconds'),
                DB::raw('SEC_TO_TIME(SUM(TIME_TO_SEC(attendances.total_work))) as total_work')
            )
            ->groupBy('attendances.employee_id', 'employees.username', 'companies.name');

        // Total groups count
        $totalRows = DB::query()->fromSub($base, 't')->count();

        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        // Normalize order field
        $orderField = match ($order) {
            'total_work', 'sum_seconds' => 'sum_seconds',
            'company_name' => 'company_name',
            default => 'employee_username',
        };

        $rows = $base
            ->orderBy($orderField, $dir)
            ->offset($offSet)
            ->limit($perPage)
            ->get();

        $data = [];
        foreach ($rows as $r) {
            $data[] = [
                'employee_id' => $r->employee_id,
                'employee_username' => $r->employee_username,
                'company_name' => $r->company_name,
                'total_work' => $r->total_work, // HH:MM:SS
                'total_hours' => round(((float) $r->sum_seconds) / 3600, 2),
            ];
        }

        // Basic filter data (companies, employees)
        $companies = Company::whereNull('deleted_at')->get(['id', 'name']);
        $employees = Employee::whereNull('deleted_at')->get(['id', 'username']);

        return response()->json([
            'report' => $data,
            'totalRows' => $totalRows,
            'companies' => $companies,
            'employees' => $employees,
            'from' => $from,
            'to' => $to,
            'scope' => $scope,
        ]);
    }
}
