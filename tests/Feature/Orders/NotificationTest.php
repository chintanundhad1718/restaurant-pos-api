<?php

namespace Tests\Feature\Orders;

use App\Enums\StaffRole;
use App\Support\Live;

class NotificationTest extends OrderTestCase
{
    public function test_read_state_is_kept_per_staff_member(): void
    {
        foreach (range(1, 3) as $i) {
            Live::notify($this->kor, 'reservation', "Note {$i}", 'Message', '/tables');
        }

        $this->as(StaffRole::Cashier);
        $list = $this->getJson('/api/notifications')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.title', 'Note 3');
        $this->postJson('/api/notifications/'.$list->json('data.0.id').'/read')->assertNoContent();
        $this->getJson('/api/notifications')->assertJsonPath('data.0.read', true)->assertJsonPath('data.1.read', false);

        $this->as(StaffRole::Waiter)->getJson('/api/notifications')->assertJsonPath('data.0.read', false);
        $this->postJson('/api/notifications/read-all')->assertNoContent();
        $this->getJson('/api/notifications')->assertJsonPath('data.2.read', true);
        $this->postJson('/api/notifications/ntf_missing/read')->assertNotFound();
    }
}
