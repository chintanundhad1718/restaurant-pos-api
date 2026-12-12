<?php

namespace Database\Seeders;

use App\Models\Attendance;
use App\Models\Branch;
use App\Models\CashShift;
use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\LoyaltyEntry;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Inventory, customers, loyalty, clock records and the open cash shift: the same sample data as
 * src/data/backoffice.ts in the frontend. Inventory and clock records belong to
 * the Koramangala branch.
 *
 * Each part only runs when it is still empty, so real records are never touched.
 */
class BackofficeSeeder extends Seeder
{
    public function run(): void
    {
        $branch = Branch::where('public_id', 'br_kor')->first();
        if ($branch === null) {
            return;
        }

        DB::transaction(function () use ($branch) {
            $this->joinDates();
            if (! Supplier::where('branch_id', $branch->id)->exists()) {
                $this->inventory($branch);
            }
            if (! Customer::exists()) {
                $this->customers();
            }
            if (! Attendance::where('branch_id', $branch->id)->exists()) {
                $this->attendance($branch);
            }
            // Same as the frontend sample: the POS-01 drawer opened at 9:00 AM with 5,000 rupees.
            if (! CashShift::where('branch_id', $branch->id)->exists()) {
                CashShift::create([
                    'branch_id' => $branch->id,
                    'terminal' => 'POS-01',
                    'opening_cash' => 5000,
                    'started_at' => $this->todayAt(9),
                    'started_by' => User::where('staff_code', 'stf_104')->value('id'),
                ]);
            }
        });
    }

    /** Local time today, for example todayAt(9, 30) is 9:30 AM in the restaurant time zone. */
    private function todayAt(int $h, int $m = 0): Carbon
    {
        return Carbon::now(config('pos.timezone'))->setTime($h, $m)->utc();
    }

    private function daysAgo(int $days, int $h = 10): Carbon
    {
        return Carbon::now(config('pos.timezone'))->subDays($days)->setTime($h, 0)->utc();
    }

    private function joinDates(): void
    {
        $joined = ['stf_101' => 1460, 'stf_102' => 980, 'stf_104' => 410, 'stf_105' => 120, 'stf_201' => 300, 'stf_202' => 250, 'stf_203' => 190, 'stf_204' => 75, 'stf_301' => 700, 'stf_302' => 520, 'stf_303' => 60];
        foreach ($joined as $code => $days) {
            User::where('staff_code', $code)->whereNull('joined_on')
                ->update(['joined_on' => Carbon::now(config('pos.timezone'))->subDays($days)->toDateString()]);
        }
    }

    private function inventory(Branch $branch): void
    {
        $suppliers = [
            ['sup_1', 'Nandini Dairy Distributors', 'Ravi Kumar', '98451 22001', 'orders@nandinidist.example', '29AAACN1234B1Z2', 'Milk, paneer, curd, butter, cream', 1],
            ['sup_2', 'Fresh Fields Produce', 'Lakshmi Devi', '99000 45120', 'sales@freshfields.example', '29AAFCF5678K1Z9', 'Vegetables, herbs, fruit', 1],
            ['sup_3', 'Coastal Meats & Seafood', 'Imran Sheikh', '98860 77231', 'imran@coastalmeats.example', '29AAGCC4321M1Z4', 'Chicken, mutton, fish', 1],
            ['sup_4', 'Metro Wholesale', 'Accounts desk', '080 4567 8900', 'b2b@metro.example', '29AABCM9876Q1Z1', 'Rice, flour, oil, spices, beverages', 2],
            ['sup_5', 'GreenPack Solutions', 'Sunil Rao', '97400 11882', 'hello@greenpack.example', '29AAICG1122P1Z7', 'Takeaway boxes, bags, cutlery', 4],
        ];
        $supplierNames = [];
        foreach ($suppliers as [$id, $name, $contact, $phone, $email, $gstin, $supplies, $lead]) {
            Supplier::create([
                'branch_id' => $branch->id, 'public_id' => $id, 'name' => $name, 'contact_person' => $contact, 'phone' => $phone,
                'email' => $email, 'gstin' => $gstin, 'supplies' => $supplies, 'lead_time_days' => $lead,
            ]);
            $supplierNames[$id] = $name;
        }

        $ingredients = [
            ['ing_paneer', 'Paneer', 'Dairy', 'kg', 2.5, 5, 380, 'sup_1'],
            ['ing_milk', 'Full cream milk', 'Dairy', 'L', 18, 10, 64, 'sup_1'],
            ['ing_butter', 'Butter (unsalted)', 'Dairy', 'kg', 3.2, 2, 520, 'sup_1'],
            ['ing_cream', 'Fresh cream', 'Dairy', 'L', 1.5, 3, 240, 'sup_1'],
            ['ing_curd', 'Curd', 'Dairy', 'kg', 6, 4, 90, 'sup_1'],
            ['ing_mozz', 'Mozzarella', 'Dairy', 'kg', 4, 3, 560, 'sup_1'],
            ['ing_onion', 'Onion', 'Vegetables', 'kg', 22, 15, 38, 'sup_2'],
            ['ing_tomato', 'Tomato', 'Vegetables', 'kg', 14, 12, 32, 'sup_2'],
            ['ing_capsicum', 'Capsicum', 'Vegetables', 'kg', 3, 4, 80, 'sup_2'],
            ['ing_spinach', 'Spinach', 'Vegetables', 'kg', 0, 3, 60, 'sup_2'],
            ['ing_ginger', 'Ginger-garlic paste', 'Vegetables', 'kg', 2.8, 2, 150, 'sup_2'],
            ['ing_chicken', 'Chicken (boneless)', 'Meat & Seafood', 'kg', 11, 8, 290, 'sup_3'],
            ['ing_mutton', 'Mutton (curry cut)', 'Meat & Seafood', 'kg', 3.5, 4, 780, 'sup_3'],
            ['ing_basa', 'Basa fillet', 'Meat & Seafood', 'kg', 0, 2, 420, 'sup_3'],
            ['ing_basmati', 'Basmati rice', 'Grains & Flour', 'kg', 42, 20, 115, 'sup_4'],
            ['ing_maida', 'Maida', 'Grains & Flour', 'kg', 25, 15, 42, 'sup_4'],
            ['ing_atta', 'Whole wheat atta', 'Grains & Flour', 'kg', 18, 15, 48, 'sup_4'],
            ['ing_oil', 'Sunflower oil', 'Spices & Oils', 'L', 30, 20, 155, 'sup_4'],
            ['ing_garam', 'Garam masala', 'Spices & Oils', 'kg', 1.2, 1, 640, 'sup_4'],
            ['ing_saffron', 'Saffron', 'Spices & Oils', 'g', 6, 5, 320, 'sup_4'],
            ['ing_coke', 'Coca-Cola 300 ml can', 'Beverages', 'pcs', 36, 48, 28, 'sup_4'],
            ['ing_water', 'Packaged water 1 L', 'Beverages', 'pcs', 60, 48, 12, 'sup_4'],
            ['ing_coffee', 'Filter coffee powder', 'Beverages', 'kg', 2.4, 2, 720, 'sup_4'],
            ['ing_box', 'Takeaway box (750 ml)', 'Packaging', 'pcs', 140, 200, 9, 'sup_5'],
            ['ing_bag', 'Paper carry bag', 'Packaging', 'pcs', 310, 150, 6, 'sup_5'],
        ];
        $info = [];
        foreach ($ingredients as [$id, $name, $category, $unit, $stock, $reorder, $cost, $supplier]) {
            Ingredient::create([
                'branch_id' => $branch->id, 'public_id' => $id, 'name' => $name, 'category' => $category, 'unit' => $unit,
                'stock' => $stock, 'reorder_level' => $reorder, 'cost_per_unit' => $cost, 'supplier_public_id' => $supplier,
            ]);
            $info[$id] = [$name, $unit];
        }

        $movements = [
            ['mv_1', 'ing_paneer', -1.5, 'usage', 'Lunch service', $this->todayAt(15, 10), 'Chef Arun'],
            ['mv_2', 'ing_spinach', -0.8, 'wastage', 'Wilted, not usable', $this->todayAt(11, 20), 'Chef Arun'],
            ['mv_3', 'ing_chicken', 10, 'purchase', 'PO-0412', $this->todayAt(9, 30), 'Priya Nair'],
            ['mv_4', 'ing_onion', 20, 'purchase', 'PO-0411', $this->todayAt(9, 15), 'Priya Nair'],
            ['mv_5', 'ing_coke', -12, 'correction', 'Count after audit', $this->daysAgo(1, 22), 'Manoj Shetty'],
        ];
        foreach ($movements as [$id, $ing, $change, $reason, $note, $at, $by]) {
            StockMovement::create([
                'branch_id' => $branch->id, 'public_id' => $id, 'ingredient_public_id' => $ing, 'name' => $info[$ing][0], 'unit' => $info[$ing][1],
                'change' => $change, 'reason' => $reason, 'note' => $note, 'by_name' => $by, 'at' => $at,
            ]);
        }

        $purchases = [
            ['po_412', 412, 'sup_3', 'CMS/24/8812', $this->todayAt(9, 30), [['ing_chicken', 10, 290]], 0, 'Priya Nair'],
            ['po_411', 411, 'sup_2', 'FF-30981', $this->todayAt(9, 15), [['ing_onion', 20, 38], ['ing_tomato', 10, 32]], 0, 'Priya Nair'],
            ['po_410', 410, 'sup_4', 'MW-INV-77120', $this->daysAgo(1, 16), [['ing_basmati', 25, 115], ['ing_oil', 15, 155], ['ing_coke', 48, 28]], 5, 'Manoj Shetty'],
            ['po_409', 409, 'sup_1', 'NDD/1187', $this->daysAgo(2, 8), [['ing_paneer', 8, 380], ['ing_milk', 30, 64]], 5, 'Manoj Shetty'],
            ['po_408', 408, 'sup_5', 'GPS-2291', $this->daysAgo(5, 12), [['ing_box', 500, 9], ['ing_bag', 300, 6]], 18, 'Manoj Shetty'],
        ];
        foreach ($purchases as [$id, $number, $supplier, $invoice, $date, $lines, $gst, $by]) {
            Purchase::create([
                'branch_id' => $branch->id, 'public_id' => $id, 'number' => $number, 'supplier_public_id' => $supplier,
                'supplier_name' => $supplierNames[$supplier], 'invoice_no' => $invoice, 'date' => $date,
                'lines' => array_map(fn ($l) => ['ingredientId' => $l[0], 'name' => $info[$l[0]][0], 'qty' => $l[1], 'rate' => $l[2]], $lines),
                'gst_rate' => $gst, 'received_by' => $by,
            ]);
        }
    }

    private function customers(): void
    {
        $customers = [
            ['cus_1', 'Arjun Menon', '98860 33421', 'arjun.m@example.com', 14, 18640, 186, 6, ['Regular'], 'Prefers filter coffee without sugar.'],
            ['cus_2', 'Kavya S.', '90080 51177', 'kavya.s@example.com', 8, 9320, 93, 11, ['Delivery'], ''],
            ['cus_3', 'Rohan Kapoor', '98450 12345', 'rohan.k@example.com', 22, 41210, 412, 3, ['VIP', 'Regular'], 'Birthday in March. Likes the corner table T7.'],
            ['cus_4', 'Mehta family', '99860 44120', '', 5, 12880, 128, 24, ['Family'], 'Needs a high chair for a toddler.'],
            ['cus_5', 'Neha Gupta', '97311 20456', 'neha.g@example.com', 3, 2140, 21, 40, [], ''],
            ['cus_6', 'Farah Khan', '96866 77001', 'farah.k@example.com', 11, 15730, 157, 9, ['Regular'], 'Jain food only.'],
            ['cus_7', 'Siddharth Rao', '98455 90210', '', 1, 860, 8, 65, [], ''],
            ['cus_8', 'Meera Iyer', '99459 31313', 'meera.i@example.com', 17, 26450, 264, 2, ['VIP'], 'Allergic to peanuts.'],
        ];
        $ids = [];
        foreach ($customers as [$id, $name, $phone, $email, $visits, $spend, $points, $lastDays, $tags, $notes]) {
            $customer = new Customer([
                'public_id' => $id, 'name' => $name, 'phone' => $phone, 'phone_key' => Customer::phoneKey($phone), 'email' => $email,
                'notes' => $notes, 'tags' => $tags, 'loyalty_points' => $points, 'past_visits' => $visits, 'past_spend' => $spend,
                'last_visit' => $this->daysAgo($lastDays, 20),
            ]);
            $customer->created_at = $this->daysAgo($lastDays + $visits * 9, 19);
            $customer->save();
            $ids[$id] = $customer->id;
        }

        $entries = [
            ['ly_1', 'cus_3', 41, 'Earned on bill #0988', $this->daysAgo(3, 21)],
            ['ly_2', 'cus_3', -100, 'Redeemed for dessert', $this->daysAgo(10, 21)],
            ['ly_3', 'cus_1', 12, 'Earned on bill #0961', $this->daysAgo(6, 13)],
            ['ly_4', 'cus_8', 50, 'Goodwill for late order', $this->daysAgo(2, 20)],
        ];
        foreach ($entries as [$id, $customer, $points, $reason, $at]) {
            LoyaltyEntry::create(['customer_id' => $ids[$customer], 'public_id' => $id, 'points' => $points, 'reason' => $reason, 'at' => $at]);
        }
    }

    private function attendance(Branch $branch): void
    {
        $users = User::pluck('id', 'staff_code');
        $shifts = [
            ['sh_1', 'stf_104', [9, 0], null],
            ['sh_2', 'stf_102', [10, 0], null],
            ['sh_3', 'stf_201', [11, 0], null],
            ['sh_4', 'stf_202', [11, 5], null],
            ['sh_5', 'stf_203', [11, 0], null],
            ['sh_6', 'stf_204', [12, 30], null],
            ['sh_7', 'stf_301', [10, 30], null],
            ['sh_8', 'stf_302', [7, 0], [13, 0]],
            ['sh_9', 'stf_105', [7, 0], [11, 0]],
        ];
        foreach ($shifts as [$id, $code, $in, $out]) {
            if (! isset($users[$code])) {
                continue;
            }
            Attendance::create([
                'public_id' => $id, 'user_id' => $users[$code], 'branch_id' => $branch->id,
                'clock_in' => $this->todayAt(...$in),
                'clock_out' => $out === null ? null : $this->todayAt(...$out),
            ]);
        }
    }
}
