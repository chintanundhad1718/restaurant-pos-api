<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2: settings, tax classes, menu, floors, tables and printers.
 *
 * Every record has a public_id. It is the id the frontend uses (for example
 * "mn_butter_chicken" or "T5"), so orders saved in the browser keep pointing
 * at the right records.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->string('public_id', 40)->nullable()->unique()->after('id');
        });

        // One row per group: restaurant, billing, receipt.
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->json('value');
            $table->timestamps();
        });

        Schema::create('tax_classes', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->string('name', 80);
            $table->decimal('rate', 5, 2);
            $table->boolean('inclusive')->default(false);
            $table->string('hsn_sac', 10)->nullable();
            $table->timestamps();
        });

        Schema::create('menu_categories', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->string('name', 60);
            $table->string('icon', 40)->default('utensils');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('menu_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('tax_class_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('description', 300)->nullable();
            $table->decimal('price', 10, 2);
            $table->string('diet', 10);
            $table->boolean('available')->default(true);
            $table->boolean('popular')->default(false);
            $table->boolean('spicy')->default(false);
            $table->string('image', 500)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        // Variant and add-on ids are only unique inside their item or group, as in the frontend.
        Schema::create('menu_item_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40);
            $table->string('name', 60);
            $table->decimal('price', 10, 2);
            $table->unsignedInteger('position')->default(0);
            $table->unique(['menu_item_id', 'public_id']);
        });

        Schema::create('menu_addon_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40);
            $table->string('name', 60);
            $table->unsignedTinyInteger('min')->default(0);
            $table->unsignedTinyInteger('max')->default(1);
            $table->unsignedInteger('position')->default(0);
            $table->unique(['menu_item_id', 'public_id']);
        });

        Schema::create('menu_addon_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_addon_group_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40);
            $table->string('name', 60);
            $table->decimal('price', 10, 2)->default(0);
            $table->unsignedInteger('position')->default(0);
            $table->unique(['menu_addon_group_id', 'public_id']);
        });

        Schema::create('floors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40);
            $table->string('name', 60);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['branch_id', 'public_id']);
        });

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('floor_id')->constrained()->restrictOnDelete();
            $table->string('public_id', 40);
            $table->string('name', 10);
            $table->unsignedSmallInteger('capacity');
            // Position and size on the floor plan, in percent of the canvas.
            $table->decimal('pos_x', 6, 2);
            $table->decimal('pos_y', 6, 2);
            $table->decimal('width', 6, 2);
            $table->decimal('height', 6, 2);
            $table->string('shape', 10)->default('square');
            // A table has at most one reservation, so it is kept on the table row.
            $table->string('reservation_name', 80)->nullable();
            $table->unsignedSmallInteger('reservation_guests')->nullable();
            $table->dateTime('reservation_time')->nullable();
            $table->string('reservation_phone', 20)->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'public_id']);
        });

        Schema::create('printers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 40);
            $table->string('name', 60);
            $table->string('role', 10);
            $table->string('connection', 10);
            $table->string('address', 100)->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'public_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('printers');
        Schema::dropIfExists('dining_tables');
        Schema::dropIfExists('floors');
        Schema::dropIfExists('menu_addon_options');
        Schema::dropIfExists('menu_addon_groups');
        Schema::dropIfExists('menu_item_variants');
        Schema::dropIfExists('menu_items');
        Schema::dropIfExists('menu_categories');
        Schema::dropIfExists('tax_classes');
        Schema::dropIfExists('settings');

        Schema::table('branches', function (Blueprint $table) {
            $table->dropUnique(['public_id']);
            $table->dropColumn('public_id');
        });
    }
};
