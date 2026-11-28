<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_funnel_states', function (Blueprint $table) {
            // How the conversation entered the product's funnel, written once by
            // the turn that created the state (FunnelStates::stampEntry()) and
            // never changed. Empty on states from before: those keep being
            // measured by deduction (ConversionMetrics).
            // The version the entry ran with; sales_funnel_id moves with every save.
            $table->foreignId('entry_sales_funnel_id')->nullable()->after('sales_funnel_id')->constrained('sales_funnels')->nullOnDelete();
            // The customer's message that made the entry, and its WhatsApp id:
            // the id is set when the state is created, so only that message's
            // turn (or its retry) stamps it.
            $table->unsignedBigInteger('entry_message_id')->nullable()->after('entry_sales_funnel_id');
            $table->string('entry_wamid')->nullable()->after('entry_message_id');
            // The customer's own messages to the store before it: 0 is a new prospect.
            $table->unsignedInteger('entry_prior_user_messages')->nullable()->after('entry_wamid');
            // Click-to-WhatsApp referral, when Meta sent one: the ad's or post's
            // Facebook id and which of both, and the click id (not an ad id).
            $table->string('entry_referral_source_id')->nullable()->after('entry_prior_user_messages');
            $table->string('entry_referral_source_type', 32)->nullable()->after('entry_referral_source_id');
            $table->string('entry_ctwa_clid')->nullable()->after('entry_referral_source_type');
            $table->timestamp('entry_stamped_at')->nullable()->after('entry_ctwa_clid');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_funnel_states', function (Blueprint $table) {
            $table->dropConstrainedForeignId('entry_sales_funnel_id');
            $table->dropColumn(['entry_message_id', 'entry_wamid', 'entry_prior_user_messages', 'entry_referral_source_id', 'entry_referral_source_type', 'entry_ctwa_clid', 'entry_stamped_at']);
        });
    }
};
