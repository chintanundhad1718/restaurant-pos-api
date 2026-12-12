<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Turns the default users table into the staff table: role, branch, PIN and lockout fields.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('staff_code', 20)->nullable()->unique()->after('id'); // matches the frontend id, for example stf_104
            $table->foreignId('branch_id')->nullable()->after('staff_code')->constrained()->nullOnDelete();
            $table->string('role', 20)->default('waiter')->after('email')->index();
            $table->string('phone', 15)->nullable()->unique()->after('role');
            $table->string('pin')->nullable()->after('password'); // hashed, never stored as plain digits
            $table->boolean('is_active')->default(true)->after('pin');
            $table->unsignedTinyInteger('failed_pin_attempts')->default(0)->after('is_active');
            $table->timestamp('locked_until')->nullable()->after('failed_pin_attempts');
            $table->timestamp('last_login_at')->nullable()->after('locked_until');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
            $table->dropUnique(['staff_code']);
            $table->dropUnique(['phone']);
            $table->dropIndex(['role']);
            $table->dropColumn(['staff_code', 'role', 'phone', 'pin', 'is_active', 'failed_pin_attempts', 'locked_until', 'last_login_at']);
        });
    }
};
