<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Next order and KOT number of one branch on one business day. */
class OrderCounter extends Model
{
    protected $fillable = ['branch_id', 'business_date', 'next_order', 'next_kot'];
}
