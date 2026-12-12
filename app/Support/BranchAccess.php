<?php

namespace App\Support;

use App\Enums\StaffRole;
use App\Models\Branch;
use Illuminate\Http\Request;

/**
 * Finds the branch a request works on and checks the staff member may use it.
 * The owner may use every branch. Everybody else only their own branch.
 */
class BranchAccess
{
    /** Regex for public ids sent in URLs and bodies. */
    public const ID_PATTERN = '/^[A-Za-z0-9_\-]{1,40}$/';

    public static function resolve(Request $request, ?string $publicId = null): Branch
    {
        $user = $request->user();

        $branch = $publicId === null
            ? $user->branch
            : Branch::where('public_id', $publicId)->first();

        abort_if($branch === null, 404, 'Branch not found.');
        abort_if(
            $user->role !== StaffRole::Owner && $branch->id !== $user->branch_id,
            403,
            'You can only work with your own branch.',
        );

        return $branch;
    }

    /** Stops the request with 404 when a public id in the URL is not a valid id. */
    public static function ensureValidId(string $publicId): void
    {
        abort_unless((bool) preg_match(self::ID_PATTERN, $publicId), 404, 'Not found.');
    }
}
