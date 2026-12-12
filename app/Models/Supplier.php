<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Supplier of one branch.
 */
class Supplier extends Model
{
    protected $fillable = ['branch_id', 'public_id', 'name', 'contact_person', 'phone', 'email', 'gstin', 'supplies', 'lead_time_days'];

    protected function casts(): array
    {
        return ['lead_time_days' => 'integer'];
    }
}
