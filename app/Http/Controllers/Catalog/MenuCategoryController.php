<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Resources\Catalog\MenuCategoryResource;
use App\Models\MenuCategory;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class MenuCategoryController extends Controller
{
    /** PUT /api/menu/categories/{id}: create or update. A new category goes to the end of the list. */
    public function upsert(Request $request, string $id): JsonResponse
    {
        BranchAccess::ensureValidId($id);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'icon' => ['nullable', 'string', 'max:40'],
        ]);

        $category = MenuCategory::firstOrNew(['public_id' => $id]);
        $category->name = $data['name'];
        $category->icon = $data['icon'] ?? $category->icon ?? 'utensils';
        if (! $category->exists) {
            $category->position = (int) MenuCategory::max('position') + 1;
        }
        $category->save();

        return (new MenuCategoryResource($category))->response()->setStatusCode($category->wasRecentlyCreated ? 201 : 200);
    }

    /** DELETE /api/menu/categories/{id}. Refused while the category still has items. */
    public function destroy(string $id): Response
    {
        $category = MenuCategory::where('public_id', $id)->firstOrFail();

        $items = $category->items()->count();
        abort_if($items > 0, 422, "This category still has {$items} item(s). Move or delete them first.");

        $category->delete();

        return response()->noContent();
    }

    /** PUT /api/menu/category-order: the full list of category ids in the new order. */
    public function order(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['required', 'string', 'distinct', 'exists:menu_categories,public_id'],
        ]);

        abort_if(count($data['ids']) !== MenuCategory::count(), 422, 'Send every category id once.');

        DB::transaction(function () use ($data) {
            foreach ($data['ids'] as $position => $id) {
                MenuCategory::where('public_id', $id)->update(['position' => $position]);
            }
        });

        return response()->json([
            'data' => MenuCategoryResource::collection(MenuCategory::orderBy('position')->get()),
        ]);
    }
}
