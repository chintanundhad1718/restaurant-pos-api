<?php

namespace Tests\Feature\Catalog;

use App\Enums\StaffRole;
use App\Models\MenuItem;

class MenuWriteTest extends CatalogTestCase
{
    private function item(array $override = []): array
    {
        return $override + [
            'name' => 'Mango Lassi Shake',
            'categoryId' => 'beverages',
            'description' => 'Thick mango shake',
            'price' => 149,
            'diet' => 'veg',
            'taxClassId' => 'gst_5',
            'available' => true,
            'variants' => [['id' => 'reg', 'name' => 'Regular', 'price' => 149], ['id' => 'lrg', 'name' => 'Large', 'price' => 199]],
            'addonGroups' => [[
                'id' => 'grp_sugar', 'name' => 'Sugar', 'min' => 1, 'max' => 1,
                'options' => [['id' => 'opt_less', 'name' => 'Less sugar', 'price' => 0], ['id' => 'opt_none', 'name' => 'No sugar', 'price' => 0]],
            ]],
        ];
    }

    public function test_manager_creates_and_updates_an_item_with_variants_and_addons(): void
    {
        $this->as(StaffRole::Manager);

        $this->putJson('/api/menu/items/itm_lassi', $this->item())
            ->assertCreated()
            ->assertJsonPath('data.id', 'itm_lassi')
            ->assertJsonPath('data.categoryId', 'beverages')
            ->assertJsonPath('data.variants.1.id', 'lrg')
            ->assertJsonPath('data.addonGroups.0.options.1.id', 'opt_none')
            ->assertJsonMissingPath('data.popular');

        // Variants and add-ons are replaced by what is sent.
        $this->putJson('/api/menu/items/itm_lassi', $this->item(['price' => 159, 'variants' => [], 'addonGroups' => [], 'popular' => true]))
            ->assertOk()
            ->assertJsonPath('data.price', 159)
            ->assertJsonPath('data.popular', true)
            ->assertJsonMissingPath('data.variants')
            ->assertJsonMissingPath('data.addonGroups');

        $items = collect($this->getJson('/api/catalog')->json('data.items'));
        $this->assertSame('itm_lassi', $items->last()['id']); // new items go to the end
        $this->assertCount(42, $items);
    }

    public function test_item_is_validated(): void
    {
        $this->as(StaffRole::Manager);

        $this->putJson('/api/menu/items/itm_bad', $this->item(['categoryId' => 'nope', 'diet' => 'vegan']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['categoryId', 'diet']);

        $badGroup = $this->item();
        $badGroup['addonGroups'][0]['min'] = 3;
        $this->putJson('/api/menu/items/itm_bad', $badGroup)->assertStatus(422)->assertJsonValidationErrors('addonGroups.0.max');

        $this->putJson('/api/menu/items/bad id!', $this->item())->assertNotFound();
    }

    public function test_cashier_cannot_edit_the_menu(): void
    {
        $this->as(StaffRole::Cashier);

        $this->putJson('/api/menu/items/itm_lassi', $this->item())->assertForbidden();
        $this->postJson('/api/menu/items/bulk', ['action' => 'availability', 'ids' => ['st_hara_kebab'], 'available' => false])->assertForbidden();
        $this->putJson('/api/menu/categories/cat_new', ['name' => 'Soups'])->assertForbidden();
    }

    public function test_bulk_actions(): void
    {
        $this->as(StaffRole::Manager);

        $this->postJson('/api/menu/items/bulk', ['action' => 'availability', 'ids' => ['st_hara_kebab', 'st_crispy_corn'], 'available' => false])
            ->assertOk()
            ->assertJsonPath('data.0.available', false);

        // Same rounding as the frontend: Math.round(price * 1.1)
        $this->postJson('/api/menu/items/bulk', ['action' => 'price', 'ids' => ['st_paneer_tikka', 'mn_dal_makhani'], 'percent' => 10])->assertOk();
        $this->assertEquals(318, MenuItem::where('public_id', 'st_paneer_tikka')->value('price')); // 289 x 1.1 = 317.9
        $dal = MenuItem::with('variants')->where('public_id', 'mn_dal_makhani')->first();
        $this->assertEquals(329, $dal->price); // 299 x 1.1 = 328.9
        $this->assertEquals([197, 329], $dal->variants->pluck('price')->all()); // half 179 x 1.1 = 196.9

        $this->postJson('/api/menu/items/bulk', ['action' => 'move', 'ids' => ['st_hara_kebab'], 'categoryId' => 'mains'])
            ->assertOk()
            ->assertJsonPath('data.0.categoryId', 'mains');

        $this->postJson('/api/menu/items/bulk', ['action' => 'delete', 'ids' => ['st_hara_kebab', 'st_crispy_corn']])
            ->assertOk()
            ->assertJsonPath('data.deleted', 2);
        $this->assertSame(39, MenuItem::count());

        $this->postJson('/api/menu/items/bulk', ['action' => 'delete', 'ids' => ['st_hara_kebab']])
            ->assertStatus(422);
    }

    public function test_categories_create_reorder_and_delete_rules(): void
    {
        $this->as(StaffRole::Manager);

        $this->putJson('/api/menu/categories/cat_soups', ['name' => 'Soups', 'icon' => 'soup'])->assertCreated();
        $ids = collect($this->getJson('/api/catalog')->json('data.categories'))->pluck('id');
        $this->assertSame('cat_soups', $ids->last());

        $reordered = $ids->reverse()->values()->all();
        $this->putJson('/api/menu/category-order', ['ids' => $reordered])->assertOk()->assertJsonPath('data.0.id', 'cat_soups');
        $this->putJson('/api/menu/category-order', ['ids' => ['cat_soups']])->assertStatus(422);

        $this->deleteJson('/api/menu/categories/starters')->assertStatus(422);
        $this->deleteJson('/api/menu/categories/cat_soups')->assertNoContent();
    }
}
