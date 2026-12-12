<?php

namespace App\Http\Controllers\Backoffice;

use App\Models\Branch;
use App\Models\CashShift;
use App\Support\OrderView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Cash drawer shift of one terminal (POS counter). Payments need an open shift
 * on the screen. Only one shift per terminal can be open.
 */
class CashShiftController extends BackofficeController
{
    /** POST /api/cash-shifts/start with {branchId, terminal, openingCash} */
    public function start(Request $request): JsonResponse
    {
        $branch = $this->branch($request);
        $data = $request->validate([
            'terminal' => ['required', 'string', 'max:40'],
            'openingCash' => ['required', 'numeric', 'min:0', 'max:1000000'],
        ]);

        $shift = DB::transaction(function () use ($branch, $data, $request) {
            // Lock the branch row so two terminals with the same name cannot both start a shift.
            Branch::whereKey($branch->id)->lockForUpdate()->first();
            abort_if(self::open($branch, $data['terminal']) !== null, 409, "A shift is already open on {$data['terminal']}.");

            return CashShift::create([
                'branch_id' => $branch->id,
                'terminal' => $data['terminal'],
                'opening_cash' => round((float) $data['openingCash'], 2),
                'started_at' => now(),
                'started_by' => $request->user()->id,
            ]);
        });

        return response()->json(['data' => self::view($shift, $data['terminal'])], 201);
    }

    /** POST /api/cash-shifts/end with {branchId, terminal} */
    public function end(Request $request): JsonResponse
    {
        $branch = $this->branch($request);
        $data = $request->validate(['terminal' => ['required', 'string', 'max:40']]);

        $shift = self::open($branch, $data['terminal']);
        abort_if($shift === null, 409, "No shift is open on {$data['terminal']}.");
        $shift->update(['ended_at' => now(), 'ended_by' => $request->user()->id]);

        return response()->json(['data' => self::view(null, $data['terminal'], $shift)]);
    }

    public static function open(Branch $branch, string $terminal): ?CashShift
    {
        return CashShift::where('branch_id', $branch->id)->where('terminal', $terminal)->whereNull('ended_at')->latest('started_at')->first();
    }

    /** Shift in the frontend shape (src/types/restaurant.ts Shift). */
    public static function view(?CashShift $open, string $terminal, ?CashShift $last = null): array
    {
        return [
            'status' => $open !== null ? 'active' : 'closed',
            'startedAt' => OrderView::time($open?->started_at),
            'terminal' => $terminal,
            'openingCash' => ($open ?? $last)?->opening_cash ?? 0,
        ];
    }
}
