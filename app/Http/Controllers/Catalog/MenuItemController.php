<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Resources\Catalog\MenuItemResource;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\TaxClass;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

class MenuItemController extends Controller
{
    private const MAX_PRICE = 100000;

    /**
     * PUT /api/menu/items/{id}: create or update an item with its variants and add-ons.
     * Variants and add-on groups are replaced by what is sent.
     */
    public function upsert(Request $request, string $id): JsonResponse
    {
        BranchAccess::ensureValidId($id);

        $data = validator($request->all(), [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'categoryId' => ['required', 'string', 'exists:menu_categories,public_id'],
            'description' => ['nullable', 'string', 'max:300'],
            'price' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_PRICE],
            'diet' => ['required', 'in:veg,non_veg,egg'],
            'taxClassId' => ['required', 'string', 'exists:tax_classes,public_id'],
            'available' => ['required', 'boolean'],
            'popular' => ['nullable', 'boolean'],
            'spicy' => ['nullable', 'boolean'],
            'image' => ['nullable', 'url', 'max:500'],
            'variants' => ['nullable', 'array', 'max:12'],
            'variants.*.id' => ['required', 'string', 'regex:'.BranchAccess::ID_PATTERN, 'distinct'],
            'variants.*.name' => ['required', 'string', 'max:60'],
            'variants.*.price' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_PRICE],
            'addonGroups' => ['nullable', 'array', 'max:10'],
            'addonGroups.*.id' => ['required', 'string', 'regex:'.BranchAccess::ID_PATTERN, 'distinct'],
            'addonGroups.*.name' => ['required', 'string', 'max:60'],
            'addonGroups.*.min' => ['required', 'integer', 'min:0', 'max:20'],
            'addonGroups.*.max' => ['required', 'integer', 'min:1', 'max:20'],
            'addonGroups.*.options' => ['required', 'array', 'min:1', 'max:30'],
            'addonGroups.*.options.*.id' => ['required', 'string', 'regex:'.BranchAccess::ID_PATTERN],
            'addonGroups.*.options.*.name' => ['required', 'string', 'max:60'],
            'addonGroups.*.options.*.price' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_PRICE],
        ])->after(function (Validator $v) use ($request) {
            foreach ((array) $request->input('addonGroups', []) as $i => $group) {
                if (is_array($group) && isset($group['min'], $group['max']) && $group['max'] < $group['min']) {
                    $v->errors()->add("addonGroups.{$i}.max", 'Max must be at least min.');
                }
                $optionIds = array_column((array) ($group['options'] ?? []), 'id');
                if (count($optionIds) !== count(array_unique($optionIds))) {
                    $v->errors()->add("addonGroups.{$i}.options", 'Each option needs its own id.');
                }
            }
        })->validate();

        $item = DB::transaction(function () use ($id, $data) {
            $item = MenuItem::firstOrNew(['public_id' => $id]);
            if (! $item->exists) {
                $item->position = (int) MenuItem::max('position') + 1;
            }
            $item->fill([
                'menu_category_id' => MenuCategory::where('public_id', $data['categoryId'])->value('id'),
                'tax_class_id' => TaxClass::where('public_id', $data['taxClassId'])->value('id'),
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'price' => $data['price'],
                'diet' => $data['diet'],
                'available' => $data['available'],
                'popular' => $data['popular'] ?? false,
                'spicy' => $data['spicy'] ?? false,
                'image' => $data['image'] ?? null,
            ])->save();

            $item->variants()->delete();
            foreach ($data['variants'] ?? [] as $position => $variant) {
                $item->variants()->create([
                    'public_id' => $variant['id'],
                    'name' => $variant['name'],
                    'price' => $variant['price'],
                    'position' => $position,
                ]);
            }

            $item->addonGroups()->delete(); // options go with their group (cascade)
            foreach ($data['addonGroups'] ?? [] as $position => $group) {
                $addonGroup = $item->addonGroups()->create([
                    'public_id' => $group['id'],
                    'name' => $group['name'],
                    'min' => $group['min'],
                    'max' => $group['max'],
                    'position' => $position,
                ]);
                foreach ($group['options'] as $optionPosition => $option) {
                    $addonGroup->options()->create([
                        'public_id' => $option['id'],
                        'name' => $option['name'],
                        'price' => $option['price'],
                        'position' => $optionPosition,
                    ]);
                }
            }

            return $item;
        });

        return (new MenuItemResource($this->withRelations($item)))
            ->response()
            ->setStatusCode($item->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(string $id): Response
    {
        MenuItem::where('public_id', $id)->firstOrFail()->delete();

        return response()->noContent();
    }

    /**
     * POST /api/menu/items/bulk: the same bulk actions as the menu screen.
     *  availability: { available }      price: { percent }      move: { categoryId }      delete
     */
    public function bulk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:availability,price,move,delete'],
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'string', 'distinct'],
            'available' => ['required_if:action,availability', 'boolean'],
            'percent' => ['required_if:action,price', 'numeric', 'min:-90', 'max:500'],
            'categoryId' => ['required_if:action,move', 'string', 'exists:menu_categories,public_id'],
        ]);

        $items = MenuItem::whereIn('public_id', $data['ids'])->get();
        abort_if($items->count() !== count($data['ids']), 422, 'Some items were not found. Reload the menu and try again.');

        DB::transaction(function () use ($data, $items) {
            match ($data['action']) {
                'availability' => MenuItem::whereIn('id', $items->pluck('id'))->update(['available' => $data['available']]),
                'move' => MenuItem::whereIn('id', $items->pluck('id'))->update([
                    'menu_category_id' => MenuCategory::where('public_id', $data['categoryId'])->value('id'),
                ]),
                'delete' => MenuItem::whereIn('id', $items->pluck('id'))->delete(),
                'price' => $items->each(function (MenuItem $item) use ($data) {
                    // Same rounding as the frontend: whole rupees, never below zero.
                    $factor = 1 + $data['percent'] / 100;
                    $item->update(['price' => max(0, round($item->price * $factor))]);
                    $item->variants->each(fn ($v) => $v->update(['price' => max(0, round($v->price * $factor))]));
                }),
            };
        });

        if ($data['action'] === 'delete') {
            return response()->json(['data' => ['deleted' => $items->count()]]);
        }

        $updated = MenuItem::with(['category', 'taxClass', 'variants', 'addonGroups.options'])->whereIn('id', $items->pluck('id'))->get();

        return response()->json(['data' => MenuItemResource::collection($updated)]);
    }

    private function withRelations(MenuItem $item): MenuItem
    {
        return $item->load(['category', 'taxClass', 'variants', 'addonGroups.options']);
    }
}
