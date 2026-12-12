<?php

namespace App\Support;

use App\Enums\StaffRole;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\LoyaltyEntry;
use App\Models\Purchase;
use App\Models\RolePermission;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Back office records in the shapes of src/types/backoffice.ts.
 *
 * snapshot() only includes what the staff member may see: inventory needs
 * inventory.edit, customers need pos.billing, employees and clock records need
 * staff.manage. Every write answers with a new snapshot, so the screen always
 * shows what the server saved.
 */
class BackofficeView
{
    /** How much history is sent to the screens. */
    public const MOVEMENT_LIMIT = 300;

    public const PURCHASE_LIMIT = 100;

    public const LOYALTY_LIMIT = 500;

    public const ATTENDANCE_DAYS = 14;

    /** @return array<string, mixed> */
    public static function snapshot(User $user, Branch $branch): array
    {
        $data = ['branch' => $branch->public_id, 'rolePermissions' => self::rolePermissions()];

        if ($user->hasPermission('inventory.edit')) {
            $data['ingredients'] = Ingredient::where('branch_id', $branch->id)->orderBy('name')->get()->map(fn ($i) => self::ingredient($i))->values();
            $data['suppliers'] = Supplier::where('branch_id', $branch->id)->orderBy('name')->get()->map(fn ($s) => self::supplier($s))->values();
            $data['movements'] = StockMovement::where('branch_id', $branch->id)->orderByDesc('at')->orderByDesc('id')
                ->limit(self::MOVEMENT_LIMIT)->get()->map(fn ($m) => self::movement($m))->values();
            $data['purchases'] = Purchase::where('branch_id', $branch->id)->orderByDesc('date')->orderByDesc('number')
                ->limit(self::PURCHASE_LIMIT)->get()->map(fn ($p) => self::purchase($p))->values();
        }

        if ($user->hasPermission('pos.billing')) {
            $data['customers'] = Customer::orderBy('name')->get()->map(fn ($c) => self::customer($c))->values();
            $data['loyalty'] = LoyaltyEntry::with('customer:id,public_id')->orderByDesc('at')->orderByDesc('id')
                ->limit(self::LOYALTY_LIMIT)->get()->map(fn ($l) => self::loyalty($l))->values();
        }

        if ($user->hasPermission('staff.manage')) {
            $data['employees'] = User::orderBy('staff_code')->get()->map(fn ($u) => self::employee($u))->values();
            $since = Carbon::now()->subDays(self::ATTENDANCE_DAYS);
            $data['shifts'] = Attendance::with('user:id,staff_code')
                ->where('branch_id', $branch->id)
                ->where(fn ($q) => $q->whereNull('clock_out')->orWhere('clock_in', '>=', $since))
                ->orderBy('clock_in')->get()
                ->map(fn (Attendance $a) => [
                    'id' => $a->public_id,
                    'employeeId' => $a->user->staff_code,
                    'clockIn' => OrderView::time($a->clock_in),
                    'clockOut' => OrderView::time($a->clock_out),
                ])->values();
        }

        return $data;
    }

    /**
     * Permissions of every role. The owner always has all of them.
     *
     * @return array<string, list<string>>
     */
    public static function rolePermissions(): array
    {
        $saved = RolePermission::orderBy('id')->get()->groupBy('role');
        $all = array_keys(config('pos.permissions'));
        $out = [];
        foreach (StaffRole::cases() as $role) {
            $out[$role->value] = $role === StaffRole::Owner
                ? $all
                : array_values(array_intersect($all, $saved->get($role->value, collect())->pluck('permission')->all()));
        }

        return $out;
    }

    public static function ingredient(Ingredient $i): array
    {
        return [
            'id' => $i->public_id,
            'name' => $i->name,
            'category' => $i->category,
            'unit' => $i->unit,
            'stock' => $i->stock,
            'reorderLevel' => $i->reorder_level,
            'costPerUnit' => $i->cost_per_unit,
            'supplierId' => $i->supplier_public_id,
        ];
    }

    public static function supplier(Supplier $s): array
    {
        return [
            'id' => $s->public_id,
            'name' => $s->name,
            'contactPerson' => $s->contact_person,
            'phone' => $s->phone,
            'email' => $s->email,
            'gstin' => $s->gstin,
            'supplies' => $s->supplies,
            'leadTimeDays' => $s->lead_time_days,
        ];
    }

    public static function movement(StockMovement $m): array
    {
        return [
            'id' => $m->public_id,
            'ingredientId' => $m->ingredient_public_id,
            'name' => $m->name,
            'unit' => $m->unit,
            'change' => $m->change,
            'reason' => $m->reason,
            'note' => $m->note,
            'at' => OrderView::time($m->at),
            'by' => $m->by_name,
        ];
    }

    public static function purchase(Purchase $p): array
    {
        return [
            'id' => $p->public_id,
            'number' => self::poNumber($p->number),
            'supplierId' => $p->supplier_public_id,
            'supplierName' => $p->supplier_name,
            'invoiceNo' => $p->invoice_no,
            'date' => OrderView::time($p->date),
            'lines' => $p->lines,
            'gstRate' => $p->gst_rate,
            'receivedBy' => $p->received_by,
        ];
    }

    public static function poNumber(int $number): string
    {
        return 'PO-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    public static function customer(Customer $c): array
    {
        return [
            'id' => $c->public_id,
            'name' => $c->name,
            'phone' => $c->phone,
            'email' => $c->email,
            'notes' => $c->notes,
            'tags' => $c->tags,
            'loyaltyPoints' => $c->loyalty_points,
            'pastVisits' => $c->past_visits,
            'pastSpend' => $c->past_spend,
            'lastVisit' => OrderView::time($c->last_visit),
            'createdAt' => OrderView::time($c->created_at),
        ];
    }

    public static function loyalty(LoyaltyEntry $l): array
    {
        return [
            'id' => $l->public_id,
            'customerId' => $l->customer->public_id,
            'points' => $l->points,
            'reason' => $l->reason,
            'at' => OrderView::time($l->at),
        ];
    }

    public static function employee(User $u): array
    {
        return [
            'id' => $u->staff_code,
            'name' => $u->name,
            'initials' => $u->initials(),
            'role' => $u->role->value,
            'phone' => self::phone((string) $u->phone),
            'email' => $u->email,
            'active' => $u->is_active,
            'joinedOn' => $u->joined_on?->copy()->setTime(10, 0)->toIso8601ZuluString('millisecond')
                ?? OrderView::time($u->created_at),
        ];
    }

    /** 9845000101 is shown as 98450 00101, like the frontend sample data. */
    public static function phone(string $digits): string
    {
        return strlen($digits) === 10 ? substr($digits, 0, 5).' '.substr($digits, 5) : $digits;
    }
}
