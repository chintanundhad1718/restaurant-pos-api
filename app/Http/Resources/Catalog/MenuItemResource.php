<?php

namespace App\Http\Resources\Catalog;

use App\Models\MenuItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * MenuItem in the camelCase shape the frontend uses. The id is the public_id.
 *
 * @mixin MenuItem
 */
class MenuItemResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        // Optional fields are left out when empty, as in the frontend sample data.
        return array_filter([
            'id' => $this->public_id,
            'name' => $this->name,
            'categoryId' => $this->category->public_id,
            'description' => (string) $this->description,
            'price' => (float) $this->price,
            'diet' => $this->diet,
            'taxClassId' => $this->taxClass->public_id,
            'available' => (bool) $this->available,
            'popular' => $this->popular ?: null,
            'spicy' => $this->spicy ?: null,
            'image' => $this->image,
            'variants' => $this->variants->isEmpty() ? null : $this->variants->map(fn ($v) => [
                'id' => $v->public_id,
                'name' => $v->name,
                'price' => (float) $v->price,
            ])->all(),
            'addonGroups' => $this->addonGroups->isEmpty() ? null : $this->addonGroups->map(fn ($g) => [
                'id' => $g->public_id,
                'name' => $g->name,
                'min' => $g->min,
                'max' => $g->max,
                'options' => $g->options->map(fn ($o) => [
                    'id' => $o->public_id,
                    'name' => $o->name,
                    'price' => (float) $o->price,
                ])->all(),
            ])->all(),
        ], fn ($value) => $value !== null);
    }
}
