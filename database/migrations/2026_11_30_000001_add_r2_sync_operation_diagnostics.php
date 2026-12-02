<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The historical scanned-status migration only changes MySQL ENUMs.
        // Keep the test SQLite schema aligned with the already-supported MySQL
        // state without issuing a production schema change.
        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::table('r2_sync_items', function (Blueprint $table): void {
                $table->enum('status', ['pending', 'scanned', 'uploaded', 'skipped', 'replaced', 'failed'])
                    ->default('pending')->change();
            });
        }

        Schema::table('r2_sync_jobs', function (Blueprint $table): void {
            $table->enum('status', [
                'pending', 'scanning', 'syncing', 'replacing',
                'completed', 'completed_with_errors', 'failed', 'cancelled',
            ])->default('pending')->change();
        });

        Schema::table('r2_sync_items', function (Blueprint $table): void {
            $table->string('error_code', 64)->nullable()->after('error_message');
            $table->string('operation', 40)->nullable()->after('error_code');
            $table->unsignedSmallInteger('attempt_count')->default(0)->after('operation');
            $table->timestamp('last_attempted_at')->nullable()->after('attempt_count');
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite'
            && DB::table('r2_sync_items')->where('status', 'scanned')->exists()) {
            throw new RuntimeException('Cannot remove scanned while R2 scan history uses that status.');
        }

        if (DB::table('r2_sync_jobs')->where('status', 'completed_with_errors')->exists()) {
            throw new RuntimeException('Cannot remove completed_with_errors while R2 job history uses that status.');
        }

        Schema::table('r2_sync_items', function (Blueprint $table): void {
            $table->dropColumn(['error_code', 'operation', 'attempt_count', 'last_attempted_at']);
        });

        Schema::table('r2_sync_jobs', function (Blueprint $table): void {
            $table->enum('status', ['pending', 'scanning', 'syncing', 'replacing', 'completed', 'failed', 'cancelled'])
                ->default('pending')->change();
        });

        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::table('r2_sync_items', function (Blueprint $table): void {
                $table->enum('status', ['pending', 'uploaded', 'skipped', 'replaced', 'failed'])
                    ->default('pending')->change();
            });
        }
    }
};
