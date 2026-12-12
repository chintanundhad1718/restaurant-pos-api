<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * login_attempts now also records password changes and resets:
 * method holds longer names (for example pwd_admin), and actor_id says who
 * made a change for someone else (an owner or manager on the Staff screen).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('login_attempts', function (Blueprint $table) {
            $table->string('method', 20)->change(); // password, pin, pwd_change, pwd_admin, reset_link, pwd_reset
            $table->foreignId('actor_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('login_attempts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('actor_id');
            $table->string('method', 10)->change();
        });
    }
};
