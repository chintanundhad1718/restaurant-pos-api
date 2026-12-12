<?php

namespace Tests\Feature\Catalog;

use App\Enums\StaffRole;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Printer;
use App\Models\Setting;

class SettingsWriteTest extends CatalogTestCase
{
    private function billing(array $override = []): array
    {
        return $override + Setting::group('billing');
    }

    public function test_owner_saves_billing_and_the_catalog_shows_it(): void
    {
        $this->as(StaffRole::Owner)
            ->putJson('/api/settings/billing', $this->billing(['serviceChargePercent' => 10, 'serviceChargeDefault' => true]))
            ->assertOk()
            ->assertJsonPath('data.serviceChargePercent', 10)
            ->assertJsonPath('data.serviceChargeDefault', true);

        $this->getJson('/api/catalog')->assertJsonPath('data.billing.serviceChargePercent', 10);
    }

    public function test_billing_is_validated(): void
    {
        $this->as(StaffRole::Owner)
            ->putJson('/api/settings/billing', $this->billing(['maxDiscountPercent' => 150]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('maxDiscountPercent');
    }

    public function test_manager_cannot_change_settings(): void
    {
        // Managers do not have settings.edit by default.
        $this->as(StaffRole::Manager)->putJson('/api/settings/billing', $this->billing())->assertStatus(403);
        $this->putJson('/api/tax-classes/gst_5', ['name' => 'GST', 'rate' => 5, 'inclusive' => false, 'hsnSac' => '996331'])->assertStatus(403);
    }

    public function test_restaurant_profile_checks_gstin_and_keeps_empty_text(): void
    {
        $profile = Setting::group('restaurant');
        $this->as(StaffRole::Owner);

        $this->putJson('/api/settings/restaurant', ['gstin' => '29ABCDE1234F1Z'] + $profile)
            ->assertStatus(422)
            ->assertJsonPath('errors.gstin.0', 'Enter a valid 15 character GSTIN.');

        $this->putJson('/api/settings/restaurant', ['phone' => '', 'name' => 'Saffron Table Indiranagar'] + $profile)
            ->assertOk()
            ->assertJsonPath('data.phone', '')
            ->assertJsonPath('data.name', 'Saffron Table Indiranagar');
    }

    public function test_receipt_settings(): void
    {
        $this->as(StaffRole::Owner)
            ->putJson('/api/settings/receipt', ['header' => 'Welcome', 'footer' => '', 'showGstin' => false, 'showWaiter' => true, 'showHsn' => true, 'paperWidth' => '58'])
            ->assertOk()
            ->assertJsonPath('data.paperWidth', '58')
            ->assertJsonPath('data.showGstin', false)
            ->assertJsonPath('data.footer', '');
    }

    public function test_unknown_settings_group_is_404(): void
    {
        $this->as(StaffRole::Owner)->putJson('/api/settings/secret', [])->assertStatus(404);
    }

    public function test_tax_class_create_update_and_delete_rules(): void
    {
        $this->as(StaffRole::Owner);
        $tax = ['name' => 'GST 18%', 'rate' => 18, 'inclusive' => false, 'hsnSac' => '996331'];

        $this->putJson('/api/tax-classes/tax_new', $tax)->assertCreated()->assertJsonPath('data.id', 'tax_new');
        $this->putJson('/api/tax-classes/tax_new', ['rate' => 12] + $tax)->assertOk()->assertJsonPath('data.rate', 12);
        $this->putJson('/api/tax-classes/tax_new', ['hsnSac' => '12345'] + $tax)->assertStatus(422)->assertJsonValidationErrors('hsnSac');

        $this->deleteJson('/api/tax-classes/gst_5')->assertStatus(422);
        $this->deleteJson('/api/tax-classes/tax_new')->assertNoContent();
        $this->deleteJson('/api/tax-classes/tax_new')->assertNotFound();
    }

    public function test_branch_create_gets_a_floor_and_delete_rules(): void
    {
        $this->as(StaffRole::Owner);

        $this->putJson('/api/branches/br_new', ['name' => 'Whitefield', 'city' => 'Bengaluru', 'code' => 'BLR-WF'])
            ->assertCreated()
            ->assertJsonPath('data.id', 'br_new');
        $this->getJson('/api/catalog?branch=br_new')->assertJsonPath('data.floors.0.id', 'ground')->assertJsonCount(0, 'data.tables');

        $this->putJson('/api/branches/br_new2', ['name' => 'Other', 'city' => 'Pune', 'code' => 'BLR-WF'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'This code is already used.');

        $this->deleteJson('/api/branches/br_kor')->assertStatus(422); // own branch

        $ind = Branch::where('public_id', 'br_ind')->first();
        $this->deleteJson('/api/branches/br_ind')->assertNoContent();
        $this->assertSame(0, DiningTable::where('branch_id', $ind->id)->count());
    }

    public function test_printers_belong_to_a_branch(): void
    {
        $this->as(StaffRole::Owner);
        $printer = ['name' => 'Patio', 'role' => 'kitchen', 'connection' => 'network', 'address' => '192.168.1.60', 'enabled' => true];

        $this->putJson('/api/branches/br_kor/printers/prn_new', $printer)->assertCreated();
        $this->putJson('/api/branches/br_kor/printers/prn_new', ['enabled' => false] + $printer)->assertOk()->assertJsonPath('data.enabled', false);
        $this->putJson('/api/branches/br_kor/printers/prn_bad', ['role' => 'fax'] + $printer)->assertStatus(422);
        $this->deleteJson('/api/branches/br_kor/printers/prn_new')->assertNoContent();

        $this->assertSame(3, Printer::where('branch_id', $this->kor->id)->count());
    }
}
