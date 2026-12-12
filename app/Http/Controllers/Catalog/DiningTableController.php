<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Resources\Catalog\DiningTableResource;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Order;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Tables of one branch: /api/branches/{branch}/tables/{id}
 */
class DiningTableController extends Controller
{
    /** PUT: create or update a table. The reservation is changed through its own endpoint. */
    public function upsert(Request $request, string $branchId, string $id): JsonResponse
    {
        $branch = BranchAccess::resolve($request, $branchId);
        BranchAccess::ensureValidId($id);
        $table = DiningTable::firstOrNew(['branch_id' => $branch->id, 'public_id' => $id]);

        $data = $request->validate([
            'name' => [
                'required', 'string', 'regex:/^[A-Z0-9-]{1,6}$/',
                Rule::unique('dining_tables', 'name')->where('branch_id', $branch->id)->ignore($table->id),
            ],
            'floorId' => ['required', 'string', Rule::exists('floors', 'public_id')->where('branch_id', $branch->id)],
            'capacity' => ['required', 'integer', 'min:1', 'max:20'],
            'layout' => ['required', 'array'],
            'layout.x' => ['required', 'numeric', 'min:0', 'max:100'],
            'layout.y' => ['required', 'numeric', 'min:0', 'max:100'],
            'layout.w' => ['required', 'numeric', 'min:1', 'max:100'],
            'layout.h' => ['required', 'numeric', 'min:1', 'max:100'],
            'layout.shape' => ['required', 'in:square,round,rect'],
        ], [
            'name.regex' => 'Use 1 to 6 letters or numbers, for example T9.',
            'name.unique' => 'Another table has this name.',
        ]);

        $table->fill([
            'floor_id' => Floor::where('branch_id', $branch->id)->where('public_id', $data['floorId'])->value('id'),
            'name' => $data['name'],
            'capacity' => $data['capacity'],
            'pos_x' => $data['layout']['x'],
            'pos_y' => $data['layout']['y'],
            'width' => $data['layout']['w'],
            'height' => $data['layout']['h'],
            'shape' => $data['layout']['shape'],
        ])->save();

        return (new DiningTableResource($table->load('floor')))->response()->setStatusCode($table->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $branchId, string $id): Response
    {
        $table = $this->find($request, $branchId, $id);
        $open = Order::where('dining_table_id', $table->id)->whereIn('status', Order::ACTIVE)->value('number');
        abort_if($open !== null, 409, "Table {$table->name} has an open order (#{$open}). Close or move it first.");
        $table->delete();

        return response()->noContent();
    }

    /** PATCH .../position: move the table on the floor plan. */
    public function position(Request $request, string $branchId, string $id): DiningTableResource
    {
        $table = $this->find($request, $branchId, $id);

        $data = $request->validate([
            'x' => ['required', 'numeric', 'min:0', 'max:100'],
            'y' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $table->update(['pos_x' => $data['x'], 'pos_y' => $data['y']]);

        return new DiningTableResource($table->load('floor'));
    }

    /** PUT .../reservation: set or replace the reservation of the table. */
    public function reserve(Request $request, string $branchId, string $id): DiningTableResource
    {
        $table = $this->find($request, $branchId, $id);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'guests' => ['required', 'integer', 'min:1', 'max:100'],
            'time' => ['required', 'date'],
            'phone' => ['nullable', 'string', 'max:20'],
        ]);

        $table->update([
            'reservation_name' => $data['name'],
            'reservation_guests' => $data['guests'],
            'reservation_time' => Carbon::parse($data['time'])->utc(),
            'reservation_phone' => $data['phone'] ?? null,
        ]);

        return new DiningTableResource($table->load('floor'));
    }

    /** DELETE .../reservation */
    public function unreserve(Request $request, string $branchId, string $id): DiningTableResource
    {
        $table = $this->find($request, $branchId, $id);
        $table->clearReservation();
        $table->save();

        return new DiningTableResource($table->load('floor'));
    }

    private function find(Request $request, string $branchId, string $id): DiningTable
    {
        /** @var Branch $branch */
        $branch = BranchAccess::resolve($request, $branchId);

        return DiningTable::where('branch_id', $branch->id)->where('public_id', $id)->firstOrFail();
    }
}
