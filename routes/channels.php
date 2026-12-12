<?php

use App\Enums\StaffRole;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
| One private channel per branch: private-branch.{branch public id}.
| Orders, kitchen tickets, payments and notifications of the branch are sent here.
| The owner may listen to every branch, everybody else only to their own branch.
*/
Broadcast::channel('branch.{branchId}', function (User $user, string $branchId) {
    $branch = Branch::where('public_id', $branchId)->first();

    return $branch !== null && ($user->role === StaffRole::Owner || $branch->id === $user->branch_id);
});
