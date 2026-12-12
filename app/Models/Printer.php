<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Printer extends Model
{
    protected $fillable = ['branch_id', 'public_id', 'name', 'role', 'connection', 'address', 'enabled'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
