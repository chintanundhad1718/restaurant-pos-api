<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Resources\Catalog\BranchResource;
use App\Models\Branch;
use App\Models\Floor;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BranchController extends Controller
{
    /** PUT /api/branches/{id}: create or update. A new branch gets a "Ground Floor" so tables can be added. */
    public function upsert(Request $request, string $id): JsonResponse
    {
        BranchAccess::ensureValidId($id);
        $branch = Branch::firstOrNew(['public_id' => $id]);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'city' => ['required', 'string', 'min:2', 'max:60'],
            'code' => ['required', 'string', 'regex:/^[A-Z]{3}-[A-Z0-9]{2,5}$/', Rule::unique('branches', 'code')->ignore($branch->id)],
        ], [
            'code.regex' => 'Use a code like BLR-KOR (city, dash, short name).',
            'code.unique' => 'This code is already used.',
        ]);

        DB::transaction(function () use ($branch, $data) {
            $isNew = ! $branch->exists;
            $branch->fill($data + ['is_active' => $branch->is_active ?? true])->save();
            if ($isNew) {
                Floor::create(['branch_id' => $branch->id, 'public_id' => 'ground', 'name' => 'Ground Floor', 'position' => 0]);
            }
        });

        return (new BranchResource($branch))->response()->setStatusCode($branch->wasRecentlyCreated ? 201 : 200);
    }

    /** DELETE /api/branches/{id}. Refused for the own branch and while staff still work there. */
    public function destroy(Request $request, string $id): Response
    {
        $branch = Branch::where('public_id', $id)->firstOrFail();

        abort_if($branch->id === $request->user()->branch_id, 422, 'You cannot delete the branch you work at.');
        $staff = $branch->users()->count();
        abort_if($staff > 0, 422, "{$staff} staff member(s) work at this branch. Move them to another branch first.");

        // Floors, tables and printers of the branch are removed with it.
        $branch->delete();

        return response()->noContent();
    }
}
