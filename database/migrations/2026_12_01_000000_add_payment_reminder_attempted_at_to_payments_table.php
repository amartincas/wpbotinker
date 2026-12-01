<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // When the one automatic reminder of this pending payment was
            // reserved, just before its send (App\Jobs\SendPaymentReminder):
            // the attempt, not its delivery, which the job logs. Null while
            // none was attempted. A payment gets one attempt at most.
            $table->timestamp('payment_reminder_attempted_at')->nullable()->after('receipt_submitted_at');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('payment_reminder_attempted_at');
        });
    }
};
