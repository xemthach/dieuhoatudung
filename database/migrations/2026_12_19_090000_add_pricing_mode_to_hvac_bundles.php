<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('hvac_bundles', 'pricing_mode')) {
            Schema::table('hvac_bundles', function (Blueprint $table): void {
                $table->string('pricing_mode', 32)->default('FIXED_SET_PRICE')->after('retailer_created');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('hvac_bundles', 'pricing_mode')) {
            Schema::table('hvac_bundles', function (Blueprint $table): void {
                $table->dropColumn('pricing_mode');
            });
        }
    }
};
