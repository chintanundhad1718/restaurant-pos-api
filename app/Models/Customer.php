<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Customer of the business (shared by all branches). Orders link to it by phone_key.
 */
class Customer extends Model
{
    protected $fillable = ['public_id', 'name', 'phone', 'phone_key', 'email', 'notes', 'tags', 'loyalty_points', 'past_visits', 'past_spend', 'last_visit'];

    protected function casts(): array
    {
        return ['tags' => 'array', 'loyalty_points' => 'integer', 'past_visits' => 'integer', 'past_spend' => 'float', 'last_visit' => 'datetime'];
    }

    public function loyalty(): HasMany
    {
        return $this->hasMany(LoyaltyEntry::class);
    }

    /** Last 10 digits of a phone number, used to match customers and orders. */
    public static function phoneKey(string $phone): string
    {
        return substr(preg_replace('/\D/', '', $phone), -10);
    }
}
