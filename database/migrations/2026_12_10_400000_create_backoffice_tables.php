<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Back office: inventory (per branch), customers and loyalty (whole business),
     * staff clock records and cash drawer shifts.
     *
     * Public ids are the ids the frontend creates (for example ing_paneer), so a
     * screen can save a new record with PUT .../{id} like the catalog does.
     */
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40);
            $table->string('name', 120);
            $table->string('contact_person', 80)->default('');
            $table->string('phone', 20)->default('');
            $table->string('email', 120)->default('');
            $table->string('gstin', 15)->default('');
            $table->string('supplies', 200)->default('');
            $table->unsignedSmallInteger('lead_time_days')->default(1);
            $table->timestamps();
            $table->unique(['branch_id', 'public_id']);
        });

        Schema::create('ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40);
            $table->string('name', 120);
            $table->string('category', 60);
            $table->string('unit', 10);
            $table->decimal('stock', 12, 3)->default(0);
            $table->decimal('reorder_level', 12, 3)->default(0);
            $table->decimal('cost_per_unit', 10, 2)->default(0);
            // Kept as text: a deleted supplier must not break the ingredient.
            $table->string('supplier_public_id', 40)->default('');
            $table->timestamps();
            $table->unique(['branch_id', 'public_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40)->unique();
            $table->string('ingredient_public_id', 40);
            // Name and unit when the movement was saved, so history stays readable after a delete.
            $table->string('name', 120);
            $table->string('unit', 10);
            $table->decimal('change', 12, 3);
            $table->string('reason', 20);
            $table->string('note', 200)->default('');
            $table->string('by_name', 80);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('at', 3);
            $table->index(['branch_id', 'at']);
        });

        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40)->unique();
            $table->unsignedInteger('number');
            $table->string('supplier_public_id', 40);
            $table->string('supplier_name', 120);
            $table->string('invoice_no', 60);
            $table->timestamp('date', 3);
            // [{ingredientId, name, qty, rate}]: a purchase is never edited, so a JSON list is enough.
            $table->json('lines');
            $table->decimal('gst_rate', 5, 2)->default(0);
            $table->string('received_by', 80);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'number']);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->string('name', 80);
            $table->string('phone', 20);
            // Last 10 digits of the phone. Orders are linked to customers by this number.
            $table->string('phone_key', 10)->unique();
            $table->string('email', 120)->default('');
            $table->string('notes', 500)->default('');
            $table->json('tags');
            $table->unsignedInteger('loyalty_points')->default(0);
            $table->unsignedInteger('past_visits')->default(0);
            $table->decimal('past_spend', 12, 2)->default(0);
            $table->timestamp('last_visit')->nullable();
            $table->timestamps();
        });

        Schema::create('loyalty_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40)->unique();
            $table->integer('points');
            $table->string('reason', 120);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('at', 3);
        });

        // Clock in and clock out of each staff member.
        Schema::create('attendance', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamp('clock_in', 3);
            $table->timestamp('clock_out', 3)->nullable();
            $table->index(['branch_id', 'clock_in']);
        });

        // Cash drawer shift of one terminal. Only one open shift per terminal.
        Schema::create('cash_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('terminal', 40);
            $table->decimal('opening_cash', 10, 2);
            $table->timestamp('started_at', 3);
            $table->timestamp('ended_at', 3)->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['branch_id', 'terminal', 'ended_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->date('joined_on')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('joined_on');
        });
        Schema::dropIfExists('cash_shifts');
        Schema::dropIfExists('attendance');
        Schema::dropIfExists('loyalty_entries');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('purchases');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('ingredients');
        Schema::dropIfExists('suppliers');
    }
};
