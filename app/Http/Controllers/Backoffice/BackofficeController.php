<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Support\BackofficeView;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/backoffice?branchId=: inventory, customers, staff and role permissions,
 * limited to what the staff member may see (see BackofficeView::snapshot).
 *
 * The write controllers extend this class and answer with the same snapshot.
 */
class BackofficeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $request->validate(['branchId' => ['nullable', 'string', 'max:40']]);

        return $this->snapshot($request, $this->branch($request));
    }

    /** Branch from ?branchId= or the body; the staff member's own branch when not given. */
    protected function branch(Request $request): Branch
    {
        $id = $request->query('branchId', $request->input('branchId'));

        return BranchAccess::resolve($request, is_string($id) && $id !== '' ? $id : null);
    }

    protected function snapshot(Request $request, Branch $branch, int $status = 200): JsonResponse
    {
        return response()->json(['data' => BackofficeView::snapshot($request->user(), $branch)], $status);
    }
}
