<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MenuItemVariant extends Model
{
    public $timestamps = false;

    protected $fillable = ['public_id', 'name', 'price', 'position'];

    protected function casts(): array
    {
        return ['price' => 'float'];
    }
}
