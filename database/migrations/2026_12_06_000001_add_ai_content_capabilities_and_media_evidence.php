<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['ai_providers' => ['capabilities_json', 'routing_config_json'],
            'media_files' => ['content_evidence_json'], 'ai_generation_sessions' => ['result_json']] as $name => $columns) {
            foreach ($columns as $column) {
                if (! Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $table->json($column)->nullable());
                }
            }
        }
        if (! Schema::hasColumn('ai_generation_sessions', 'request_sha256')) {
            Schema::table('ai_generation_sessions', fn (Blueprint $table) => $table->char('request_sha256', 64)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['ai_providers' => ['capabilities_json', 'routing_config_json'],
            'media_files' => ['content_evidence_json'], 'ai_generation_sessions' => ['result_json', 'request_sha256']] as $name => $columns) {
            foreach ($columns as $column) {
                if (DB::table($name)->whereNotNull($column)->exists()) {
                    throw new RuntimeException('Content Studio evidence exists; preserve columns and use a reviewed forward migration.');
                }
            }
        }
        Schema::table('media_files', fn (Blueprint $table) => $table->dropColumn('content_evidence_json'));
        Schema::table('ai_generation_sessions', fn (Blueprint $table) => $table->dropColumn(['result_json', 'request_sha256']));
        Schema::table('ai_providers', fn (Blueprint $table) => $table->dropColumn(['capabilities_json', 'routing_config_json']));
    }
};
