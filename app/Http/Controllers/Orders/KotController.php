<?php

namespace App\Http\Controllers\Orders;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\Kot;
use App\Models\Order;
use App\Support\BranchAccess;
use App\Support\Live;
use App\Support\OrderView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Kitchen display actions on one ticket: PATCH /api/kots/{id}
 *
 *   { "action": "status", "status": "accepted" }   move the ticket
 *   { "action": "item", "index": 2, "done": true }  tick one item
 *   { "action": "priority", "priority": true }
 *   { "action": "station", "station": "bar" }      tick all items of one station
 *
 * The new value is sent, not "toggle", so sending the same request twice is safe.
 */
class KotController extends Controller
{
    public function update(Request $request, string $id): JsonResponse
    {
        BranchAccess::ensureValidId($id);
        $data = $request->validate([
            'action' => ['required', 'in:status,item,priority,station'],
            'status' => ['required_if:action,status', 'in:'.implode(',', Kot::FLOW)],
            'index' => ['required_if:action,item', 'integer', 'min:0'],
            'done' => ['required_if:action,item', 'boolean'],
            'priority' => ['required_if:action,priority', 'boolean'],
            'station' => ['required_if:action,station', 'in:kitchen,bar'],
        ]);

        $readyNow = false;
        $order = DB::transaction(function () use ($request, $id, $data, &$readyNow) {
            $orderId = Kot::where('public_id', $id)->value('order_id');
            abort_if($orderId === null, 404, 'Kitchen ticket not found. Reload and try again.');
            $order = Order::with(['branch'])->lockForUpdate()->findOrFail($orderId);
            $user = $request->user();
            abort_if($user->role !== StaffRole::Owner && $order->branch_id !== $user->branch_id, 403, 'You can only work with your own branch.');
            $kot = Kot::where('public_id', $id)->firstOrFail();
            $wasReady = $kot->status === 'ready';

            match ($data['action']) {
                'status' => $this->moveTo($kot, $data['status'], $order),
                'item' => $this->tickItem($kot, (int) $data['index'], (bool) $data['done']),
                'priority' => $kot->priority = (bool) $data['priority'],
                'station' => $this->tickStation($kot, $data['station']),
            };

            if (! $kot->isDirty()) {
                return $order;
            }
            $kot->save();
            $order->increment('version');
            // First time the ticket is ready (not a recall from served): tell the floor.
            $readyNow = ! $wasReady && $kot->status === 'ready' && ! $kot->is_void && $kot->served_at === null && $order->isActive();

            return $order;
        });

        Live::orderChanged($order);
        if ($readyNow) {
            $where = $order->table_public_id !== null ? 'Table '.($order->table?->name ?? $order->table_public_id) : ucfirst(str_replace('_', '-', $order->type));
            Live::notify($order->branch, 'order_ready', "Order #{$order->number} is ready", "{$where} · ready for pickup at the pass", '/kitchen');
        }

        return response()->json(['data' => OrderView::withPayments($order->fresh(Order::WITH))]);
    }

    /**
     * Same rules as kotMoveAllowed() and setKotStatus() in the frontend store:
     * one step forward, or one step back from ready and served. A void ticket,
     * or a ticket of a cancelled order, can be closed from any step.
     */
    private function moveTo(Kot $kot, string $to, Order $order): void
    {
        $from = array_search($kot->status, Kot::FLOW, true);
        $target = array_search($to, Kot::FLOW, true);
        $closing = $to === 'served' && ($kot->is_void || $order->status === 'cancelled');
        $allowed = $closing
            ? $kot->status !== 'served'
            : ($target === $from + 1 || ($target === $from - 1 && in_array($kot->status, ['ready', 'served'], true)));
        if (! $allowed) {
            if ($kot->status === $to) {
                return; // Sent twice: already there.
            }
            abort(422, "Ticket {$kot->number} cannot move to ".($to === 'served' ? 'completed' : $to).' now. Reload and try again.');
        }

        $previous = $kot->status;
        $kot->status = $to;
        if (isset(Kot::TIME_FIELD[$to])) {
            $kot->{Kot::TIME_FIELD[$to]} = now();
        }
        if ($to === 'ready' && $previous === 'preparing') {
            $kot->items = array_map(fn ($i) => array_merge($i, ['done' => true]), $kot->items);
        }
        // Back to preparing: clear the ready time and the ticks, so the kitchen checks each item again.
        if ($to === 'preparing' && $previous === 'ready') {
            $kot->ready_at = null;
            $kot->items = array_map(fn ($i) => array_merge($i, ['done' => false]), $kot->items);
        }
        // Recall from served: clear the served time, keep the first ready time for prep-time stats.
        if ($to === 'ready' && $previous === 'served') {
            $kot->served_at = null;
            $kot->ready_at = $kot->getOriginal('ready_at');
        }
    }

    private function tickItem(Kot $kot, int $index, bool $done): void
    {
        $items = $kot->items;
        abort_unless(isset($items[$index]), 422, 'That item is not on the ticket. Reload and try again.');
        $items[$index]['done'] = $done;
        $kot->items = $items;
    }

    /** Ticks one station's items. The ticket becomes ready only when every item is done. */
    private function tickStation(Kot $kot, string $station): void
    {
        $items = array_map(fn ($i) => $i['station'] === $station ? array_merge($i, ['done' => true]) : $i, $kot->items);
        $kot->items = $items;
        if (collect($items)->every(fn ($i) => $i['done']) && $kot->status !== 'ready') {
            $kot->status = 'ready';
            $kot->ready_at = now();
        }
    }
}
