<?php

namespace Tests\Feature\Backoffice;

use App\Enums\StaffRole;
use App\Events\SampleDataReset;
use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\Purchase;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Support\Facades\Event;

class SampleDataResetTest extends BackofficeTestCase
{
    public function test_only_the_owner_sees_the_reset_and_others_are_refused(): void
    {
        config(['pos.allow_sample_reset' => true]);

        $this->as(StaffRole::Owner)->getJson('/api/me')->assertOk()->assertJsonPath('data.can_reset_sample_data', true);
        $this->as(StaffRole::Manager)->getJson('/api/me')->assertOk()->assertJsonPath('data.can_reset_sample_data', false);
        $this->postJson('/api/sample-data/reset')->assertForbidden()->assertJsonPath('message', 'Only the owner can reset the sample data.');
    }

    public function test_the_reset_is_refused_where_it_is_turned_off(): void
    {
        config(['pos.allow_sample_reset' => false]);

        $this->as(StaffRole::Owner)->getJson('/api/me')->assertOk()->assertJsonPath('data.can_reset_sample_data', false);
        $this->postJson('/api/sample-data/reset')->assertForbidden()->assertJsonPath('message', 'Resetting the sample data is turned off on this server.');
    }

    public function test_the_owner_puts_the_sample_data_back_and_stays_logged_in(): void
    {
        config(['pos.allow_sample_reset' => true]);
        Event::fake([SampleDataReset::class]);
        $this->as(StaffRole::Owner);
        $owner = auth()->user();
        $passwordHash = $owner->password;

        // Change some data first.
        Ingredient::where('public_id', 'ing_paneer')->update(['stock' => 999]);
        Customer::query()->delete();
        RolePermission::where('role', 'cashier')->delete();
        $this->postJson('/api/inventory/purchases', ['id' => 'po_reset', 'supplierId' => 'sup_1', 'invoiceNo' => 'R-1', 'gstRate' => 5, 'lines' => [
            ['ingredientId' => 'ing_paneer', 'qty' => 1, 'rate' => 390],
        ]])->assertCreated();
        $this->assertDatabaseHas('purchases', ['public_id' => 'po_reset']);

        $this->postJson('/api/sample-data/reset')->assertOk()->assertJsonPath('message', 'Sample data has been reset.');

        // Data is back to the sample data.
        $this->assertDatabaseMissing('purchases', ['public_id' => 'po_reset']);
        $this->assertSame(5, Purchase::count());
        $this->assertNotEquals(999.0, (float) Ingredient::where('public_id', 'ing_paneer')->value('stock'));
        $this->assertGreaterThan(0, Customer::count());
        $this->assertGreaterThan(0, RolePermission::where('role', 'cashier')->count());
        $this->assertGreaterThan(1000, Order::count());

        // The owner's account, password and session are kept.
        $this->assertSame($passwordHash, User::find($owner->id)->password);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.id', $owner->id);

        Event::assertDispatched(SampleDataReset::class);
    }
}
