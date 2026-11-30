<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->string('reminder_whatsapp_status', 50)->nullable()->after('reminder_24h_sent_at')->index();
            $table->string('reminder_whatsapp_error', 255)->nullable()->after('reminder_whatsapp_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex(['reminder_whatsapp_status']);
            $table->dropColumn(['reminder_whatsapp_status', 'reminder_whatsapp_error']);
        });
    }
};
