<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('appointments')) {
            Schema::table('appointments', function (Blueprint $table) {
                if (!Schema::hasColumn('appointments', 'reminder_whatsapp_message_id')) {
                    $table->string('reminder_whatsapp_message_id', 191)
                        ->nullable()
                        ->index('appointments_reminder_wamid_idx')
                        ->after('reminder_whatsapp_error');
                }
                if (!Schema::hasColumn('appointments', 'reminder_whatsapp_delivered_at')) {
                    $table->timestamp('reminder_whatsapp_delivered_at')
                        ->nullable()
                        ->after('reminder_whatsapp_message_id');
                }
            });
        }

        if (Schema::hasTable('reminder_job_run_logs')) {
            Schema::table('reminder_job_run_logs', function (Blueprint $table) {
                if (!Schema::hasColumn('reminder_job_run_logs', 'whatsapp_message_id')) {
                    $table->string('whatsapp_message_id', 191)
                        ->nullable()
                        ->index('reminder_logs_wamid_idx')
                        ->after('whatsapp_error');
                }
                if (!Schema::hasColumn('reminder_job_run_logs', 'whatsapp_delivered_at')) {
                    $table->timestamp('whatsapp_delivered_at')
                        ->nullable()
                        ->after('whatsapp_message_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('appointments')) {
            Schema::table('appointments', function (Blueprint $table) {
                if (Schema::hasColumn('appointments', 'reminder_whatsapp_delivered_at')) {
                    $table->dropColumn('reminder_whatsapp_delivered_at');
                }
                if (Schema::hasColumn('appointments', 'reminder_whatsapp_message_id')) {
                    $table->dropIndex('appointments_reminder_wamid_idx');
                    $table->dropColumn('reminder_whatsapp_message_id');
                }
            });
        }

        if (Schema::hasTable('reminder_job_run_logs')) {
            Schema::table('reminder_job_run_logs', function (Blueprint $table) {
                if (Schema::hasColumn('reminder_job_run_logs', 'whatsapp_delivered_at')) {
                    $table->dropColumn('whatsapp_delivered_at');
                }
                if (Schema::hasColumn('reminder_job_run_logs', 'whatsapp_message_id')) {
                    $table->dropIndex('reminder_logs_wamid_idx');
                    $table->dropColumn('whatsapp_message_id');
                }
            });
        }
    }
};
