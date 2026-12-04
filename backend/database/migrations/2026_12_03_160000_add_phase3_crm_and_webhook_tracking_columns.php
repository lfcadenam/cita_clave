<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tenants')) {
            Schema::table('tenants', function (Blueprint $table) {
                if (!Schema::hasColumn('tenants', 'google_review_url')) {
                    $table->string('google_review_url', 500)->nullable()->after('specialties');
                }
                if (!Schema::hasColumn('tenants', 'reactivation_enabled')) {
                    $table->boolean('reactivation_enabled')->default(false)->after('is_active');
                }
                if (!Schema::hasColumn('tenants', 'reactivation_days')) {
                    $table->unsignedSmallInteger('reactivation_days')->default(30)->after('reactivation_enabled');
                }
                if (!Schema::hasColumn('tenants', 'post_service_followup_enabled')) {
                    $table->boolean('post_service_followup_enabled')->default(false)->after('reactivation_days');
                }
                if (!Schema::hasColumn('tenants', 'post_service_delay_hours')) {
                    $table->unsignedTinyInteger('post_service_delay_hours')->default(2)->after('post_service_followup_enabled');
                }
            });
        }

        if (Schema::hasTable('appointments')) {
            Schema::table('appointments', function (Blueprint $table) {
                if (!Schema::hasColumn('appointments', 'reminder_whatsapp_wamid')) {
                    $table->string('reminder_whatsapp_wamid', 150)->nullable()->index()->after('reminder_whatsapp_error');
                }
                if (!Schema::hasColumn('appointments', 'post_service_sent_at')) {
                    $table->timestamp('post_service_sent_at')->nullable()->after('attendance_confirmed_at');
                }
            });
        }

        if (Schema::hasTable('reminder_job_run_logs')) {
            Schema::table('reminder_job_run_logs', function (Blueprint $table) {
                if (!Schema::hasColumn('reminder_job_run_logs', 'whatsapp_wamid')) {
                    $table->string('whatsapp_wamid', 150)->nullable()->index()->after('whatsapp_error');
                }
                if (!Schema::hasColumn('reminder_job_run_logs', 'delivery_status')) {
                    $table->string('delivery_status', 30)->nullable()->after('whatsapp_wamid');
                }
                if (!Schema::hasColumn('reminder_job_run_logs', 'delivered_at')) {
                    $table->timestamp('delivered_at')->nullable()->after('delivery_status');
                }
                if (!Schema::hasColumn('reminder_job_run_logs', 'read_at')) {
                    $table->timestamp('read_at')->nullable()->after('delivered_at');
                }
            });
        }

        if (Schema::hasTable('broadcast_recipients')) {
            Schema::table('broadcast_recipients', function (Blueprint $table) {
                if (!Schema::hasColumn('broadcast_recipients', 'whatsapp_wamid')) {
                    $table->string('whatsapp_wamid', 150)->nullable()->index()->after('error_message');
                }
                if (!Schema::hasColumn('broadcast_recipients', 'delivered_at')) {
                    $table->timestamp('delivered_at')->nullable()->after('sent_at');
                }
                if (!Schema::hasColumn('broadcast_recipients', 'read_at')) {
                    $table->timestamp('read_at')->nullable()->after('delivered_at');
                }
            });
        }

        if (Schema::hasTable('customers')) {
            Schema::table('customers', function (Blueprint $table) {
                if (!Schema::hasColumn('customers', 'last_reactivation_sent_at')) {
                    $table->timestamp('last_reactivation_sent_at')->nullable()->after('registered_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('customers') && Schema::hasColumn('customers', 'last_reactivation_sent_at')) {
            Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('last_reactivation_sent_at'));
        }

        if (Schema::hasTable('broadcast_recipients')) {
            Schema::table('broadcast_recipients', function (Blueprint $table) {
                foreach (['read_at', 'delivered_at', 'whatsapp_wamid'] as $col) {
                    if (Schema::hasColumn('broadcast_recipients', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('reminder_job_run_logs')) {
            Schema::table('reminder_job_run_logs', function (Blueprint $table) {
                foreach (['read_at', 'delivered_at', 'delivery_status', 'whatsapp_wamid'] as $col) {
                    if (Schema::hasColumn('reminder_job_run_logs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('appointments')) {
            Schema::table('appointments', function (Blueprint $table) {
                foreach (['post_service_sent_at', 'reminder_whatsapp_wamid'] as $col) {
                    if (Schema::hasColumn('appointments', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('tenants')) {
            Schema::table('tenants', function (Blueprint $table) {
                foreach ([
                    'post_service_delay_hours',
                    'post_service_followup_enabled',
                    'reactivation_days',
                    'reactivation_enabled',
                    'google_review_url',
                ] as $col) {
                    if (Schema::hasColumn('tenants', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
