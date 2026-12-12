<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Support\Billing;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sales figures of past business days. Today is worked out by the screens from
 * the live orders, so these endpoints never include today.
 *
 * The rules are the same as the reports and dashboard screens use for today:
 * sales are the saved bills (final_bill) of paid orders, collected money is
 * settled payments, refunds are the refunded amounts of all payments.
 */
class ReportController extends Controller
{
    private const SETTLED = ['paid', 'partially_refunded', 'refunded'];

    /** GET /api/reports?branchId=&days=29: the past N days, not including today. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branchId' => ['nullable', 'string', 'max:40'],
            'days' => ['required', 'integer', 'min:1', 'max:90'],
        ]);
        $branch = BranchAccess::resolve($request, $data['branchId'] ?? null);
        $today = Carbon::now(config('pos.timezone'))->startOfDay();
        $from = $today->copy()->subDays((int) $data['days']);
        $to = $today->copy()->subDay();

        $orders = $this->orders($branch, $from, $to);
        $paid = $orders->where('status', 'paid');
        $payments = $this->payments($orders);

        // One row per day, also for days without sales, so the chart has no gaps.
        $days = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $days[$d->toDateString()] = ['date' => $d->toDateString(), 'sales' => 0.0, 'orders' => 0, 'dineIn' => 0.0, 'takeaway' => 0.0, 'delivery' => 0.0, 'discounts' => 0.0, 'refunds' => 0.0];
        }
        $typeKey = ['dine_in' => 'dineIn', 'takeaway' => 'takeaway', 'delivery' => 'delivery'];
        $totals = ['gross' => 0.0, 'discounts' => 0.0, 'charges' => 0.0, 'addedTax' => 0.0, 'includedTax' => 0.0, 'roundOff' => 0.0, 'billed' => 0.0];
        $taxRows = [];

        foreach ($paid as $o) {
            $b = $o->bill;
            $day = &$days[$o->business_date];
            $day['sales'] += $b['total'];
            $day['orders']++;
            $day[$typeKey[$o->type]] += $b['total'];
            $day['discounts'] += $b['discount'];
            unset($day);

            $totals['gross'] += $b['subtotal'];
            $totals['discounts'] += $b['discount'];
            $totals['charges'] += $b['serviceCharge'] + $b['packingCharge'] + $b['deliveryFee'];
            $totals['addedTax'] += $b['addedTax'];
            $totals['includedTax'] += $b['includedTax'];
            $totals['roundOff'] += $b['roundOff'];
            $totals['billed'] += $b['total'];
            foreach ($b['taxes'] as $t) {
                $key = $t['rate'].'-'.($t['inclusive'] ? '1' : '0');
                $taxRows[$key] ??= ['rate' => $t['rate'], 'inclusive' => $t['inclusive'], 'taxable' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0];
                $taxRows[$key]['taxable'] += $t['taxable'];
                $taxRows[$key]['cgst'] += $t['cgst'];
                $taxRows[$key]['sgst'] += $t['sgst'];
            }
        }
        foreach ($payments as $p) {
            $days[$p->business_date]['refunds'] += $p->refunded_amount;
        }

        $taxRows = array_values($taxRows);
        usort($taxRows, fn ($a, $b) => ((int) $a['inclusive'] - (int) $b['inclusive']) ?: $a['rate'] <=> $b['rate']);

        return response()->json(['data' => [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => array_values(array_map(fn ($d) => $this->roundAll($d), $days)),
            'totals' => $this->roundAll($totals + [
                'orders' => $paid->count(),
                'refunds' => $payments->sum('refunded_amount'),
                'collected' => $payments->whereIn('status', self::SETTLED)->sum('amount'),
            ]),
            'products' => $this->products($paid),
            'taxRows' => array_map(fn ($t) => $this->roundAll($t), $taxRows),
            'recon' => $this->recon($payments),
        ]]);
    }

    /**
     * GET /api/reports/yesterday?branchId=: sales and orders per hour of yesterday,
     * for the "same time yesterday" figures on the dashboard.
     */
    public function yesterday(Request $request): JsonResponse
    {
        $request->validate(['branchId' => ['nullable', 'string', 'max:40']]);
        $branch = BranchAccess::resolve($request, $request->query('branchId'));
        $day = Carbon::now(config('pos.timezone'))->startOfDay()->subDay();
        $orders = $this->orders($branch, $day, $day);
        $tz = config('pos.timezone');

        $hours = [];
        foreach ($orders->where('status', '!=', 'cancelled') as $o) {
            $h = (int) Carbon::parse($o->created_at, 'UTC')->setTimezone($tz)->format('G');
            $hours[$h] ??= ['sales' => 0.0, 'orders' => 0];
            $hours[$h]['orders']++;
        }
        foreach ($this->payments($orders)->whereIn('status', self::SETTLED) as $p) {
            $h = (int) Carbon::parse($p->created_at, 'UTC')->setTimezone($tz)->format('G');
            $hours[$h] ??= ['sales' => 0.0, 'orders' => 0];
            $hours[$h]['sales'] += $p->amount;
        }
        ksort($hours);

        return response()->json(['data' => [
            'date' => $day->toDateString(),
            'hours' => array_map(fn ($h) => ['sales' => Billing::round2($h['sales']), 'orders' => $h['orders']], $hours),
        ]]);
    }

    /** Orders of the branch between two business dates, with the saved bill decoded. */
    private function orders(Branch $branch, Carbon $from, Carbon $to): Collection
    {
        return DB::table('orders')
            ->where('branch_id', $branch->id)
            ->whereBetween('business_date', [$from->toDateString(), $to->toDateString()])
            ->get(['id', 'business_date', 'type', 'status', 'final_bill', 'created_at'])
            ->each(function ($o) {
                $o->business_date = substr((string) $o->business_date, 0, 10);
                $o->bill = $o->final_bill === null ? null : json_decode($o->final_bill, true);
            })
            // A paid order always has a saved bill; skip any that does not, rather than guess.
            ->reject(fn ($o) => $o->status === 'paid' && $o->bill === null)
            ->values();
    }

    private function payments(Collection $orders): Collection
    {
        $dates = $orders->pluck('business_date', 'id');

        return $orders->pluck('id')->chunk(1000)->flatMap(fn ($ids) => DB::table('payments')
            ->whereIn('order_id', $ids->all())
            ->get(['order_id', 'method', 'amount', 'tip', 'status', 'refunded_amount', 'created_at']))
            ->each(function ($p) use ($dates) {
                $p->amount = (float) $p->amount;
                $p->tip = (float) $p->tip;
                $p->refunded_amount = (float) $p->refunded_amount;
                $p->business_date = $dates[$p->order_id];
            });
    }

    /** Items sold, with revenue after the bill discount (same as the reports screen). */
    private function products(Collection $paid): array
    {
        $bills = $paid->keyBy('id');
        $out = [];
        foreach ($paid->pluck('id')->chunk(1000) as $ids) {
            $lines = DB::table('order_lines')->whereIn('order_id', $ids->all())->get(['order_id', 'item_public_id', 'name', 'unit_price', 'qty']);
            foreach ($lines as $l) {
                $b = $bills[$l->order_id]->bill;
                $ratio = $b['subtotal'] ? ($b['subtotal'] - $b['discount']) / $b['subtotal'] : 1;
                $out[$l->item_public_id] ??= ['itemId' => $l->item_public_id, 'name' => $l->name, 'qty' => 0, 'revenue' => 0.0];
                $out[$l->item_public_id]['qty'] += (int) $l->qty;
                $out[$l->item_public_id]['revenue'] += (float) $l->unit_price * $l->qty * $ratio;
            }
        }

        return array_values(array_map(fn ($p) => ['revenue' => Billing::round2($p['revenue'])] + $p, $out));
    }

    private function recon(Collection $payments): array
    {
        return array_map(function (string $method) use ($payments) {
            $list = $payments->where('method', $method);
            $ok = $list->where('status', '!=', 'failed');

            return [
                'method' => $method,
                'count' => $ok->count(),
                'received' => Billing::round2($ok->sum('amount')),
                'tips' => Billing::round2($ok->sum('tip')),
                'refunds' => Billing::round2($ok->sum('refunded_amount')),
                'failed' => $list->count() - $ok->count(),
            ];
        }, ['cash', 'upi', 'card']);
    }

    /** Rounds every float in a flat array to paise. */
    private function roundAll(array $row): array
    {
        return array_map(fn ($v) => is_float($v) ? Billing::round2($v) : $v, $row);
    }
}
