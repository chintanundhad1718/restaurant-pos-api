<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaxClass extends Model
{
    protected $fillable = ['public_id', 'name', 'rate', 'inclusive', 'hsn_sac'];

    protected function casts(): array
    {
        return ['rate' => 'float', 'inclusive' => 'boolean'];
    }

    public function menuItems(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }
}
