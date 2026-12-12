<?php

namespace App\Http\Resources\Catalog;

use App\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Branch in the camelCase shape the frontend uses. The id is the public_id.
 *
 * @mixin Branch
 */
class BranchResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'name' => $this->name,
            'city' => $this->city,
            'code' => $this->code,
        ];
    }
}
