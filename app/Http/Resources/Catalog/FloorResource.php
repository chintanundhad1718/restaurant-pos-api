<?php

namespace App\Http\Resources\Catalog;

use App\Models\Floor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Floor in the camelCase shape the frontend uses. The id is the public_id.
 *
 * @mixin Floor
 */
class FloorResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'name' => $this->name,
        ];
    }
}
