<?php

namespace App\Support;

use App\Events\BackofficeChanged;
use App\Events\NotificationCreated;
use App\Events\OrderChanged;
use App\Events\OrderRemoved;
use App\Events\SampleDataReset;
use App\Models\Branch;
use App\Models\Order;
use App\Models\PosNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends live updates to the other terminals of a branch (Laravel Reverb).
 *
 * A change is already saved when this runs. When the WebSocket server is down
 * the change must still succeed, so a failed send is only logged. Screens catch
 * up when they reconnect or come back into view.
 */
class Live
{
    public static function orderChanged(Order $order): void
    {
        self::send(fn () => event(new OrderChanged($order->fresh(['branch', ...Order::WITH]))));
    }

    public static function orderRemoved(Branch $branch, string $orderId): void
    {
        self::send(fn () => event(new OrderRemoved($branch->public_id, $orderId)));
    }

    /** Saves a notification for the branch and sends it to every terminal. */
    public static function notify(Branch $branch, string $type, string $title, string $message, string $href): PosNotification
    {
        $notification = PosNotification::create([
            'branch_id' => $branch->id,
            'public_id' => 'ntf_'.Str::lower(Str::ulid()),
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'href' => $href,
        ]);
        self::send(fn () => event(new NotificationCreated($notification, $branch->public_id)));

        return $notification;
    }

    /**
     * Back office data changed. Inventory belongs to one branch; customers, staff
     * and roles are shared, so every branch is told.
     */
    public static function backofficeChanged(string $area, ?Branch $branch = null): void
    {
        $branches = $branch === null ? Branch::pluck('public_id')->all() : [$branch->public_id];
        foreach ($branches as $publicId) {
            self::send(fn () => event(new BackofficeChanged($publicId, $area)));
        }
    }

    private static function send(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            Log::warning('Live update not sent: '.$e->getMessage());
        }
    }

    /** All data was put back to the sample data: every terminal of every branch reloads. */
    public static function sampleDataReset(): void
    {
        foreach (Branch::pluck('public_id') as $publicId) {
            self::send(fn () => event(new SampleDataReset($publicId)));
        }
    }
}
