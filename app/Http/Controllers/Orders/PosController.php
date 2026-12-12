<?php

namespace App\Http\Controllers\Orders;

use App\Http\Controllers\Backoffice\CashShiftController;
use App\Http\Controllers\Controller;
use App\Models\CashShift;
use App\Models\Order;
use App\Models\OrderCounter;
use App\Models\Payment;
use App\Support\BranchAccess;
use App\Support\BusinessDay;
use App\Support\OrderView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/pos?branchId=: orders and payments the screens need. All open
 * orders (also ones that started on an earlier day), plus the orders closed
 * today. The owner may ask for any branch; everybody else gets their own.
 */
class PosController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $request->validate(['branchId' => ['nullable', 'string', 'max:40']]);
        $branch = BranchAccess::resolve($request, $request->query('branchId'));
        $today = BusinessDay::today();

        $orders = Order::with(Order::WITH)
            ->where('branch_id', $branch->id)
            ->where(fn ($q) => $q->whereIn('status', Order::ACTIVE)->orWhere('business_date', $today))
            ->orderBy('business_date')->orderBy('number')
            ->get();

        $counter = OrderCounter::where('branch_id', $branch->id)->where('business_date', $today)->first();

        return response()->json(['data' => [
            'branch' => $branch->public_id,
            'businessDate' => $today,
            'nextOrderNumber' => $counter->next_order ?? BusinessDay::FIRST_ORDER,
            'nextKotNumber' => $counter->next_kot ?? BusinessDay::FIRST_KOT,
            // Open cash drawer shifts; each screen picks the one of its own terminal.
            'cashShifts' => CashShift::where('branch_id', $branch->id)->whereNull('ended_at')->orderBy('started_at')->get()
                ->map(fn (CashShift $s) => CashShiftController::view($s, $s->terminal))->values(),
            'orders' => $orders->map(fn (Order $o) => OrderView::order($o))->values(),
            'payments' => $orders->flatMap(fn (Order $o) => $o->payments->map(fn (Payment $p) => OrderView::payment($p, $o)))
                ->sortByDesc('createdAt')->values(),
        ]]);
    }
}
