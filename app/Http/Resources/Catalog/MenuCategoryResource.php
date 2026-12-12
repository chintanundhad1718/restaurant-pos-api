<?php

namespace App\Http\Resources\Catalog;

use App\Models\MenuCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * MenuCategory in the camelCase shape the frontend uses. The id is the public_id.
 *
 * @mixin MenuCategory
 */
class MenuCategoryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'name' => $this->name,
            'icon' => $this->icon,
        ];
    }
}
