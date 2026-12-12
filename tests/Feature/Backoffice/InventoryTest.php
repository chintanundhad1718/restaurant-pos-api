<?php

namespace Tests\Feature\Backoffice;

use App\Enums\StaffRole;
use App\Models\Ingredient;
use App\Models\PosNotification;
use App\Models\Purchase;
use App\Models\StockMovement;

class InventoryTest extends BackofficeTestCase
{
    private function ingredient(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Cashew nuts', 'category' => 'Spices & Oils', 'unit' => 'kg', 'stock' => 4,
            'reorderLevel' => 1, 'costPerUnit' => 900, 'supplierId' => 'sup_4',
        ], $overrides);
    }

    private function stock(string $id): float
    {
        return Ingredient::where('public_id', $id)->value('stock');
    }

    public function test_the_snapshot_only_has_what_the_role_may_see(): void
    {
        $this->as(StaffRole::Chef)->getJson('/api/backoffice')->assertOk()
            ->assertJsonCount(25, 'data.ingredients')->assertJsonCount(5, 'data.purchases')
            ->assertJsonMissingPath('data.customers')->assertJsonMissingPath('data.employees')
            ->assertJsonPath('data.purchases.0.number', 'PO-0412')
            ->assertJsonPath('data.rolePermissions.chef', ['kitchen.view', 'inventory.edit']);

        $this->as(StaffRole::Waiter)->getJson('/api/backoffice')->assertOk()
            ->assertJsonMissingPath('data.ingredients')->assertJsonCount(8, 'data.customers');
    }

    public function test_a_new_ingredient_logs_its_opening_stock(): void
    {
        $this->as(StaffRole::Chef)->putJson('/api/inventory/ingredients/ing_cashew', $this->ingredient())->assertCreated();
        $this->assertSame(4.0, $this->stock('ing_cashew'));
        $this->assertSame(4.0, StockMovement::where('ingredient_public_id', 'ing_cashew')->sum('change') + 0.0);

        // Editing never changes stock; that needs Adjust stock.
        $this->putJson('/api/inventory/ingredients/ing_cashew', $this->ingredient(['stock' => 50, 'costPerUnit' => 950]))->assertOk();
        $this->assertSame(4.0, $this->stock('ing_cashew'));

        $this->putJson('/api/inventory/ingredients/ing_other', $this->ingredient(['name' => 'PANEER']))->assertStatus(422)
            ->assertJsonPath('errors.name.0', 'This ingredient already exists.');
        $this->putJson('/api/inventory/ingredients/ing_other', $this->ingredient(['supplierId' => 'sup_x']))->assertStatus(422);
    }

    public function test_stock_cannot_go_below_zero_and_a_retry_counts_once(): void
    {
        $this->as(StaffRole::Manager);
        $adjust = fn (float $change, string $id = 'mv_t1') => $this->postJson('/api/inventory/ingredients/ing_onion/adjust', ['id' => $id, 'change' => $change, 'reason' => 'usage', 'note' => 'Dinner']);

        $adjust(-30)->assertStatus(422)->assertJsonPath('message', 'Only 22 kg in stock.');
        $adjust(-2.5)->assertOk();
        $this->assertDatabaseHas('stock_movements', ['public_id' => 'mv_t1', 'change' => -2.5, 'reason' => 'usage', 'by_name' => auth()->user()->name]);
        $adjust(-2.5)->assertOk();
        $this->assertSame(19.5, $this->stock('ing_onion'));
        $this->postJson('/api/inventory/ingredients/ing_onion/adjust', ['id' => 'mv_t2', 'change' => 5, 'reason' => 'gift'])->assertStatus(422);
        // Bought without a PO adds stock with the purchase reason.
        $this->postJson('/api/inventory/ingredients/ing_onion/adjust', ['id' => 'mv_t3', 'change' => 5, 'reason' => 'purchase'])->assertOk();
        $this->assertSame(24.5, $this->stock('ing_onion'));
    }

    public function test_falling_to_the_reorder_level_tells_the_branch_once(): void
    {
        $this->as(StaffRole::Chef);
        $this->postJson('/api/inventory/ingredients/ing_chicken/adjust', ['id' => 'mv_a', 'change' => -2, 'reason' => 'usage'])->assertOk();
        $this->assertSame(0, PosNotification::count());
        $this->postJson('/api/inventory/ingredients/ing_chicken/adjust', ['id' => 'mv_b', 'change' => -1.5, 'reason' => 'usage'])->assertOk();
        $this->postJson('/api/inventory/ingredients/ing_chicken/adjust', ['id' => 'mv_c', 'change' => -1, 'reason' => 'wastage'])->assertOk();

        $this->assertSame(1, PosNotification::count());
        $this->assertSame('Low stock: Chicken (boneless)', PosNotification::first()->title);
        $this->assertSame('7.5 kg left. Reorder level is 8 kg.', PosNotification::first()->message);
    }

    public function test_a_purchase_adds_stock_updates_cost_and_gets_the_next_number(): void
    {
        $this->as(StaffRole::Manager);
        $body = ['id' => 'po_t1', 'supplierId' => 'sup_1', 'invoiceNo' => 'NDD/2001', 'gstRate' => 5, 'lines' => [
            ['ingredientId' => 'ing_paneer', 'qty' => 6, 'rate' => 395],
            ['ingredientId' => 'ing_cream', 'qty' => 2.5, 'rate' => 250],
        ]];

        $this->postJson('/api/inventory/purchases', $body)->assertCreated()->assertJsonPath('number', 'PO-0413')
            ->assertJsonPath('data.purchases.0.supplierName', 'Nandini Dairy Distributors')
            ->assertJsonPath('data.purchases.0.lines.0.name', 'Paneer')
            ->assertJsonPath('data.purchases.0.receivedBy', auth()->user()->name);
        $this->postJson('/api/inventory/purchases', $body)->assertOk()->assertJsonPath('number', 'PO-0413');

        $this->assertSame(8.5, $this->stock('ing_paneer'));
        $this->assertSame(4.0, $this->stock('ing_cream'));
        $this->assertSame(395.0, Ingredient::where('public_id', 'ing_paneer')->value('cost_per_unit'));
        $this->assertSame(2, StockMovement::where('note', 'PO-0413')->count());

        $dup = $body;
        $dup['id'] = 'po_t2';
        $dup['lines'][1]['ingredientId'] = 'ing_paneer';
        $this->postJson('/api/inventory/purchases', $dup)->assertStatus(422)->assertJsonValidationErrors('lines.1.ingredientId');
        $dup['lines'] = [['ingredientId' => 'ing_paneer', 'qty' => 0, 'rate' => 395]];
        $this->postJson('/api/inventory/purchases', $dup)->assertStatus(422);
    }

    public function test_the_invoice_number_can_be_made_by_the_server(): void
    {
        $this->as(StaffRole::Manager);
        $lines = [['ingredientId' => 'ing_paneer', 'qty' => 2, 'rate' => 390]];

        // Manual mode still needs a number.
        $this->postJson('/api/inventory/purchases', ['id' => 'po_a0', 'supplierId' => 'sup_1', 'gstRate' => 5, 'lines' => $lines])
            ->assertStatus(422)->assertJsonValidationErrors(['invoiceNo' => 'Enter the supplier invoice number.']);

        // Auto mode ignores any number sent and builds one from the date and the PO number.
        $date = '2026-12-09T20:00:00Z'; // 10 Dec in India, so the restaurant date is used, not the UTC date.
        $this->postJson('/api/inventory/purchases', ['id' => 'po_a1', 'supplierId' => 'sup_1', 'autoInvoice' => true, 'invoiceNo' => 'typed', 'date' => $date, 'gstRate' => 5, 'lines' => $lines])
            ->assertCreated()->assertJsonPath('number', 'PO-0413');
        $this->postJson('/api/inventory/purchases', ['id' => 'po_a2', 'supplierId' => 'sup_1', 'autoInvoice' => true, 'date' => $date, 'gstRate' => 5, 'lines' => $lines])
            ->assertCreated()->assertJsonPath('number', 'PO-0414');
        $this->assertSame('INV-20261210-0413', Purchase::where('public_id', 'po_a1')->value('invoice_no'));
        $this->assertSame('INV-20261210-0414', Purchase::where('public_id', 'po_a2')->value('invoice_no'));

        // A retry of the same purchase keeps its first number.
        $this->postJson('/api/inventory/purchases', ['id' => 'po_a1', 'supplierId' => 'sup_1', 'autoInvoice' => true, 'gstRate' => 5, 'lines' => $lines])
            ->assertOk()->assertJsonPath('number', 'PO-0413');
        $this->assertSame(1, Purchase::where('invoice_no', 'INV-20261210-0413')->count());
    }

    public function test_suppliers_are_validated_and_can_be_removed(): void
    {
        $this->as(StaffRole::Manager);
        $supplier = ['name' => 'Hopcoms', 'contactPerson' => 'Desk', 'phone' => '080 2222 3333', 'email' => '', 'gstin' => '29ABCDE1234F1Z5', 'supplies' => 'Fruit', 'leadTimeDays' => 1];
        $this->putJson('/api/inventory/suppliers/sup_t', $supplier)->assertCreated()->assertJsonCount(6, 'data.suppliers');
        $this->putJson('/api/inventory/suppliers/sup_t', ['gstin' => 'BAD'] + $supplier)->assertStatus(422)->assertJsonPath('errors.gstin.0', 'GSTIN should look like 29ABCDE1234F1Z5.');
        $this->putJson('/api/inventory/suppliers/sup_t', ['phone' => '12'] + $supplier)->assertStatus(422)->assertJsonPath('errors.phone.0', 'Enter a valid phone number.');
        $this->deleteJson('/api/inventory/suppliers/sup_t')->assertOk()->assertJsonCount(5, 'data.suppliers');
        $this->deleteJson('/api/inventory/suppliers/sup_5')->assertStatus(409)
            ->assertJsonPath('message', 'GreenPack Solutions is still the supplier of 2 ingredient(s). Change their supplier first.');
    }

    public function test_staff_without_inventory_permission_or_branch_are_refused(): void
    {
        $this->as(StaffRole::Waiter)->postJson('/api/inventory/ingredients/ing_onion/adjust', ['id' => 'mv_w', 'change' => -1, 'reason' => 'usage'])->assertForbidden();
        $this->as(StaffRole::Manager, $this->otherBranch())->getJson('/api/backoffice?branchId=br_kor')->assertForbidden();
        // Inventory is per branch: the other branch starts empty.
        $this->getJson('/api/backoffice')->assertOk()->assertJsonCount(0, 'data.ingredients');
        $this->assertSame(22.0, $this->stock('ing_onion'));
    }
}
