<?php

namespace App\Enums;

/**
 * Staff roles. Must match StaffRole in the frontend (src/types/restaurant.ts).
 */
enum StaffRole: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Cashier = 'cashier';
    case Waiter = 'waiter';
    case Chef = 'chef';

    /** Label shown in the app. */
    public function label(): string
    {
        return ucfirst($this->value);
    }
}
