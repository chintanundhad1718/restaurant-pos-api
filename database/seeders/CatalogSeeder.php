<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Printer;
use App\Models\Setting;
use App\Models\TaxClass;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Settings, tax classes, menu, floors, tables and printers from the frontend sample data
 * (database/seeders/data/catalog.json, exported from restaurant-pos/src/data).
 *
 * Safe to run again: records are matched by public_id. Floors, tables and printers
 * are only created for a branch that has none yet, so a changed layout is kept.
 */
class CatalogSeeder extends Seeder
{
    public function run(): void
    {
        $data = json_decode(file_get_contents(database_path('seeders/data/catalog.json')), true, flags: JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($data) {
            foreach ($data['settings'] as $key => $value) {
                if (! Setting::where('key', $key)->exists()) {
                    Setting::put($key, $value);
                }
            }

            foreach ($data['branches'] as $branch) {
                Branch::where('code', $branch['code'])->whereNull('public_id')->update(['public_id' => $branch['publicId']]);
            }
            // Branches added later without a frontend id get one from their code.
            Branch::whereNull('public_id')->each(fn (Branch $b) => $b->update(['public_id' => 'br_'.strtolower(str_replace('-', '_', $b->code))]));

            foreach ($data['taxClasses'] as $tax) {
                TaxClass::updateOrCreate(['public_id' => $tax['id']], [
                    'name' => $tax['name'],
                    'rate' => $tax['rate'],
                    'inclusive' => $tax['inclusive'],
                    'hsn_sac' => $tax['hsnSac'] ?: null,
                ]);
            }

            foreach ($data['categories'] as $i => $category) {
                MenuCategory::updateOrCreate(['public_id' => $category['id']], [
                    'name' => $category['name'],
                    'icon' => $category['icon'],
                    'position' => $i,
                ]);
            }

            $categories = MenuCategory::pluck('id', 'public_id');
            $taxes = TaxClass::pluck('id', 'public_id');

            foreach ($data['items'] as $i => $row) {
                if (MenuItem::where('public_id', $row['id'])->exists()) {
                    continue;
                }
                $item = MenuItem::create([
                    'public_id' => $row['id'],
                    'menu_category_id' => $categories[$row['categoryId']],
                    'tax_class_id' => $taxes[$row['taxClassId']],
                    'name' => $row['name'],
                    'description' => $row['description'] ?: null,
                    'price' => $row['price'],
                    'diet' => $row['diet'],
                    'available' => $row['available'],
                    'popular' => $row['popular'] ?? false,
                    'spicy' => $row['spicy'] ?? false,
                    'image' => $row['image'] ?? null,
                    'position' => $i,
                ]);
                foreach ($row['variants'] ?? [] as $v => $variant) {
                    $item->variants()->create(['public_id' => $variant['id'], 'name' => $variant['name'], 'price' => $variant['price'], 'position' => $v]);
                }
                foreach ($row['addonGroups'] ?? [] as $g => $group) {
                    $addonGroup = $item->addonGroups()->create([
                        'public_id' => $group['id'], 'name' => $group['name'], 'min' => $group['min'], 'max' => $group['max'], 'position' => $g,
                    ]);
                    foreach ($group['options'] as $o => $option) {
                        $addonGroup->options()->create(['public_id' => $option['id'], 'name' => $option['name'], 'price' => $option['price'], 'position' => $o]);
                    }
                }
            }

            foreach (Branch::all() as $branch) {
                $this->seedBranch($branch, $data);
            }
        });
    }

    /** Floors, tables and printers for one branch, only when it has none yet. */
    private function seedBranch(Branch $branch, array $data): void
    {
        if (! Floor::where('branch_id', $branch->id)->exists()) {
            foreach ($data['floors'] as $i => $floor) {
                Floor::create(['branch_id' => $branch->id, 'public_id' => $floor['id'], 'name' => $floor['name'], 'position' => $i]);
            }
        }

        if (! DiningTable::where('branch_id', $branch->id)->exists()) {
            $floors = Floor::where('branch_id', $branch->id)->pluck('id', 'public_id');
            foreach ($data['tables'] as $table) {
                $reservation = $table['reservation'] ?? null;
                DiningTable::create([
                    'branch_id' => $branch->id,
                    'floor_id' => $floors[$table['floorId']],
                    'public_id' => $table['id'],
                    'name' => $table['name'],
                    'capacity' => $table['capacity'],
                    'pos_x' => $table['layout']['x'],
                    'pos_y' => $table['layout']['y'],
                    'width' => $table['layout']['w'],
                    'height' => $table['layout']['h'],
                    'shape' => $table['layout']['shape'],
                    'reservation_name' => $reservation['name'] ?? null,
                    'reservation_guests' => $reservation['guests'] ?? null,
                    // Sample times are local restaurant times; the database keeps UTC.
                    'reservation_time' => $reservation ? today(config('pos.timezone'))->setTimeFromTimeString($reservation['time'])->utc() : null,
                    'reservation_phone' => $reservation['phone'] ?? null,
                ]);
            }
        }

        if (! Printer::where('branch_id', $branch->id)->exists()) {
            foreach ($data['printers'] as $printer) {
                Printer::create([
                    'branch_id' => $branch->id,
                    'public_id' => $printer['id'],
                    'name' => $printer['name'],
                    'role' => $printer['role'],
                    'connection' => $printer['connection'],
                    'address' => $printer['address'],
                    'enabled' => $printer['enabled'],
                ]);
            }
        }
    }
}
