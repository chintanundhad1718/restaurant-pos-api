<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Resources\Catalog\BranchResource;
use App\Http\Resources\Catalog\DiningTableResource;
use App\Http\Resources\Catalog\FloorResource;
use App\Http\Resources\Catalog\MenuCategoryResource;
use App\Http\Resources\Catalog\MenuItemResource;
use App\Http\Resources\Catalog\PrinterResource;
use App\Http\Resources\Catalog\TaxClassResource;
use App\Models\Branch;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Setting;
use App\Models\TaxClass;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    /**
     * GET /api/catalog?branch=br_kor
     *
     * Everything the app needs at start: settings, branches, tax classes and menu
     * (shared by all branches), plus floors, tables and printers of one branch.
     * Without ?branch the staff member's own branch is used.
     */
    public function show(Request $request): JsonResponse
    {
        $branch = BranchAccess::resolve($request, $request->query('branch'));

        return response()->json(['data' => [
            'branch' => $branch->public_id,
            'restaurant' => Setting::group('restaurant'),
            'billing' => Setting::group('billing'),
            'receipt' => Setting::group('receipt'),
            'branches' => BranchResource::collection(Branch::orderBy('id')->get()),
            'taxClasses' => TaxClassResource::collection(TaxClass::orderBy('id')->get()),
            'categories' => MenuCategoryResource::collection(MenuCategory::orderBy('position')->orderBy('id')->get()),
            'items' => MenuItemResource::collection(
                MenuItem::with(['category', 'taxClass', 'variants', 'addonGroups.options'])->orderBy('position')->orderBy('id')->get(),
            ),
            'floors' => FloorResource::collection($branch->floors),
            'tables' => DiningTableResource::collection($branch->tables()->with('floor')->orderBy('id')->get()),
            'printers' => PrinterResource::collection($branch->printers()->orderBy('id')->get()),
        ]]);
    }
}
