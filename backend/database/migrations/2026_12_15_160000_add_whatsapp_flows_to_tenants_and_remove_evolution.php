<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tenants')) {
            Schema::table('tenants', function (Blueprint $table) {
                if (! Schema::hasColumn('tenants', 'meta_flow_id')) {
                    $table->string('meta_flow_id', 100)->nullable()->after('meta_verify_token');
                }
                if (! Schema::hasColumn('tenants', 'meta_flow_status')) {
                    $table->string('meta_flow_status', 40)->nullable()->after('meta_flow_id');
                }
                if (! Schema::hasColumn('tenants', 'meta_flow_enabled')) {
                    $table->boolean('meta_flow_enabled')->default(true)->after('meta_flow_status');
                }
                if (! Schema::hasColumn('tenants', 'meta_flow_public_key')) {
                    $table->text('meta_flow_public_key')->nullable()->after('meta_flow_enabled');
                }
                if (! Schema::hasColumn('tenants', 'meta_flow_private_key')) {
                    $table->text('meta_flow_private_key')->nullable()->after('meta_flow_public_key');
                }
                if (! Schema::hasColumn('tenants', 'meta_flow_key_uploaded_at')) {
                    $table->timestamp('meta_flow_key_uploaded_at')->nullable()->after('meta_flow_private_key');
                }
                if (! Schema::hasColumn('tenants', 'whatsapp_welcome_message')) {
                    $table->text('whatsapp_welcome_message')->nullable()->after('meta_flow_key_uploaded_at');
                }
            });

            // Migrar cualquier salón que aún tuviera configurado el driver legacy 'evolution' hacia 'meta'
            if (Schema::hasColumn('tenants', 'whatsapp_driver')) {
                DB::table('tenants')
                    ->where('whatsapp_driver', 'evolution')
                    ->update(['whatsapp_driver' => 'meta']);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tenants')) {
            Schema::table('tenants', function (Blueprint $table) {
                $columns = array_filter([
                    'meta_flow_id',
                    'meta_flow_status',
                    'meta_flow_enabled',
                    'meta_flow_public_key',
                    'meta_flow_private_key',
                    'meta_flow_key_uploaded_at',
                    'whatsapp_welcome_message',
                ], fn (string $col) => Schema::hasColumn('tenants', $col));

                if (! empty($columns)) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
