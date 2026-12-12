<?php

namespace App\Http\Resources\Catalog;

use App\Models\DiningTable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * DiningTable in the camelCase shape the frontend uses. The id is the public_id.
 *
 * @mixin DiningTable
 */
class DiningTableResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return array_filter([
            'id' => $this->public_id,
            'name' => $this->name,
            'floorId' => $this->floor->public_id,
            'capacity' => $this->capacity,
            'layout' => [
                'x' => (float) $this->pos_x,
                'y' => (float) $this->pos_y,
                'w' => (float) $this->width,
                'h' => (float) $this->height,
                'shape' => $this->shape,
            ],
            'reservation' => $this->reservation_name === null ? null : [
                'name' => $this->reservation_name,
                'guests' => $this->reservation_guests,
                'time' => $this->reservation_time?->toIso8601ZuluString('millisecond'),
                'phone' => (string) $this->reservation_phone,
            ],
        ], fn ($value) => $value !== null);
    }
}
