<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Resources\Catalog\TaxClassResource;
use App\Models\TaxClass;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TaxClassController extends Controller
{
    /** PUT /api/tax-classes/{id}: create or update. The frontend chooses the id. */
    public function upsert(Request $request, string $id): JsonResponse
    {
        BranchAccess::ensureValidId($id);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'inclusive' => ['required', 'boolean'],
            'hsnSac' => ['required', 'string', 'regex:/^(\d{4}|\d{6}|\d{8})$/'],
        ], ['hsnSac.regex' => 'Enter a 4, 6 or 8 digit HSN/SAC code.']);

        $tax = TaxClass::firstOrNew(['public_id' => $id]);
        $tax->fill([
            'name' => $data['name'],
            'rate' => $data['rate'],
            'inclusive' => $data['inclusive'],
            'hsn_sac' => $data['hsnSac'],
        ])->save();

        return (new TaxClassResource($tax))->response()->setStatusCode($tax->wasRecentlyCreated ? 201 : 200);
    }

    /** DELETE /api/tax-classes/{id}. Refused while menu items use the tax class. */
    public function destroy(string $id): Response
    {
        $tax = TaxClass::where('public_id', $id)->firstOrFail();

        $used = $tax->menuItems()->count();
        abort_if($used > 0, 422, "{$used} menu item(s) use this tax class. Move them to another tax class first.");

        $tax->delete();

        return response()->noContent();
    }
}
