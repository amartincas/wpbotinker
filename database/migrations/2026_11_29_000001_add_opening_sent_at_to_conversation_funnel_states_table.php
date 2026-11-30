<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_funnel_states', function (Blueprint $table) {
            // When the product's presentation (opening) went out to this
            // conversation, written once (FunnelStates::markOpeningSent()). Its
            // text varies with every send (placeholders, plans, the welcome),
            // and the first reply is not always the presentation, so nothing
            // else records it. Empty on states from before: those are deduced.
            $table->timestamp('opening_sent_at')->nullable()->after('entry_stamped_at');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_funnel_states', function (Blueprint $table) {
            $table->dropColumn('opening_sent_at');
        });
    }
};
