<?php

namespace App\Support;

/**
 * Phone checks, the same as src/lib/validators.ts in the frontend.
 */
class Phone
{
    /** The 10-digit Indian mobile number, or null when it is not one. Accepts +91 or 0 in front. */
    public static function mobile(string $value): ?string
    {
        $digits = preg_replace('/^(91|0)(?=\d{10}$)/', '', preg_replace('/\D/', '', $value));

        return preg_match('/^[6-9]\d{9}$/', $digits) ? $digits : null;
    }

    /** A mobile number or a landline with STD code (10 or 11 digits). */
    public static function isPhone(string $value): bool
    {
        $digits = preg_replace('/\D/', '', $value);

        return self::mobile($value) !== null || (preg_match('/^0?\d{10,11}$/', $digits) && strlen($digits) >= 10);
    }

    /** Validation rule for a mobile number. */
    public static function mobileRule(string $message = 'Enter a valid 10-digit mobile number.'): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($message) {
            if (! is_string($value) || self::mobile($value) === null) {
                $fail($message);
            }
        };
    }
}
