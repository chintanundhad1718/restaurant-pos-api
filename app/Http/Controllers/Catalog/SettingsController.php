<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PUT /api/settings/{restaurant|billing|receipt}. The whole group is sent and saved.
 */
class SettingsController extends Controller
{
    public function update(Request $request, string $group): JsonResponse
    {
        $rules = match ($group) {
            'restaurant' => [
                'name' => ['required', 'string', 'max:120'],
                'legalName' => ['nullable', 'string', 'max:160'],
                'gstin' => ['nullable', 'string', 'regex:/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
                'fssai' => ['nullable', 'string', 'regex:/^\d{14}$/'],
                'phone' => ['nullable', 'string', 'max:30'],
                'email' => ['nullable', 'email', 'max:120'],
                'address' => ['nullable', 'string', 'max:300'],
            ],
            'billing' => [
                'serviceChargePercent' => ['required', 'numeric', 'min:0', 'max:100'],
                'serviceChargeDefault' => ['required', 'boolean'],
                'packingCharge' => ['required', 'numeric', 'min:0', 'max:10000'],
                'deliveryFee' => ['required', 'numeric', 'min:0', 'max:10000'],
                'chargesTaxRate' => ['required', 'numeric', 'min:0', 'max:100'],
                'maxDiscountPercent' => ['required', 'numeric', 'min:0', 'max:100'],
                'placeOfSupply' => ['required', 'string', 'max:60'],
                'upiVpa' => ['nullable', 'string', 'max:100'],
                'upiPayeeName' => ['nullable', 'string', 'max:100'],
            ],
            'receipt' => [
                'header' => ['nullable', 'string', 'max:200'],
                'footer' => ['nullable', 'string', 'max:200'],
                'showGstin' => ['required', 'boolean'],
                'showWaiter' => ['required', 'boolean'],
                'showHsn' => ['required', 'boolean'],
                'paperWidth' => ['required', 'in:58,80'],
            ],
            default => abort(404, 'Unknown settings group.'),
        };

        $validated = $request->validate($rules, [
            'gstin.regex' => 'Enter a valid 15 character GSTIN.',
            'fssai.regex' => 'The FSSAI licence number must be 14 digits.',
        ]);

        $value = [];
        foreach ($rules as $key => $rule) {
            $raw = $validated[$key] ?? null;
            $value[$key] = match (true) {
                in_array('boolean', $rule, true) => (bool) $raw,
                in_array('numeric', $rule, true) => $raw + 0,
                default => (string) $raw, // empty text comes back as "" like the frontend expects
            };
        }

        Setting::put($group, $value);

        return response()->json(['data' => Setting::group($group)]);
    }
}
