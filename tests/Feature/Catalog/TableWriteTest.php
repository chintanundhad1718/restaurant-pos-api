<?php

namespace Tests\Feature\Catalog;

use App\Enums\StaffRole;
use App\Models\Branch;
use App\Models\DiningTable;

class TableWriteTest extends CatalogTestCase
{
    private function table(array $override = []): array
    {
        return $override + [
            'name' => 'T9',
            'floorId' => 'ground',
            'capacity' => 4,
            'layout' => ['x' => 2, 'y' => 2, 'w' => 11, 'h' => 17.6, 'shape' => 'square'],
        ];
    }

    public function test_owner_adds_moves_and_deletes_a_table(): void
    {
        $this->as(StaffRole::Owner);

        $this->putJson('/api/branches/br_kor/tables/tbl_9', $this->table())
            ->assertCreated()
            ->assertJsonPath('data.id', 'tbl_9')
            ->assertJsonPath('data.floorId', 'ground');

        $this->putJson('/api/branches/br_kor/tables/tbl_10', $this->table())
            ->assertStatus(422)
            ->assertJsonPath('errors.name.0', 'Another table has this name.');
        $this->putJson('/api/branches/br_kor/tables/tbl_10', $this->table(['name' => 't10', 'capacity' => 30, 'floorId' => 'roof']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'capacity', 'floorId']);

        $this->patchJson('/api/branches/br_kor/tables/tbl_9/position', ['x' => 40.5, 'y' => 60])
            ->assertOk()
            ->assertJsonPath('data.layout.x', 40.5);

        $this->deleteJson('/api/branches/br_kor/tables/tbl_9')->assertNoContent();
        $this->assertSame(18, DiningTable::where('branch_id', $this->kor->id)->count());
    }

    public function test_same_table_name_is_fine_in_another_branch(): void
    {
        $this->as(StaffRole::Owner)
            ->putJson('/api/branches/br_ind/tables/tbl_9', $this->table(['name' => 'T1']))
            ->assertStatus(422); // T1 already exists in br_ind too

        $this->putJson('/api/branches/br_ind/tables/tbl_9', $this->table())->assertCreated();
        $this->assertSame(1, DiningTable::where('public_id', 'tbl_9')->count());
    }

    public function test_cashier_takes_reservations_but_cannot_change_the_layout(): void
    {
        $this->as(StaffRole::Cashier);

        $this->putJson('/api/branches/br_kor/tables/T1/reservation', ['name' => 'Anita Rao', 'guests' => 2, 'time' => '2026-12-10T14:30:00.000Z', 'phone' => '98450 11111'])
            ->assertOk()
            ->assertJsonPath('data.reservation.name', 'Anita Rao')
            ->assertJsonPath('data.reservation.time', '2026-12-10T14:30:00.000Z');

        $this->deleteJson('/api/branches/br_kor/tables/T1/reservation')
            ->assertOk()
            ->assertJsonMissingPath('data.reservation');

        $this->patchJson('/api/branches/br_kor/tables/T1/position', ['x' => 5, 'y' => 5])->assertForbidden();
        $this->putJson('/api/branches/br_kor/tables/tbl_9', $this->table())->assertForbidden();
    }

    public function test_staff_cannot_touch_tables_of_another_branch(): void
    {
        $this->as(StaffRole::Cashier)
            ->putJson('/api/branches/br_ind/tables/T1/reservation', ['name' => 'Anita Rao', 'guests' => 2, 'time' => '2026-12-10T14:30:00Z'])
            ->assertForbidden();

        $this->assertNull(DiningTable::where('branch_id', Branch::where('public_id', 'br_ind')->value('id'))->where('public_id', 'T1')->value('reservation_name'));
    }

    public function test_reservation_is_validated(): void
    {
        $this->as(StaffRole::Cashier)
            ->putJson('/api/branches/br_kor/tables/T1/reservation', ['name' => 'A', 'guests' => 0, 'time' => 'tonight'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'guests', 'time']);
    }
}
