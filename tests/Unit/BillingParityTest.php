<?php

namespace Tests\Unit;

use App\Support\Billing;
use PHPUnit\Framework\TestCase;

/**
 * The server bill must be exactly the bill the screen shows.
 *
 * tests/Fixtures/billing-cases.json is made by running the frontend
 * calculateBill() (src/lib/billing.ts) on 400 random carts. Make it again
 * after any change to either side.
 */
class BillingParityTest extends TestCase
{
    public function test_php_bill_matches_the_frontend_bill_on_every_case(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/billing-cases.json'), true);
        $this->assertCount(400, $fixture['cases']);

        foreach ($fixture['cases'] as $i => $case) {
            $opts = $case['opts'] + ['discount' => null];
            $actual = Billing::calculate($case['lines'], $fixture['taxClasses'], $opts);
            $expected = $case['expected'];

            foreach (['subtotal', 'discount', 'serviceCharge', 'packingCharge', 'deliveryFee', 'addedTax', 'includedTax', 'roundOff', 'total', 'itemCount'] as $key) {
                $this->assertSame((float) $expected[$key], (float) $actual[$key], "case {$i}: {$key}");
            }
            $this->assertCount(count($expected['taxes']), $actual['taxes'], "case {$i}: tax rows");
            foreach ($expected['taxes'] as $r => $row) {
                foreach (['rate', 'taxable', 'cgst', 'sgst'] as $key) {
                    $this->assertSame((float) $row[$key], (float) $actual['taxes'][$r][$key], "case {$i}: taxes[{$r}].{$key}");
                }
                $this->assertSame($row['inclusive'], $actual['taxes'][$r]['inclusive'], "case {$i}: taxes[{$r}].inclusive");
            }
        }
    }

    public function test_rounding_follows_javascript(): void
    {
        $this->assertSame(3.0, Billing::jsRound(2.5));
        $this->assertSame(-2.0, Billing::jsRound(-2.5));
        $this->assertSame(1.01, Billing::round2(1.005));
        $this->assertSame(0.0, Billing::round2(0));
    }
}
