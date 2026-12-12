<?php

namespace App\Http\Controllers\Backoffice;

use App\Models\Branch;
use App\Models\Ingredient;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Support\BackofficeView;
use App\Support\BranchAccess;
use App\Support\Live;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Ingredients, stock changes, suppliers and purchases of one branch (?branchId=).
 *
 * Stock only changes through adjust() and purchase(), each of which writes a
 * stock movement in the same transaction, so the movement log always adds up
 * to the stock. Stock never goes below 0.
 */
class InventoryController extends BackofficeController
{
    public const UNITS = ['kg', 'g', 'L', 'ml', 'pcs', 'pack'];

    /** Reasons a person can give. "purchase" here means bought without a PO. */
    public const REASONS = ['purchase', 'usage', 'wastage', 'correction', 'transfer'];

    public const GST_RATES = [0, 5, 12, 18, 28];

    /** PUT /api/inventory/ingredients/{id}: create or update. Stock is only set when the ingredient is new. */
    public function saveIngredient(Request $request, string $id): JsonResponse
    {
        $branch = $this->branch($request);
        BranchAccess::ensureValidId($id);
        $ingredient = Ingredient::firstOrNew(['branch_id' => $branch->id, 'public_id' => $id]);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'category' => ['required', 'string', 'min:2', 'max:60'],
            'unit' => ['required', Rule::in(self::UNITS)],
            'stock' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'reorderLevel' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'costPerUnit' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'supplierId' => ['required', 'string', Rule::exists('suppliers', 'public_id')->where('branch_id', $branch->id)],
        ], [
            'costPerUnit.gt' => 'Enter the cost per unit.',
            'supplierId.exists' => 'Choose a supplier.',
        ]);

        $name = trim($data['name']);
        $taken = Ingredient::where('branch_id', $branch->id)->where('id', '!=', $ingredient->id ?? 0)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists();
        if ($taken) {
            return response()->json(['message' => 'This ingredient already exists.', 'errors' => ['name' => ['This ingredient already exists.']]], 422);
        }

        DB::transaction(function () use ($ingredient, $data, $name, $branch, $request) {
            $isNew = ! $ingredient->exists;
            $ingredient->fill([
                'name' => $name,
                'category' => trim($data['category']),
                'unit' => $data['unit'],
                'reorder_level' => self::round3((float) $data['reorderLevel']),
                'cost_per_unit' => round((float) $data['costPerUnit'], 2),
                'supplier_public_id' => $data['supplierId'],
            ]);
            if ($isNew) {
                $ingredient->stock = self::round3((float) ($data['stock'] ?? 0));
            }
            $ingredient->save();

            // Opening stock is logged too, so the movements add up to the stock.
            if ($isNew && $ingredient->stock > 0) {
                $this->logMovement($branch, $ingredient, $ingredient->stock, 'correction', 'Opening stock', $request);
            }
        });

        Live::backofficeChanged('inventory', $branch);

        return $this->snapshot($request, $branch, $ingredient->wasRecentlyCreated ? 201 : 200);
    }

    public function deleteIngredient(Request $request, string $id): JsonResponse
    {
        $branch = $this->branch($request);
        Ingredient::where('branch_id', $branch->id)->where('public_id', $id)->firstOrFail()->delete();
        Live::backofficeChanged('inventory', $branch);

        return $this->snapshot($request, $branch);
    }

    /**
     * POST /api/inventory/ingredients/{id}/adjust: add or remove stock with a reason.
     * The movement id comes from the screen, so sending the same request twice changes stock once.
     */
    public function adjust(Request $request, string $id): JsonResponse
    {
        $branch = $this->branch($request);

        $data = $request->validate([
            'id' => ['required', 'string', 'regex:'.BranchAccess::ID_PATTERN],
            'change' => ['required', 'numeric', 'not_in:0', 'between:-1000000,1000000'],
            'reason' => ['required', Rule::in(self::REASONS)],
            'note' => ['nullable', 'string', 'max:200'],
        ], ['change.not_in' => 'Enter a quantity greater than 0.']);

        if (StockMovement::where('public_id', $data['id'])->exists()) {
            return $this->snapshot($request, $branch);
        }

        $alert = DB::transaction(function () use ($branch, $id, $data, $request) {
            $ingredient = Ingredient::where('branch_id', $branch->id)->where('public_id', $id)->lockForUpdate()->firstOrFail();
            $change = self::round3((float) $data['change']);
            if ($change < 0 && -$change > $ingredient->stock) {
                abort(422, "Only {$this->qty($ingredient->stock)} {$ingredient->unit} in stock.");
            }

            $before = $ingredient->stock;
            $ingredient->stock = max(0, self::round3($before + $change));
            $ingredient->save();
            $this->logMovement($branch, $ingredient, self::round3($ingredient->stock - $before), $data['reason'], trim((string) ($data['note'] ?? '')), $request, $data['id']);

            // Tell the branch once, when stock falls to the reorder level or below.
            return $before > $ingredient->reorder_level && $ingredient->stock <= $ingredient->reorder_level ? $ingredient : null;
        });

        if ($alert !== null) {
            $this->lowStockAlert($branch, $alert);
        }
        Live::backofficeChanged('inventory', $branch);

        return $this->snapshot($request, $branch);
    }

    /** PUT /api/inventory/suppliers/{id} */
    public function saveSupplier(Request $request, string $id): JsonResponse
    {
        $branch = $this->branch($request);
        BranchAccess::ensureValidId($id);
        $supplier = Supplier::firstOrNew(['branch_id' => $branch->id, 'public_id' => $id]);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'contactPerson' => ['nullable', 'string', 'max:80'],
            'phone' => ['required', 'string', 'max:20', fn ($a, $v, $fail) => is_string($v) && Phone::isPhone($v) ? null : $fail('Enter a valid phone number.')],
            'email' => ['nullable', 'email', 'max:120'],
            'gstin' => ['nullable', 'string', 'regex:/^\d{2}[A-Z]{5}\d{4}[A-Z][A-Z0-9]Z[A-Z0-9]$/'],
            'supplies' => ['nullable', 'string', 'max:200'],
            'leadTimeDays' => ['required', 'integer', 'min:0', 'max:60'],
        ], [
            'gstin.regex' => 'GSTIN should look like 29ABCDE1234F1Z5.',
        ]);

        $supplier->fill([
            'name' => trim($data['name']),
            'contact_person' => trim((string) ($data['contactPerson'] ?? '')),
            'phone' => trim($data['phone']),
            'email' => trim((string) ($data['email'] ?? '')),
            'gstin' => (string) ($data['gstin'] ?? ''),
            'supplies' => trim((string) ($data['supplies'] ?? '')),
            'lead_time_days' => $data['leadTimeDays'],
        ])->save();

        Live::backofficeChanged('inventory', $branch);

        return $this->snapshot($request, $branch, $supplier->wasRecentlyCreated ? 201 : 200);
    }

    /** Refused while ingredients still use the supplier. Past purchases keep the supplier name. */
    public function deleteSupplier(Request $request, string $id): JsonResponse
    {
        $branch = $this->branch($request);
        $supplier = Supplier::where('branch_id', $branch->id)->where('public_id', $id)->firstOrFail();
        $linked = Ingredient::where('branch_id', $branch->id)->where('supplier_public_id', $id)->count();
        abort_if($linked > 0, 409, "{$supplier->name} is still the supplier of {$linked} ingredient(s). Change their supplier first.");
        $supplier->delete();
        Live::backofficeChanged('inventory', $branch);

        return $this->snapshot($request, $branch);
    }

    /**
     * POST /api/inventory/purchases: records goods received. Every line is added to
     * stock and the cost per unit becomes the new rate. The PO number comes from the server.
     * With autoInvoice the supplier invoice number is made here too (see autoInvoiceNo).
     */
    public function purchase(Request $request): JsonResponse
    {
        $branch = $this->branch($request);

        $data = $request->validate([
            'id' => ['required', 'string', 'regex:'.BranchAccess::ID_PATTERN],
            'supplierId' => ['required', 'string', Rule::exists('suppliers', 'public_id')->where('branch_id', $branch->id)],
            'autoInvoice' => ['sometimes', 'boolean'],
            'invoiceNo' => ['exclude_if:autoInvoice,true', 'required', 'string', 'min:2', 'max:60'],
            'date' => ['nullable', 'date'],
            'gstRate' => ['required', 'numeric', Rule::in(self::GST_RATES)],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.ingredientId' => ['required', 'string', 'distinct', Rule::exists('ingredients', 'public_id')->where('branch_id', $branch->id)],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'lines.*.rate' => ['required', 'numeric', 'gt:0', 'max:1000000'],
        ], [
            'supplierId.exists' => 'Choose a supplier.',
            'invoiceNo.required' => 'Enter the supplier invoice number.',
            'lines.*.ingredientId.distinct' => 'Each ingredient should appear once.',
            'lines.*.ingredientId.exists' => 'Choose an ingredient.',
            'lines.*.qty.gt' => 'Quantity and rate must be more than 0.',
            'lines.*.rate.gt' => 'Quantity and rate must be more than 0.',
        ]);

        $existing = Purchase::where('public_id', $data['id'])->first();
        if ($existing !== null) {
            // Sent twice (for example after a timeout): nothing is added again.
            return response()->json(['data' => BackofficeView::snapshot($request->user(), $branch), 'number' => BackofficeView::poNumber($existing->number)]);
        }

        $purchase = DB::transaction(function () use ($branch, $data, $request) {
            $number = (int) Purchase::where('branch_id', $branch->id)->lockForUpdate()->max('number') + 1;
            $date = isset($data['date']) ? Carbon::parse($data['date'])->utc() : now();
            $ingredients = Ingredient::where('branch_id', $branch->id)
                ->whereIn('public_id', array_column($data['lines'], 'ingredientId'))
                ->lockForUpdate()->get()->keyBy('public_id');
            $lines = array_map(fn (array $l) => [
                'ingredientId' => $l['ingredientId'],
                'name' => $ingredients[$l['ingredientId']]->name,
                'qty' => self::round3((float) $l['qty']),
                'rate' => round((float) $l['rate'], 2),
            ], $data['lines']);

            $purchase = Purchase::create([
                'branch_id' => $branch->id,
                'public_id' => $data['id'],
                'number' => $number,
                'supplier_public_id' => $data['supplierId'],
                'supplier_name' => Supplier::where('branch_id', $branch->id)->where('public_id', $data['supplierId'])->value('name'),
                'invoice_no' => ($data['autoInvoice'] ?? false) ? self::autoInvoiceNo($date, $number) : trim($data['invoiceNo']),
                'date' => $date,
                'lines' => $lines,
                'gst_rate' => $data['gstRate'],
                'received_by' => $request->user()->name,
                'created_by' => $request->user()->id,
            ]);

            foreach ($lines as $line) {
                $ingredient = $ingredients[$line['ingredientId']];
                $ingredient->stock = self::round3($ingredient->stock + $line['qty']);
                $ingredient->cost_per_unit = $line['rate'];
                $ingredient->save();
                $this->logMovement($branch, $ingredient, $line['qty'], 'purchase', BackofficeView::poNumber($number), $request);
            }

            return $purchase;
        });

        Live::backofficeChanged('inventory', $branch);

        return response()->json([
            'data' => BackofficeView::snapshot($request->user(), $branch),
            'number' => BackofficeView::poNumber($purchase->number),
        ], 201);
    }

    private function logMovement(Branch $branch, Ingredient $ingredient, float $change, string $reason, string $note, Request $request, ?string $publicId = null): void
    {
        StockMovement::create([
            'branch_id' => $branch->id,
            'public_id' => $publicId ?? 'mv_'.Str::lower((string) Str::ulid()),
            'ingredient_public_id' => $ingredient->public_id,
            'name' => $ingredient->name,
            'unit' => $ingredient->unit,
            'change' => $change,
            'reason' => $reason,
            'note' => $note,
            'by_name' => $request->user()->name,
            'created_by' => $request->user()->id,
            'at' => now(),
        ]);
    }

    private function lowStockAlert(Branch $branch, Ingredient $ingredient): void
    {
        $title = $ingredient->stock <= 0 ? "Out of stock: {$ingredient->name}" : "Low stock: {$ingredient->name}";
        Live::notify(
            $branch,
            'low_stock',
            $title,
            "{$this->qty($ingredient->stock)} {$ingredient->unit} left. Reorder level is {$this->qty($ingredient->reorder_level)} {$ingredient->unit}.",
            '/inventory',
        );
    }

    private function qty(float $n): string
    {
        return rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
    }

    private static function round3(float $n): float
    {
        return round($n, 3);
    }

    /**
     * Invoice number made by the system when the supplier gave none: INV-YYYYMMDD-NNNN,
     * the purchase date in the restaurant time zone and the PO number. The PO number is
     * unique in the branch, so this number is unique too.
     */
    public static function autoInvoiceNo(Carbon $date, int $number): string
    {
        return sprintf('INV-%s-%04d', $date->copy()->setTimezone(config('pos.timezone'))->format('Ymd'), $number);
    }
}
