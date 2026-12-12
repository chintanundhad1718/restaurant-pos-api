<?php

namespace App\Http\Controllers\Orders;

use App\Http\Controllers\Controller;
use App\Models\PosNotification;
use App\Support\BranchAccess;
use App\Support\OrderView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Notifications of a branch. Read state is per staff member. */
class NotificationController extends Controller
{
    private const LIMIT = 30;

    /** GET /api/notifications?branchId= */
    public function index(Request $request): JsonResponse
    {
        $branch = BranchAccess::resolve($request, $request->query('branchId'));
        $user = $request->user();

        $items = PosNotification::with(['readers' => fn ($q) => $q->where('users.id', $user->id)])
            ->where('branch_id', $branch->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::LIMIT)->get();

        return response()->json(['data' => $items->map(fn (PosNotification $n) => OrderView::notification($n, $user))->values()]);
    }

    /** POST /api/notifications/{id}/read */
    public function read(Request $request, string $id): Response
    {
        BranchAccess::ensureValidId($id);
        $notification = PosNotification::where('public_id', $id)->firstOrFail();
        BranchAccess::resolve($request, $notification->branch->public_id);
        $notification->readers()->syncWithoutDetaching([$request->user()->id]);

        return response()->noContent();
    }

    /** POST /api/notifications/read-all {branchId} */
    public function readAll(Request $request): Response
    {
        $request->validate(['branchId' => ['nullable', 'string', 'max:40']]);
        $branch = BranchAccess::resolve($request, $request->input('branchId'));
        $ids = PosNotification::where('branch_id', $branch->id)->orderByDesc('id')->limit(self::LIMIT)->pluck('id');
        $request->user()->belongsToMany(PosNotification::class, 'pos_notification_reads', 'user_id', 'notification_id')->syncWithoutDetaching($ids);

        return response()->noContent();
    }
}
