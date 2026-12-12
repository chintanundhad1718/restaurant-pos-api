<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenuItem extends Model
{
    protected $fillable = [
        'public_id', 'menu_category_id', 'tax_class_id', 'name', 'description', 'price',
        'diet', 'available', 'popular', 'spicy', 'image', 'position',
    ];

    protected function casts(): array
    {
        return ['price' => 'float', 'available' => 'boolean', 'popular' => 'boolean', 'spicy' => 'boolean'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'menu_category_id');
    }

    public function taxClass(): BelongsTo
    {
        return $this->belongsTo(TaxClass::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(MenuItemVariant::class)->orderBy('position');
    }

    public function addonGroups(): HasMany
    {
        return $this->hasMany(MenuAddonGroup::class)->orderBy('position');
    }
}
