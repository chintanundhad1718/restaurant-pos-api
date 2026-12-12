<?php

namespace App\Http\Controllers\Backoffice;

use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Support\BranchAccess;
use App\Support\Live;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Customers and loyalty points. Customers are shared by all branches.
 * Points only change through points(), which writes a loyalty entry.
 */
class CustomerController extends BackofficeController
{
    /** PUT /api/customers/{id}: create or update. Points and past visits are kept by the server. */
    public function save(Request $request, string $id): JsonResponse
    {
        $branch = $this->branch($request);
        BranchAccess::ensureValidId($id);
        $customer = Customer::firstOrNew(['public_id' => $id]);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['required', 'string', 'max:20', Phone::mobileRule()],
            'email' => ['nullable', 'email', 'max:120'],
            'notes' => ['nullable', 'string', 'max:300'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'min:1', 'max:20'],
        ], [
            'name.min' => "Enter the customer's name.",
            'notes.max' => 'Keep notes under 300 characters.',
        ]);

        $key = Phone::mobile($data['phone']);
        if (Customer::where('phone_key', $key)->where('id', '!=', $customer->id ?? 0)->exists()) {
            return response()->json(['message' => 'Another customer has this number.', 'errors' => ['phone' => ['Another customer has this number.']]], 422);
        }

        $customer->fill([
            'name' => trim($data['name']),
            'phone' => trim($data['phone']),
            'phone_key' => $key,
            'email' => trim((string) ($data['email'] ?? '')),
            'notes' => trim((string) ($data['notes'] ?? '')),
            'tags' => array_values(array_unique(array_map('trim', $data['tags'] ?? []))),
        ])->save();

        Live::backofficeChanged('customers');

        return $this->snapshot($request, $branch, $customer->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $branch = $this->branch($request);
        Customer::where('public_id', $id)->firstOrFail()->delete();
        Live::backofficeChanged('customers');

        return $this->snapshot($request, $branch);
    }

    /**
     * POST /api/customers/{id}/points: add (positive) or redeem (negative) points.
     * The entry id comes from the screen, so a repeated request changes points once.
     */
    public function points(Request $request, string $id): JsonResponse
    {
        $branch = $this->branch($request);

        $data = $request->validate([
            'id' => ['required', 'string', 'regex:'.BranchAccess::ID_PATTERN],
            'points' => ['required', 'integer', 'not_in:0', 'between:-100000,100000'],
            'reason' => ['required', 'string', 'min:3', 'max:120'],
        ], [
            'points.not_in' => 'Enter a whole number of points.',
            'points.integer' => 'Enter a whole number of points.',
            'reason.min' => 'Enter a reason.',
        ]);

        if (LoyaltyEntry::where('public_id', $data['id'])->exists()) {
            return $this->snapshot($request, $branch);
        }

        DB::transaction(function () use ($id, $data, $request) {
            $customer = Customer::where('public_id', $id)->lockForUpdate()->firstOrFail();
            $points = (int) $data['points'];
            if ($points < 0 && -$points > $customer->loyalty_points) {
                abort(422, "Only {$customer->loyalty_points} points available.");
            }
            $customer->increment('loyalty_points', $points);
            LoyaltyEntry::create([
                'customer_id' => $customer->id,
                'public_id' => $data['id'],
                'points' => $points,
                'reason' => trim($data['reason']),
                'created_by' => $request->user()->id,
                'at' => now(),
            ]);
        });

        Live::backofficeChanged('customers');

        return $this->snapshot($request, $branch);
    }
}
