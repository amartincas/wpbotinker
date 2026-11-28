<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // The product's active funnel version when the payment started:
            // a diagnostic only. A conversion stays attributed to the version
            // of the prospect's entry. Empty on older payments; never changes.
            $table->foreignId('sales_funnel_id')->nullable()->after('plan_id')->constrained('sales_funnels')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_funnel_id');
        });
    }
};
