<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Setting;
use App\Models\TaxClass;

/**
 * Bill calculation with item-wise GST. This is a line-by-line copy of
 * calculateBill() in the frontend (src/lib/billing.ts), so the server and the
 * screen always show the same bill. Keep both in step: tests/Feature/Orders/
 * BillingParityTest compares them on cases made by the frontend code.
 *
 * - Discount is applied before tax and spread over lines by their share of the subtotal.
 * - Exclusive tax classes add CGST + SGST on top of the discounted line value.
 * - Inclusive tax classes (MRP items) carry their GST inside the price; it is shown, not added.
 * - Service, packing and delivery charges are taxed at chargesTaxRate.
 * - The grand total is rounded to the nearest rupee.
 */
class Billing
{
    /** Same as Math.round() in JavaScript: halves go up, towards +infinity. */
    public static function jsRound(float $n): float
    {
        $floor = floor($n);

        return $n - $floor >= 0.5 ? $floor + 1 : $floor;
    }

    /** Same as round2() in the frontend. */
    public static function round2(float $n): float
    {
        return self::jsRound(($n + PHP_FLOAT_EPSILON) * 100) / 100;
    }

    /** @param  array{kind: string, value: float|int}|null  $discount */
    public static function discountAmount(?array $discount, float $subtotal): float
    {
        if ($discount === null || $subtotal <= 0) {
            return 0.0;
        }
        $raw = $discount['kind'] === 'percent' ? ($subtotal * $discount['value']) / 100 : (float) $discount['value'];

        return self::round2(min(max($raw, 0), $subtotal));
    }

    /**
     * @param  list<array{unitPrice: float|int, qty: int, taxClassId: string}>  $lines
     * @param  array<string, array{rate: float|int, inclusive: bool}>  $taxClasses  keyed by tax class id
     * @param  array{type: string, charges: array<string, mixed>, discount: ?array, serviceCharge: bool, chargeDeliveryFee: bool}  $opts
     * @return array<string, mixed>
     */
    public static function calculate(array $lines, array $taxClasses, array $opts): array
    {
        $rules = $opts['charges'];
        $sum = 0;
        foreach ($lines as $l) {
            $sum = $sum + $l['unitPrice'] * $l['qty'];
        }
        $subtotal = self::round2($sum);
        $discount = self::discountAmount($opts['discount'] ?? null, $subtotal);
        $ratio = $subtotal > 0 ? ($subtotal - $discount) / $subtotal : 0;

        /** @var array<string, array{rate: float, inclusive: bool, taxable: float, cgst: float, sgst: float}> $rows */
        $rows = [];
        $addRow = function (float $rate, bool $inclusive, float $taxable, float $tax) use (&$rows) {
            if ($rate <= 0) {
                return;
            }
            $key = $rate.'-'.($inclusive ? 'true' : 'false');
            $rows[$key] ??= ['rate' => $rate, 'inclusive' => $inclusive, 'taxable' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0];
            $rows[$key]['taxable'] += $taxable;
            $rows[$key]['cgst'] += $tax / 2;
            $rows[$key]['sgst'] += $tax / 2;
        };

        foreach ($lines as $line) {
            $tc = $taxClasses[$line['taxClassId']] ?? null;
            if ($tc === null) {
                continue;
            }
            $rate = (float) $tc['rate'];
            $net = $line['unitPrice'] * $line['qty'] * $ratio;
            if ($tc['inclusive']) {
                $base = $net / (1 + $rate / 100);
                $addRow($rate, true, $base, $net - $base);
            } else {
                $addRow($rate, false, $net, ($net * $rate) / 100);
            }
        }

        $afterDiscount = $subtotal - $discount;
        $serviceCharge = $opts['type'] === 'dine_in' && $opts['serviceCharge']
            ? self::round2(($afterDiscount * $rules['serviceChargePercent']) / 100)
            : 0;
        $packingCharge = $opts['type'] !== 'dine_in' && count($lines) > 0 ? $rules['packingCharge'] : 0;
        $deliveryFee = $opts['type'] === 'delivery' && $opts['chargeDeliveryFee'] && count($lines) > 0 ? $rules['deliveryFee'] : 0;

        $charges = $serviceCharge + $packingCharge + $deliveryFee;
        if ($charges > 0) {
            $addRow((float) $rules['chargesTaxRate'], false, $charges, ($charges * $rules['chargesTaxRate']) / 100);
        }

        $taxes = array_map(fn (array $r) => [
            'rate' => $r['rate'],
            'inclusive' => $r['inclusive'],
            'taxable' => self::round2($r['taxable']),
            'cgst' => self::round2($r['cgst']),
            'sgst' => self::round2($r['sgst']),
        ], array_values($rows));
        usort($taxes, fn (array $a, array $b) => ((int) $a['inclusive'] - (int) $b['inclusive']) ?: $a['rate'] <=> $b['rate']);

        $added = 0;
        $included = 0;
        foreach ($taxes as $t) {
            if ($t['inclusive']) {
                $included = $included + $t['cgst'] + $t['sgst'];
            } else {
                $added = $added + $t['cgst'] + $t['sgst'];
            }
        }
        $addedTax = self::round2($added);
        $includedTax = self::round2($included);

        $exact = self::round2($afterDiscount + $charges + $addedTax);
        $total = self::jsRound($exact);

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'serviceCharge' => $serviceCharge,
            'packingCharge' => $packingCharge,
            'deliveryFee' => $deliveryFee,
            'taxes' => $taxes,
            'addedTax' => $addedTax,
            'includedTax' => $includedTax,
            'roundOff' => self::round2($total - $exact),
            'total' => $total,
            'itemCount' => array_sum(array_map(fn ($l) => $l['qty'], $lines)),
        ];
    }

    /** Tax classes in the shape calculate() needs. */
    public static function taxClasses(): array
    {
        return TaxClass::all()
            ->mapWithKeys(fn (TaxClass $t) => [$t->public_id => ['rate' => (float) $t->rate, 'inclusive' => (bool) $t->inclusive]])
            ->all();
    }

    /**
     * Bill of an order with the current tax classes and charges. Same as liveBill() in the frontend.
     *
     * @param  list<array<string, mixed>>|null  $lines  cart lines to use instead of the saved ones
     */
    public static function forOrder(Order $order, ?array $lines = null, ?array $taxClasses = null): array
    {
        $lines ??= $order->lines->map->toCartLine()->all();

        return self::calculate($lines, $taxClasses ?? self::taxClasses(), [
            'type' => $order->type,
            'charges' => Setting::group('billing'),
            'discount' => $order->discount(),
            'serviceCharge' => (bool) $order->service_charge,
            'chargeDeliveryFee' => $order->channel === 'direct',
        ]);
    }
}
