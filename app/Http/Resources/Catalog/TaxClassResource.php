<?php

namespace App\Http\Resources\Catalog;

use App\Models\TaxClass;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * TaxClass in the camelCase shape the frontend uses. The id is the public_id.
 *
 * @mixin TaxClass
 */
class TaxClassResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'name' => $this->name,
            'rate' => (float) $this->rate,
            'inclusive' => (bool) $this->inclusive,
            'hsnSac' => (string) $this->hsn_sac,
        ];
    }
}
