<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3: orders, order lines, kitchen tickets (KOTs), payments, the daily
 * order and KOT counters, and notifications.
 *
 * Ids made by the frontend (order, line, KOT and payment ids) are kept in
 * public_id, so a request that is sent twice never creates a second record.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Order and KOT numbers start again every business day, per branch.
        Schema::create('order_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->date('business_date');
            $table->unsignedInteger('next_order');
            $table->unsignedInteger('next_kot');
            $table->timestamps();
            $table->unique(['branch_id', 'business_date']);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40)->unique();
            $table->unsignedInteger('number');
            $table->date('business_date');
            $table->string('type', 10);
            $table->string('status', 10)->default('open');
            // The table id is kept as text too, so a closed order still shows its table after the table is deleted.
            $table->foreignId('dining_table_id')->nullable()->constrained()->nullOnDelete();
            $table->string('table_public_id', 40)->nullable();
            $table->unsignedSmallInteger('guests')->default(1);
            $table->string('waiter_code', 40)->nullable();
            $table->string('customer_name', 80)->default('');
            $table->string('customer_phone', 20)->default('');
            $table->string('customer_address', 300)->default('');
            $table->string('channel', 10)->default('direct');
            $table->string('discount_kind', 10)->nullable();
            $table->decimal('discount_value', 10, 2)->nullable();
            $table->string('discount_reason', 120)->nullable();
            $table->boolean('service_charge')->default(false);
            $table->boolean('held')->default(false);
            $table->json('split_plan')->nullable();
            $table->string('cancel_reason', 200)->nullable();
            // Bill saved when the order is closed, so later tax or charge changes never change it.
            $table->json('final_bill')->nullable();
            // Goes up on every change. Screens ignore live updates older than what they show.
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'business_date', 'number']);
            $table->index(['branch_id', 'status']);
        });

        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40);
            $table->unsignedSmallInteger('position');
            // Copy of the menu item at the time it was added. The item may change or be deleted later.
            $table->string('item_public_id', 40);
            $table->string('name', 120);
            $table->string('diet', 10);
            $table->string('variant_id', 40)->nullable();
            $table->string('variant_name', 60)->nullable();
            $table->json('addons');
            $table->decimal('unit_price', 10, 2);
            $table->unsignedSmallInteger('qty');
            $table->unsignedSmallInteger('sent_qty')->default(0);
            $table->string('note', 200)->default('');
            $table->string('tax_class_public_id', 40);
            $table->timestamps();
            $table->unique(['order_id', 'public_id']);
        });

        Schema::create('kots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40)->unique();
            $table->unsignedInteger('number');
            $table->string('status', 10)->default('new');
            $table->boolean('priority')->default(false);
            // A void ticket tells the kitchen to stop preparing items that were removed.
            $table->boolean('is_void')->default(false);
            // Items are only read and ticked as a whole ticket, so they are kept as JSON.
            $table->json('items');
            $table->timestamp('accepted_at', 3)->nullable();
            $table->timestamp('started_at', 3)->nullable();
            $table->timestamp('ready_at', 3)->nullable();
            $table->timestamp('served_at', 3)->nullable();
            $table->timestamp('created_at', 3)->nullable();
            $table->timestamp('updated_at', 3)->nullable();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40)->unique();
            $table->string('method', 10);
            $table->decimal('amount', 10, 2);
            $table->decimal('tip', 10, 2)->default(0);
            $table->decimal('tendered', 10, 2)->nullable();
            $table->decimal('change_given', 10, 2)->nullable();
            $table->string('reference', 300)->nullable();
            $table->string('status', 20);
            $table->decimal('refunded_amount', 10, 2)->default(0);
            $table->foreignId('cashier_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cashier_name', 80);
            $table->timestamp('created_at', 3)->nullable();
            $table->timestamp('updated_at', 3)->nullable();
        });

        Schema::create('pos_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40)->unique();
            $table->string('type', 20);
            $table->string('title', 120);
            $table->string('message', 300);
            $table->string('href', 100);
            $table->timestamp('created_at', 3)->nullable();
            $table->timestamp('updated_at', 3)->nullable();
            $table->index(['branch_id', 'created_at']);
        });

        // Read state is kept per staff member.
        Schema::create('pos_notification_reads', function (Blueprint $table) {
            $table->foreignId('notification_id')->constrained('pos_notifications')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['notification_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_notification_reads');
        Schema::dropIfExists('pos_notifications');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('kots');
        Schema::dropIfExists('order_lines');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('order_counters');
    }
};
