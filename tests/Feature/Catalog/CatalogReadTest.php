<?php

namespace Tests\Feature\Catalog;

use App\Enums\StaffRole;
use Illuminate\Support\Carbon;

class CatalogReadTest extends CatalogTestCase
{
    public function test_catalog_needs_login(): void
    {
        $this->getJson('/api/catalog')->assertStatus(401);
    }

    public function test_cashier_gets_the_catalog_of_their_branch(): void
    {
        $response = $this->as(StaffRole::Cashier)->getJson('/api/catalog')->assertOk();

        $response->assertJsonPath('data.branch', 'br_kor')
            ->assertJsonCount(4, 'data.branches')
            ->assertJsonCount(3, 'data.taxClasses')
            ->assertJsonCount(7, 'data.categories')
            ->assertJsonCount(41, 'data.items')
            ->assertJsonCount(3, 'data.floors')
            ->assertJsonCount(18, 'data.tables')
            ->assertJsonCount(3, 'data.printers')
            ->assertJsonPath('data.billing.packingCharge', 30)
            ->assertJsonPath('data.receipt.paperWidth', '80')
            ->assertJsonPath('data.restaurant.name', 'Saffron Table')
            ->assertJsonPath('data.categories.0.id', 'starters');

        $items = collect($response->json('data.items'))->keyBy('id');

        // Same shape as the frontend sample data. (assertEquals: JSON sends 229.0 for a decimal price.)
        $this->assertEquals(
            ['id' => 'st_hara_kebab', 'name' => 'Hara Bhara Kebab', 'categoryId' => 'starters', 'description' => 'Spinach, green peas and potato patties', 'price' => 229, 'diet' => 'veg', 'taxClassId' => 'gst_5', 'available' => true],
            $items['st_hara_kebab'],
        );
        $this->assertSame(['half', 'full'], array_column($items['mn_dal_makhani']['variants'] ?? [], 'id'));
        $this->assertSame('spice', $items['st_paneer_tikka']['addonGroups'][0]['id'] ?? null);
        $this->assertTrue($items['st_paneer_tikka']['popular']);
        $this->assertFalse($items['st_fish_amritsari']['available']);

        $t7 = collect($response->json('data.tables'))->firstWhere('id', 'T7');
        $this->assertEquals(['x' => 46, 'y' => 50, 'w' => 11, 'h' => 17.6, 'shape' => 'round'], $t7['layout']);
        $this->assertSame('Rohan Kapoor', $t7['reservation']['name']);
        $this->assertSame('20:30', Carbon::parse($t7['reservation']['time'])->setTimezone('Asia/Kolkata')->format('H:i'));
        $this->assertArrayNotHasKey('reservation', collect($response->json('data.tables'))->firstWhere('id', 'T1'));
    }

    public function test_staff_cannot_load_another_branch(): void
    {
        $this->as(StaffRole::Manager)->getJson('/api/catalog?branch=br_ind')
            ->assertStatus(403)
            ->assertJsonPath('message', 'You can only work with your own branch.');
    }

    public function test_owner_can_load_any_branch(): void
    {
        $this->as(StaffRole::Owner)->getJson('/api/catalog?branch=br_ind')
            ->assertOk()
            ->assertJsonPath('data.branch', 'br_ind')
            ->assertJsonCount(18, 'data.tables');
    }

    public function test_unknown_branch_is_404(): void
    {
        $this->as(StaffRole::Owner)->getJson('/api/catalog?branch=br_nope')->assertStatus(404);
    }
}
