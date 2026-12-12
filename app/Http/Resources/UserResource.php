<?php

namespace App\Http\Resources;

use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The logged in staff member, as the frontend session store needs it.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'staff_code' => $this->staff_code,
            'name' => $this->name,
            'initials' => $this->initials(),
            'email' => $this->email,
            'role' => $this->role->value,
            'role_label' => $this->role->label(),
            'phone' => $this->phone,
            'branch' => $this->whenLoaded('branch', fn () => $this->branch === null ? null : [
                'id' => $this->branch->id,
                'code' => $this->branch->code,
                'name' => $this->branch->name,
                'city' => $this->branch->city,
            ]),
            'permissions' => $this->permissions(),
            // Shows the sample data reset in Settings (owner only, and only where it is allowed).
            'can_reset_sample_data' => $this->role === StaffRole::Owner && (bool) config('pos.allow_sample_reset'),
        ];
    }
}
