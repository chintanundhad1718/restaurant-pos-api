<?php

namespace App\Http\Controllers\Orders;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Kot;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Setting;
use App\Support\Billing;
use App\Support\BranchAccess;
use App\Support\BusinessDay;
use App\Support\Live;
use App\Support\OrderView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Orders: /api/orders/{id}. The id is the one the frontend made (for example ord_m1x2...).
 *
 * The frontend changes the screen at once and then sends the whole order with
 * PUT. The server keeps what only it may decide: prices come from the menu,
 * sent quantities only change through KOTs and voids, numbers come from the
 * daily counter, and the bill is worked out again here.
 */
class OrderController extends Controller
{
    private const MONEY_EPSILON = 0.001;

    /** PUT /api/orders/{id}: create the order or save its current state. */
    public function save(Request $request, string $id): JsonResponse
    {
        BranchAccess::ensureValidId($id);
        $data = $request->validate([
            'branchId' => ['nullable', 'string', 'max:40'],
            'type' => ['required', 'in:dine_in,takeaway,delivery'],
            'tableId' => ['nullable', 'string', 'max:40'],
            'guests' => ['required', 'integer', 'min:1', 'max:100'],
            'waiterId' => ['nullable', 'string', Rule::exists('users', 'staff_code')],
            'customer' => ['nullable', 'array'],
            'customer.name' => ['nullable', 'string', 'max:80'],
            'customer.phone' => ['nullable', 'string', 'max:20'],
            'customer.address' => ['nullable', 'string', 'max:300'],
            'channel' => ['required', 'in:direct,swiggy,zomato'],
            'lines' => ['present', 'array', 'max:200'],
            'lines.*.lineId' => ['required', 'string', 'regex:'.BranchAccess::ID_PATTERN, 'distinct'],
            'lines.*.itemId' => ['required', 'string', 'max:40'],
            'lines.*.variantId' => ['nullable', 'string', 'max:40'],
            'lines.*.addons' => ['present', 'array', 'max:30'],
            'lines.*.addons.*.groupId' => ['required', 'string', 'max:40'],
            'lines.*.addons.*.optionId' => ['required', 'string', 'max:40'],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:999'],
            'lines.*.note' => ['nullable', 'string', 'max:200'],
            'discount' => ['nullable', 'array'],
            'discount.kind' => ['required_with:discount', 'in:percent,flat'],
            'discount.value' => ['required_with:discount', 'numeric', 'gt:0', 'max:10000000'],
            'discount.reason' => ['nullable', 'string', 'max:120'],
            'serviceCharge' => ['required', 'boolean'],
            'held' => ['required', 'boolean'],
            'status' => ['required', 'in:open,billing'],
            'splitPlan' => ['nullable', 'array', 'min:2', 'max:20'],
            'splitPlan.*' => ['numeric', 'gt:0'],
            'voidKotId' => ['nullable', 'string', 'regex:'.BranchAccess::ID_PATTERN],
        ], [
            'waiterId.exists' => 'The waiter was not found. Pick another waiter.',
            'lines.*.lineId.distinct' => 'The order has the same line twice. Reload and try again.',
        ]);

        $user = $request->user();
        $notifyNew = null;

        $order = DB::transaction(function () use ($request, $id, $data, $user, &$notifyNew) {
            $order = Order::with(['lines', 'payments', 'branch'])->where('public_id', $id)->lockForUpdate()->first();
            $isNew = $order === null;

            if ($isNew) {
                $branch = BranchAccess::resolve($request, $data['branchId'] ?? null);
                $order = new Order([
                    'branch_id' => $branch->id,
                    'public_id' => $id,
                    'type' => $data['type'],
                    'business_date' => BusinessDay::today(),
                    'created_by' => $user->id,
                    'version' => 0,
                ]);
                $order->setRelation('branch', $branch);
                $order->setRelation('lines', new Collection);
                $order->setRelation('payments', new Collection);
            } else {
                $this->authorizeBranch($request, $order);
                $this->ensureActive($order);
            }

            $branch = $order->branch;
            $taxClasses = Billing::taxClasses();
            $oldBill = $isNew ? null : Billing::forOrder($order, null, $taxClasses);

            // Table: dine-in orders need a free table of this branch.
            $table = null;
            if ($order->type === 'dine_in') {
                abort_if(empty($data['tableId']), 422, 'Pick a table for a dine-in order.');
                $table = DiningTable::where('branch_id', $branch->id)->where('public_id', $data['tableId'])->lockForUpdate()->first();
                abort_if($table === null, 422, 'The table was not found. Reload and try again.');
                if ($isNew || $order->dining_table_id !== $table->id) {
                    $busy = Order::where('dining_table_id', $table->id)->whereIn('status', Order::ACTIVE)
                        ->when(! $isNew, fn ($q) => $q->where('id', '!=', $order->id))->first();
                    if ($busy !== null) {
                        abort(409, "Table {$table->name} already has an open order (#{$busy->number}). Reload and try again.");
                    }
                }
            }

            // Lines: prices and names come from the menu, sent quantities from the server.
            [$lines, $voided] = $this->buildLines($order, $data['lines']);
            if ($voided !== [] && ! $user->hasPermission('pos.cancel')) {
                abort(403, 'You do not have permission to void items sent to the kitchen.');
            }

            // Discount: only staff with the permission may give or change one, within the limit.
            $discount = $data['discount'] ?? null;
            $newDiscount = $discount === null ? null : ['kind' => $discount['kind'], 'value' => (float) $discount['value'], 'reason' => trim((string) ($discount['reason'] ?? ''))];
            $oldDiscount = $order->discount();
            if ($newDiscount !== null && ($oldDiscount === null || $oldDiscount['kind'] !== $newDiscount['kind'] || abs($oldDiscount['value'] - $newDiscount['value']) > self::MONEY_EPSILON)) {
                abort_unless($user->hasPermission('pos.discount'), 403, 'You do not have permission to give discounts.');
                $this->checkDiscountLimit($newDiscount, $lines);
            }

            $order->fill([
                'status' => $data['status'],
                'dining_table_id' => $table?->id,
                'table_public_id' => $table?->public_id,
                'guests' => $data['guests'],
                'waiter_code' => $data['waiterId'] ?? $order->waiter_code ?? $user->staff_code,
                'customer_name' => trim((string) ($data['customer']['name'] ?? '')),
                'customer_phone' => trim((string) ($data['customer']['phone'] ?? '')),
                'customer_address' => trim((string) ($data['customer']['address'] ?? '')),
                'channel' => $order->type === 'delivery' ? $data['channel'] : 'direct',
                'discount_kind' => $newDiscount['kind'] ?? null,
                'discount_value' => $newDiscount['value'] ?? null,
                'discount_reason' => $newDiscount['reason'] ?? null,
                'service_charge' => $order->type === 'dine_in' && $data['serviceCharge'],
                'held' => $data['held'],
            ]);

            // The bill can never go below the money already taken.
            $newBill = Billing::forOrder($order, $lines, $taxClasses);
            if (! $isNew) {
                $paid = $order->paidAmount();
                if ($paid > 0 && $newBill['total'] < $oldBill['total'] && $newBill['total'] < $paid - self::MONEY_EPSILON) {
                    abort(422, 'The bill cannot go below the amount paid. Refund the payment first, then change the bill.');
                }
            }
            // A split is made for one total, so it is dropped when the total changes.
            $totalChanged = $oldBill !== null && $oldBill['total'] !== $newBill['total'];
            $order->split_plan = $totalChanged ? null : ($data['splitPlan'] ?? null);

            if ($isNew) {
                $order->number = BusinessDay::nextOrderNumber($branch);
            }
            $order->version++;
            $order->save();
            $this->replaceLines($order, $lines);

            if ($voided !== []) {
                $this->createKot($order, $voided, $data['voidKotId'] ?? null, true);
            }

            if ($isNew && $order->type === 'delivery') {
                $notifyNew = $order;
            }

            return $order;
        });

        Live::orderChanged($order);
        if ($notifyNew !== null) {
            $channel = ['direct' => 'Direct', 'swiggy' => 'Swiggy', 'zomato' => 'Zomato'][$notifyNew->channel];
            Live::notify($notifyNew->branch, 'new_order', "New delivery order #{$notifyNew->number}", "{$channel} delivery".($notifyNew->customer_name !== '' ? " for {$notifyNew->customer_name}" : ''), '/orders');
        }

        return $this->respond($order, $order->wasRecentlyCreated ? 201 : 200);
    }

    /** DELETE /api/orders/{id}: remove an empty order that was never sent to the kitchen. */
    public function destroy(Request $request, string $id): Response
    {
        BranchAccess::ensureValidId($id);
        $removed = DB::transaction(function () use ($request, $id) {
            $order = Order::with(['kots', 'payments', 'branch'])->where('public_id', $id)->lockForUpdate()->first();
            if ($order === null) {
                return null; // Never saved, or already removed.
            }
            $this->authorizeBranch($request, $order);
            abort_if(! $order->isActive() || $order->kots->isNotEmpty() || $order->payments->isNotEmpty(), 409, "Order #{$order->number} has items sent to the kitchen or payments, so it cannot be removed.");
            $order->delete();

            return $order;
        });

        if ($removed !== null) {
            Live::orderRemoved($removed->branch, $removed->public_id);
        }

        return response()->noContent();
    }

    /** POST /api/orders/{id}/kots {id}: send the new items to the kitchen. */
    public function sendKot(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'string', 'regex:'.BranchAccess::ID_PATTERN]]);

        $order = DB::transaction(function () use ($request, $id, $data) {
            $order = $this->lockOrder($request, $id);
            // Sent twice (for example a retry): the ticket already exists.
            if (Kot::where('public_id', $data['id'])->exists()) {
                return $order;
            }
            $this->ensureActive($order);

            $items = [];
            foreach ($order->lines as $line) {
                if ($line->qty > $line->sent_qty) {
                    $items[] = [$line, $line->qty - $line->sent_qty];
                }
            }
            abort_if($items === [], 422, 'Nothing new to send to the kitchen.');

            $this->createKot($order, $items, $data['id'], false);
            foreach ($order->lines as $line) {
                $line->update(['sent_qty' => $line->qty]);
            }
            $order->held = false;
            $order->version++;
            $order->save();

            return $order;
        });

        Live::orderChanged($order);

        return $this->respond($order);
    }

    /** POST /api/orders/{id}/merge {sourceId}: move all items and KOTs of the source order into this order. */
    public function merge(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['sourceId' => ['required', 'string', 'regex:'.BranchAccess::ID_PATTERN]]);
        abort_if($data['sourceId'] === $id, 422, 'Pick another order to merge.');

        [$target, $source] = DB::transaction(function () use ($request, $id, $data) {
            // Lock both rows in id order so two merges can never wait for each other.
            $orders = Order::with(['lines', 'kots', 'payments', 'branch'])->whereIn('public_id', [$id, $data['sourceId']])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('public_id');
            $target = $orders->get($id);
            $source = $orders->get($data['sourceId']);
            abort_if($target === null || $source === null, 404, 'Order not found. Reload and try again.');
            $this->authorizeBranch($request, $target);
            abort_if($source->branch_id !== $target->branch_id, 422, 'Orders of different branches cannot be merged.');
            $this->ensureActive($target);
            $this->ensureActive($source);
            foreach ([$target, $source] as $o) {
                $blocker = match (true) {
                    $o->paidAmount() > 0 => 'has a payment',
                    $o->discount_kind !== null => 'has a discount',
                    $o->split_plan !== null => 'has a split bill',
                    default => null,
                };
                abort_if($blocker !== null, 422, "Order #{$o->number} {$blocker}, so it cannot be merged.");
            }

            // Same item with the same choices, note, price and tax class: add up, like sameConfiguration().
            $lines = $target->lines->map->toCartLine()->all();
            foreach ($source->lines->map->toCartLine() as $l) {
                $match = null;
                foreach ($lines as $i => $x) {
                    if ($this->sameConfiguration($x, $l)) {
                        $match = $i;
                        break;
                    }
                }
                if ($match !== null) {
                    $lines[$match]['qty'] += $l['qty'];
                    $lines[$match]['sentQty'] += $l['sentQty'];
                } else {
                    $lines[] = $l;
                }
            }
            $this->replaceLines($target, $lines);
            Kot::where('order_id', $source->id)->update(['order_id' => $target->id]);
            $target->update(['guests' => min($target->guests + $source->guests, 100), 'status' => 'open', 'version' => $target->version + 1]);

            $source->lines()->delete();
            $source->setRelation('lines', new Collection);
            $source->update([
                'status' => 'cancelled',
                'final_bill' => Billing::forOrder($source, []),
                'cancel_reason' => "Merged into order #{$target->number}",
                'version' => $source->version + 1,
            ]);

            return [$target, $source];
        });

        Live::orderChanged($source);
        Live::orderChanged($target);

        return response()->json(['data' => [
            'target' => OrderView::withPayments($target->fresh(Order::WITH)),
            'source' => OrderView::withPayments($source->fresh(Order::WITH)),
        ]]);
    }

    /** POST /api/orders/{id}/cancel {reason} */
    public function cancel(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $reason = trim($data['reason']);
        abort_if($reason === '', 422, 'Enter a reason to cancel the order.');

        $order = DB::transaction(function () use ($request, $id, $reason) {
            $order = $this->lockOrder($request, $id);
            $this->ensureActive($order);
            abort_if($order->paidAmount() > 0, 422, "Order #{$order->number} has payments. Refund them first, then cancel the order.");
            $order->update([
                'final_bill' => Billing::forOrder($order),
                'status' => 'cancelled',
                'cancel_reason' => $reason,
                'held' => false,
                'version' => $order->version + 1,
            ]);

            return $order;
        });

        Live::orderChanged($order);

        return $this->respond($order);
    }

    /** POST /api/orders/{id}/complete: close a fully paid order. */
    public function complete(Request $request, string $id): JsonResponse
    {
        $order = DB::transaction(function () use ($request, $id) {
            $order = $this->lockOrder($request, $id);
            if ($order->status === 'paid') {
                return $order; // Sent twice: already done.
            }
            $this->ensureActive($order);
            $bill = Billing::forOrder($order);
            abort_if($order->lines->isEmpty(), 422, 'The order has no items.');
            abort_if($order->paidAmount() < $bill['total'] - self::MONEY_EPSILON, 422, "Order #{$order->number} is not fully paid yet.");
            $order->update(['final_bill' => $bill, 'status' => 'paid', 'held' => false, 'version' => $order->version + 1]);

            return $order;
        });

        Live::orderChanged($order);

        return $this->respond($order);
    }

    /* -------------------------------------------------------------------------- */

    /**
     * Builds the new lines from the request.
     *
     * @param  list<array<string, mixed>>  $input
     * @return array{0: list<array<string, mixed>>, 1: list<array{0: OrderLine|array, 1: int}>} cart lines, and voided units per line
     */
    private function buildLines(Order $order, array $input): array
    {
        $existing = $order->lines->keyBy('public_id');
        $items = MenuItem::with(['taxClass', 'category', 'variants', 'addonGroups.options'])
            ->whereIn('public_id', collect($input)->pluck('itemId')->unique())->get()->keyBy('public_id');

        $lines = [];
        $voided = [];
        $kept = [];
        foreach ($input as $in) {
            $old = $existing->get($in['lineId']);
            $addonKey = collect($in['addons'])->pluck('optionId')->sort()->implode(',');
            $sameChoice = $old !== null && $old->item_public_id === $in['itemId']
                && $old->variant_id === ($in['variantId'] ?? $old->variant_id)
                && collect($old->addons)->pluck('optionId')->sort()->implode(',') === $addonKey;

            if ($sameChoice) {
                $line = $old->toCartLine();
            } else {
                if ($old !== null && $old->sent_qty > 0) {
                    abort(422, "{$old->name} was already sent to the kitchen and cannot be changed. Void it instead.");
                }
                $line = $this->lineFromMenu($items->get($in['itemId']), $in);
                $line['lineId'] = $in['lineId'];
            }

            $sent = $old?->sent_qty ?? 0;
            $line['qty'] = (int) $in['qty'];
            $line['note'] = trim((string) ($in['note'] ?? ''));
            if ($line['qty'] < $sent) {
                $voided[] = [$line, $sent - $line['qty']];
                $sent = $line['qty'];
            }
            $line['sentQty'] = $sent;
            $lines[] = $line;
            $kept[$in['lineId']] = true;
        }

        // A removed line that was already sent is a void of everything sent.
        foreach ($existing as $lineId => $old) {
            if (! isset($kept[$lineId]) && $old->sent_qty > 0) {
                $voided[] = [$old->toCartLine(), $old->sent_qty];
            }
        }

        return [$lines, $voided];
    }

    /** A new cart line priced from the menu, like buildLine() in the frontend. */
    private function lineFromMenu(?MenuItem $item, array $in): array
    {
        abort_if($item === null, 422, 'An item on this order is no longer on the menu. Reload and try again.');
        abort_unless($item->available, 422, "{$item->name} is sold out.");

        $variant = null;
        if ($item->variants->isNotEmpty()) {
            $variant = empty($in['variantId']) ? $item->variants->first() : $item->variants->firstWhere('public_id', $in['variantId']);
            abort_if($variant === null, 422, "Pick the size of {$item->name} again.");
        } else {
            abort_if(! empty($in['variantId']), 422, "Pick the size of {$item->name} again.");
        }

        $picked = collect($in['addons'])->groupBy('groupId')->map(fn ($g) => $g->pluck('optionId')->unique()->all());
        $known = $item->addonGroups->pluck('public_id')->all();
        abort_if($picked->keys()->diff($known)->isNotEmpty(), 422, "Pick the options of {$item->name} again.");

        $addons = [];
        foreach ($item->addonGroups as $group) {
            $chosen = $picked->get($group->public_id, []);
            $options = $group->options->whereIn('public_id', $chosen);
            abort_if(count($options) !== count($chosen), 422, "Pick the options of {$item->name} again.");
            abort_if(count($chosen) < $group->min || count($chosen) > $group->max, 422, "Pick {$group->name} for {$item->name} again.");
            foreach ($group->options as $opt) {
                if (in_array($opt->public_id, $chosen, true)) {
                    $addons[] = ['groupId' => $group->public_id, 'optionId' => $opt->public_id, 'name' => $opt->name, 'price' => (float) $opt->price];
                }
            }
        }

        $base = $variant !== null ? (float) $variant->price : (float) $item->price;

        return [
            'itemId' => $item->public_id,
            'name' => $item->name,
            'diet' => $item->diet,
            'variant' => $variant === null ? null : ['id' => $variant->public_id, 'name' => $variant->name],
            'addons' => $addons,
            'unitPrice' => $base + array_sum(array_column($addons, 'price')),
            'taxClassId' => $item->taxClass->public_id,
        ];
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function replaceLines(Order $order, array $lines): void
    {
        $order->lines()->delete();
        foreach (array_values($lines) as $i => $l) {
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
        $order->load('lines');
    }

    /**
     * Creates a kitchen ticket with the given quantity of each line.
     *
     * @param  list<array{0: OrderLine|array<string, mixed>, 1: int}>  $items
     */
    private function createKot(Order $order, array $items, ?string $publicId, bool $void): Kot
    {
        $itemIds = collect($items)->map(fn ($i) => $i[0] instanceof OrderLine ? $i[0]->item_public_id : $i[0]['itemId'])->unique();
        $categories = MenuItem::with('category')->whereIn('public_id', $itemIds)->get()
            ->mapWithKeys(fn (MenuItem $m) => [$m->public_id => $m->category?->public_id]);

        $kotItems = [];
        foreach ($items as [$line, $qty]) {
            $l = $line instanceof OrderLine ? $line->toCartLine() : $line;
            // Same as toKotItem() and stationFor() in the frontend: beverages go to the bar.
            $kotItems[] = array_filter([
                'itemId' => $l['itemId'],
                'name' => $l['name'],
                'variant' => $l['variant']['name'] ?? null,
                'addons' => array_column($l['addons'], 'name'),
                'qty' => $qty,
                'note' => $l['note'],
                'station' => ($categories[$l['itemId']] ?? null) === 'beverages' ? 'bar' : 'kitchen',
                'done' => false,
            ], fn ($v) => $v !== null);
        }

        $publicId = $publicId !== null && ! Kot::where('public_id', $publicId)->exists() ? $publicId : 'kot_'.strtolower((string) Str::ulid());

        return $order->kots()->create([
            'public_id' => $publicId,
            'number' => BusinessDay::nextKotNumber($order->branch),
            'status' => 'new',
            'priority' => $void,
            'is_void' => $void,
            'items' => $kotItems,
        ]);
    }

    private function sameConfiguration(array $a, array $b): bool
    {
        return $a['itemId'] === $b['itemId']
            && ($a['variant']['id'] ?? null) === ($b['variant']['id'] ?? null)
            && $a['note'] === $b['note']
            && abs($a['unitPrice'] - $b['unitPrice']) < self::MONEY_EPSILON
            && $a['taxClassId'] === $b['taxClassId']
            && collect($a['addons'])->pluck('optionId')->sort()->implode(',') === collect($b['addons'])->pluck('optionId')->sort()->implode(',');
    }

    /** @param  array{kind: string, value: float}  $discount */
    private function checkDiscountLimit(array $discount, array $lines): void
    {
        $max = (float) Setting::group('billing')['maxDiscountPercent'];
        $subtotal = Billing::round2(array_sum(array_map(fn ($l) => $l['unitPrice'] * $l['qty'], $lines)));
        $percent = $discount['kind'] === 'percent'
            ? $discount['value']
            : ($subtotal > 0 ? $discount['value'] / $subtotal * 100 : INF);
        abort_if($percent > $max + self::MONEY_EPSILON, 422, "Discounts can be up to {$max}% of the bill.");
    }

    private function lockOrder(Request $request, string $id): Order
    {
        BranchAccess::ensureValidId($id);
        $order = Order::with(['lines', 'payments', 'branch'])->where('public_id', $id)->lockForUpdate()->first();
        abort_if($order === null, 404, 'Order not found. Reload and try again.');
        $this->authorizeBranch($request, $order);

        return $order;
    }

    private function authorizeBranch(Request $request, Order $order): void
    {
        $user = $request->user();
        abort_if($user->role !== StaffRole::Owner && $order->branch_id !== $user->branch_id, 403, 'You can only work with your own branch.');
    }

    private function ensureActive(Order $order): void
    {
        abort_unless($order->isActive(), 409, "Order #{$order->number} is already closed. Reload to see it.");
    }

    private function respond(Order $order, int $status = 200): JsonResponse
    {
        return response()->json(['data' => OrderView::withPayments($order->fresh(Order::WITH))], $status);
    }
}
