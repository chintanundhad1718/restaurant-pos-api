<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderCounter;
use App\Support\Billing;
use App\Support\BusinessDay;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Today's sample orders, KOTs and payments for the Koramangala branch: the same
 * data the frontend shows in sample mode (src/data/orders.ts).
 *
 * data/sample-orders.json is exported from the frontend. Times are stored as
 * minutes before now, so the orders always look like today's.
 *
 * Runs only when the branch has no orders yet, so real orders are never touched.
 */
class SampleOrderSeeder extends Seeder
{
    public function run(): void
    {
        $branch = Branch::where('public_id', 'br_kor')->first();
        if ($branch === null || Order::where('branch_id', $branch->id)->exists()) {
            return;
        }

        $data = json_decode(file_get_contents(__DIR__.'/data/sample-orders.json'), true);
        $now = Carbon::now();
        $at = fn (?array $t) => $t === null ? null : $now->copy()->subSeconds((int) round($t['ago'] * 60));
        $tables = DiningTable::where('branch_id', $branch->id)->pluck('id', 'public_id');
        $taxClasses = Billing::taxClasses();
        $today = BusinessDay::today();
        $payments = collect($data['payments'])->groupBy('orderId');

        DB::transaction(function () use ($data, $branch, $at, $tables, $taxClasses, $today, $payments) {
            foreach ($data['orders'] as $o) {
                $order = new Order;
                $order->forceFill([
                    'branch_id' => $branch->id,
                    'public_id' => $o['id'],
                    'number' => $o['number'],
                    'business_date' => $today,
                    'type' => $o['type'],
                    'status' => $o['status'],
                    'dining_table_id' => isset($o['tableId']) ? $tables[$o['tableId']] ?? null : null,
                    'table_public_id' => $o['tableId'] ?? null,
                    'guests' => $o['guests'],
                    'waiter_code' => $o['waiterId'],
                    'customer_name' => $o['customer']['name'],
                    'customer_phone' => $o['customer']['phone'],
                    'customer_address' => $o['customer']['address'],
                    'channel' => $o['channel'],
                    'discount_kind' => $o['discount']['kind'] ?? null,
                    'discount_value' => $o['discount']['value'] ?? null,
                    'discount_reason' => $o['discount']['reason'] ?? null,
                    'service_charge' => $o['serviceCharge'],
                    'held' => $o['held'],
                    'split_plan' => $o['splitPlan'] ?? null,
                    'cancel_reason' => $o['cancelReason'] ?? null,
                    'created_at' => $at($o['createdAt']),
                    'updated_at' => $at($o['updatedAt']),
                ]);
                $order->timestamps = false;
                $order->save();

                foreach ($o['lines'] as $i => $l) {
                    $order->lines()->create([
                        'public_id' => $l['lineId'],
                        'position' => $i,
                        'item_public_id' => $l['itemId'],
                        'name' => $l['name'],
                        'diet' => $l['diet'],
                        'variant_id' => $l['variant']['id'] ?? null,
                        'variant_name' => $l['variant']['name'] ?? null,
                        'addons' => $l['addons'],
                        'unit_price' => $l['unitPrice'],
                        'qty' => $l['qty'],
                        'sent_qty' => $l['sentQty'],
                        'note' => $l['note'],
                        'tax_class_public_id' => $l['taxClassId'],
                    ]);
                }

                foreach ($o['kots'] as $k) {
                    $order->kots()->create([
                        'public_id' => $k['id'],
                        'number' => $k['number'],
                        'status' => $k['status'],
                        'priority' => $k['priority'],
                        'is_void' => $k['void'] ?? false,
                        'items' => $k['items'],
                        'created_at' => $at($k['createdAt']),
                        'accepted_at' => $at($k['acceptedAt'] ?? null),
                        'started_at' => $at($k['startedAt'] ?? null),
                        'ready_at' => $at($k['readyAt'] ?? null),
                        'served_at' => $at($k['servedAt'] ?? null),
                    ]);
                }

                foreach ($payments->get($o['id'], []) as $p) {
                    $payment = $order->payments()->make([
                        'public_id' => $p['id'],
                        'method' => $p['method'],
                        'amount' => $p['amount'],
                        'tip' => $p['tip'],
                        'tendered' => $p['tendered'] ?? null,
                        'change_given' => $p['change'] ?? null,
                        'reference' => $p['reference'] ?? null,
                        'status' => $p['status'],
                        'refunded_amount' => $p['refundedAmount'],
                        'cashier_name' => $p['cashier'],
                    ]);
                    $payment->created_at = $at($p['createdAt']);
                    $payment->updated_at = $payment->created_at;
                    $payment->timestamps = false;
                    $payment->save();
                }

                if (! in_array($order->status, Order::ACTIVE, true)) {
                    $order->final_bill = Billing::forOrder($order->load('lines'), null, $taxClasses);
                    $order->save();
                }
            }

            $numbers = collect($data['orders']);
            OrderCounter::updateOrCreate(
                ['branch_id' => $branch->id, 'business_date' => $today],
                [
                    'next_order' => $numbers->max('number') + 1,
                    'next_kot' => $numbers->flatMap(fn ($o) => $o['kots'])->max('number') + 1,
                ],
            );
        });
    }
}
