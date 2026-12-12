<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    protected $fillable = ['public_id', 'code', 'name', 'city', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** Staff who work at this branch. */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function floors(): HasMany
    {
        return $this->hasMany(Floor::class)->orderBy('position');
    }

    public function tables(): HasMany
    {
        return $this->hasMany(DiningTable::class);
    }

    public function printers(): HasMany
    {
        return $this->hasMany(Printer::class);
    }
}
