<?php

namespace Database\Seeders;

use App\Models\Branch;
use Illuminate\Database\Seeder;

class BranchSeeder extends Seeder
{
    /**
     * Same branches as src/data/restaurant.ts in the frontend.
     */
    public function run(): void
    {
        $branches = [
            ['code' => 'BLR-KOR', 'name' => 'Koramangala', 'city' => 'Bengaluru'],
            ['code' => 'BLR-IND', 'name' => 'Indiranagar', 'city' => 'Bengaluru'],
            ['code' => 'BLR-HSR', 'name' => 'HSR Layout', 'city' => 'Bengaluru'],
            ['code' => 'BOM-BND', 'name' => 'Bandra West', 'city' => 'Mumbai'],
        ];

        foreach ($branches as $branch) {
            Branch::updateOrCreate(['code' => $branch['code']], $branch);
        }
    }
}
