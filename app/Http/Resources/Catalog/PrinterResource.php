<?php

namespace App\Http\Resources\Catalog;

use App\Models\Printer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Printer in the camelCase shape the frontend uses. The id is the public_id.
 *
 * @mixin Printer
 */
class PrinterResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'name' => $this->name,
            'role' => $this->role,
            'connection' => $this->connection,
            'address' => (string) $this->address,
            'enabled' => (bool) $this->enabled,
        ];
    }
}
