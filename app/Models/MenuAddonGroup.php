<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenuAddonGroup extends Model
{
    public $timestamps = false;

    protected $fillable = ['public_id', 'name', 'min', 'max', 'position'];

    protected function casts(): array
    {
        return ['min' => 'integer', 'max' => 'integer'];
    }

    public function options(): HasMany
    {
        return $this->hasMany(MenuAddonOption::class)->orderBy('position');
    }
}
