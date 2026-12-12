<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Resources\Catalog\PrinterResource;
use App\Models\Printer;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PrinterController extends Controller
{
    /** PUT /api/branches/{branch}/printers/{id}: create or update a printer of the branch. */
    public function upsert(Request $request, string $branchId, string $id): JsonResponse
    {
        $branch = BranchAccess::resolve($request, $branchId);
        BranchAccess::ensureValidId($id);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'role' => ['required', 'in:receipt,kitchen,bar'],
            'connection' => ['required', 'in:network,usb'],
            'address' => ['nullable', 'string', 'max:100'],
            'enabled' => ['required', 'boolean'],
        ]);

        $printer = Printer::firstOrNew(['branch_id' => $branch->id, 'public_id' => $id]);
        $printer->fill($data)->save();

        return (new PrinterResource($printer))->response()->setStatusCode($printer->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $branchId, string $id): Response
    {
        $branch = BranchAccess::resolve($request, $branchId);
        Printer::where('branch_id', $branch->id)->where('public_id', $id)->firstOrFail()->delete();

        return response()->noContent();
    }
}
