<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\OrderCounter;
use Illuminate\Support\Carbon;

/**
 * The business day (date in the restaurant time zone, config pos.timezone) and
 * the order and KOT numbers, which start again every business day per branch.
 */
class BusinessDay
{
    public const FIRST_ORDER = 1001;

    public const FIRST_KOT = 1;

    public static function today(): string
    {
        return Carbon::now(config('pos.timezone'))->toDateString();
    }

    /** Counter row of today, locked until the transaction ends. Call inside a transaction. */
    public static function counter(Branch $branch): OrderCounter
    {
        $date = self::today();
        OrderCounter::insertOrIgnore([
            'branch_id' => $branch->id,
            'business_date' => $date,
            'next_order' => self::FIRST_ORDER,
            'next_kot' => self::FIRST_KOT,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return OrderCounter::where('branch_id', $branch->id)->where('business_date', $date)->lockForUpdate()->firstOrFail();
    }

    public static function nextOrderNumber(Branch $branch): int
    {
        $counter = self::counter($branch);
        $number = $counter->next_order;
        $counter->increment('next_order');

        return $number;
    }

    public static function nextKotNumber(Branch $branch): int
    {
        $counter = self::counter($branch);
        $number = $counter->next_kot;
        $counter->increment('next_kot');

        return $number;
    }
}
