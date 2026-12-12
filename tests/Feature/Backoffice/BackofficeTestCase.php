<?php

namespace Tests\Feature\Backoffice;

use App\Models\Branch;
use Database\Seeders\BackofficeSeeder;
use Tests\Feature\Orders\OrderTestCase;

/**
 * Seeds the sample inventory, customers and loyalty entries on top of the catalog.
 */
abstract class BackofficeTestCase extends OrderTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(BackofficeSeeder::class);
    }

    protected function otherBranch(): Branch
    {
        return Branch::where('public_id', '!=', 'br_kor')->firstOrFail();
    }
}
