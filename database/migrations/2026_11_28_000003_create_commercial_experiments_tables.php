<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A commercial experiment: what was changed and when, so its cohort
        // can be compared with a baseline cohort of the same products
        // (ConversionComparison). The numbers are never stored: they are
        // always read from the conversion measurement.
        Schema::create('commercial_experiments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('hypothesis')->nullable();
            $table->text('change_summary')->nullable();
            // UTC, the end excluded. DATETIME: no implicit default on MariaDB.
            $table->dateTime('baseline_from');
            $table->dateTime('baseline_to');
            // T0: when the change was published.
            $table->dateTime('started_at');
            $table->unsignedSmallInteger('capture_days')->default(14);
            $table->string('status', 20)->default('draft');
            $table->string('decision', 20)->nullable();
            $table->text('decision_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['store_id', 'status']);
        });

        Schema::create('commercial_experiment_product', function (Blueprint $table) {
            $table->foreignId('commercial_experiment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();

            $table->primary(['commercial_experiment_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_experiment_product');
        Schema::dropIfExists('commercial_experiments');
    }
};
