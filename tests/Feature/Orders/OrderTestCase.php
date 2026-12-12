<?php

namespace Tests\Feature\Orders;

use App\Enums\StaffRole;
use App\Models\Branch;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Catalog\CatalogTestCase;

/**
 * Helpers to build order requests the way the frontend sends them.
 * Starts with no orders (the sample orders are not seeded here).
 */
abstract class OrderTestCase extends CatalogTestCase
{
    /** @return array<string, mixed> */
    protected function line(string $lineId, string $itemId, int $qty = 1, ?string $variantId = null, array $addons = [], string $note = ''): array
    {
        return [
            'lineId' => $lineId,
            'itemId' => $itemId,
            'variantId' => $variantId,
            'addons' => array_map(fn ($a) => ['groupId' => $a[0], 'optionId' => $a[1]], $addons),
            'qty' => $qty,
            'note' => $note,
            // The server ignores prices and sent quantities sent by the screen.
            'unitPrice' => 1,
            'sentQty' => 99,
        ];
    }

    /** @return array<string, mixed> */
    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'type' => 'dine_in',
            'tableId' => 'T5',
            'guests' => 2,
            'customer' => ['name' => '', 'phone' => '', 'address' => ''],
            'channel' => 'direct',
            'lines' => [$this->line('ln_a', 'mn_dal_makhani', 2, 'full')],
            'serviceCharge' => false,
            'held' => false,
            'status' => 'open',
        ], $overrides);
    }

    protected function saveOrder(string $id = 'ord_t1', array $overrides = []): TestResponse
    {
        return $this->putJson("/api/orders/{$id}", $this->payload($overrides));
    }

    /** Creates an order and sends its items to the kitchen. */
    protected function sentOrder(string $id = 'ord_t1', array $overrides = []): TestResponse
    {
        $this->saveOrder($id, $overrides)->assertSuccessful();

        return $this->postJson("/api/orders/{$id}/kots", ['id' => "kot_{$id}_1"])->assertOk();
    }

    protected function pay(string $orderId, float $amount, array $extra = []): TestResponse
    {
        return $this->postJson("/api/orders/{$orderId}/payments", array_merge([
            'id' => 'pay_'.uniqid(),
            'method' => 'card',
            'amount' => $amount,
            'tip' => 0,
            'status' => 'paid',
            'reference' => 'VISA 4417',
        ], $extra));
    }

    /** Switching staff inside one test: Sanctum keeps the first user unless the guards are reset. */
    protected function as(StaffRole $role, ?Branch $branch = null): static
    {
        $this->app['auth']->forgetGuards();

        return parent::as($role, $branch);
    }
}
