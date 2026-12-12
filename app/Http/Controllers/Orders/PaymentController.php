<?php

namespace App\Http\Controllers\Orders;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Support\Billing;
use App\Support\BranchAccess;
use App\Support\Live;
use App\Support\Money;
use App\Support\OrderView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Payments are only recorded here: the cashier takes the money (cash, UPI or
 * card terminal) and the app records the result. There is no payment gateway.
 */
class PaymentController extends Controller
{
    private const EPSILON = 0.001;

    /** POST /api/orders/{id}/payments */
    public function store(Request $request, string $orderId): JsonResponse
    {
        BranchAccess::ensureValidId($orderId);
        $data = $request->validate([
            'id' => ['required', 'string', 'regex:'.BranchAccess::ID_PATTERN],
            'method' => ['required', 'in:cash,upi,card'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'tip' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'tendered' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'reference' => ['nullable', 'string', 'max:200'],
            'status' => ['required', 'in:paid,failed'],
        ]);

        $failed = null;
        $order = DB::transaction(function () use ($request, $orderId, $data, &$failed) {
            $order = Order::with(['lines', 'payments', 'branch'])->where('public_id', $orderId)->lockForUpdate()->first();
            abort_if($order === null, 404, 'Order not found. Reload and try again.');
            $user = $request->user();
            abort_if($user->role !== StaffRole::Owner && $order->branch_id !== $user->branch_id, 403, 'You can only work with your own branch.');

            // Same id means the same attempt: never record it twice.
            $existing = Payment::where('public_id', $data['id'])->first();
            if ($existing !== null) {
                abort_if($existing->order_id !== $order->id, 409, 'This payment belongs to another order.');

                return $order;
            }
            abort_unless($order->isActive(), 409, "Order #{$order->number} is already closed. Reload to see it.");

            $amount = Billing::round2((float) $data['amount']);
            $tip = Billing::round2((float) ($data['tip'] ?? 0));
            $tendered = null;
            $change = null;

            if ($data['status'] === 'paid') {
                $due = Billing::round2(max(Billing::forOrder($order)['total'] - $order->paidAmount(), 0));
                abort_if($amount > $due + self::EPSILON, 422, 'Amount cannot be more than the balance due ('.Money::inr($due).').');
                abort_if($tip > $amount, 422, 'Tip looks too high. Please check.');
                if ($data['method'] === 'cash') {
                    $charge = Billing::round2($amount + $tip);
                    $tendered = Billing::round2((float) ($data['tendered'] ?? 0));
                    abort_if($tendered < $charge - self::EPSILON, 422, 'Cash received must be at least '.Money::inr($charge).'.');
                    $change = Billing::round2($tendered - $charge);
                }
            }

            $payment = $order->payments()->create([
                'public_id' => $data['id'],
                'method' => $data['method'],
                'amount' => $amount,
                'tip' => $tip,
                'tendered' => $tendered,
                'change_given' => $change,
                'reference' => $data['reference'] ?? null,
                'status' => $data['status'],
                'refunded_amount' => 0,
                'cashier_id' => $user->id,
                'cashier_name' => $user->name,
            ]);
            $order->increment('version');
            if ($payment->status === 'failed') {
                $failed = $payment;
            }

            return $order;
        });

        Live::orderChanged($order);
        if ($failed !== null) {
            $method = ['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card'][$failed->method];
            Live::notify($order->branch, 'payment_failed', "{$method} payment failed", "Order #{$order->number} · ".Money::inr($failed->amount).' not received. Retry or use another method.', '/payments');
        }

        $order = $order->fresh(Order::WITH);

        return response()->json(['data' => OrderView::withPayments($order) + [
            'payment' => OrderView::payment($order->payments->firstWhere('public_id', $data['id']), $order),
        ]], 201);
    }

    /** POST /api/payments/{id}/refund {amount, reason} */
    public function refund(Request $request, string $id): JsonResponse
    {
        BranchAccess::ensureValidId($id);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'reason' => ['required', 'string', 'max:150'],
        ]);
        $reason = trim($data['reason']);
        abort_if($reason === '', 422, 'Enter a reason for the refund.');

        $order = DB::transaction(function () use ($request, $id, $data, $reason) {
            $orderId = Payment::where('public_id', $id)->value('order_id');
            abort_if($orderId === null, 404, 'Payment not found. Reload and try again.');
            $order = Order::with('branch')->lockForUpdate()->findOrFail($orderId);
            $user = $request->user();
            abort_if($user->role !== StaffRole::Owner && $order->branch_id !== $user->branch_id, 403, 'You can only work with your own branch.');

            $payment = Payment::where('public_id', $id)->firstOrFail();
            abort_unless(in_array($payment->status, ['paid', 'partially_refunded'], true), 422, 'This payment cannot be refunded.');
            $left = Billing::round2($payment->amount - $payment->refunded_amount);
            $amount = Billing::round2((float) $data['amount']);
            abort_if($amount > $left + self::EPSILON, 422, 'You can refund up to '.Money::inr($left).' on this payment.');

            $refunded = min($payment->amount, Billing::round2($payment->refunded_amount + $amount));
            $payment->update([
                'refunded_amount' => $refunded,
                'status' => $refunded >= $payment->amount - self::EPSILON ? 'refunded' : 'partially_refunded',
                'reference' => $payment->reference ? "{$payment->reference} · Refund: {$reason}" : "Refund: {$reason}",
            ]);
            $order->increment('version');

            return $order;
        });

        Live::orderChanged($order);

        return response()->json(['data' => OrderView::withPayments($order->fresh(Order::WITH))]);
    }
}
