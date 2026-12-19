<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('hvac_bundles', 'verification_status')) {
            Schema::table('hvac_bundles', function (Blueprint $table): void {
                $table->string('verification_status', 16)->default('VERIFIED')->after('pricing_mode');
                $table->index('verification_status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('hvac_bundles', 'verification_status')) {
            Schema::table('hvac_bundles', function (Blueprint $table): void {
                $table->dropIndex(['verification_status']);
                $table->dropColumn('verification_status');
            });
        }
    }
};
