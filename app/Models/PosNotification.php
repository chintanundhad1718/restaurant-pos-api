<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A notification shown in the bell menu of every terminal of a branch.
 * Read state is kept per staff member.
 */
class PosNotification extends Model
{
    protected $table = 'pos_notifications';

    protected $fillable = ['branch_id', 'public_id', 'type', 'title', 'message', 'href'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function readers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'pos_notification_reads', 'notification_id', 'user_id');
    }
}
