<?php

namespace App\Support;

class Money
{
    /** Rupees with Indian digit grouping, like formatINR() in the frontend: ₹1,23,456 or ₹99.50. */
    public static function inr(float $amount): string
    {
        $amount = round($amount, 2);
        $whole = (string) (int) floor($amount);
        $paise = (int) round(($amount - floor($amount)) * 100);
        if (strlen($whole) > 3) {
            $last = substr($whole, -3);
            $rest = substr($whole, 0, -3);
            $whole = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest).','.$last;
        }

        return '₹'.$whole.($paise > 0 ? '.'.str_pad((string) $paise, 2, '0', STR_PAD_LEFT) : '');
    }
}
