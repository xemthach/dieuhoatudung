<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_dossier_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 80)->unique();
            $table->char('manifest_sha256', 64);
            $table->char('logical_sha256', 64);
            $table->json('counts');
            $table->timestamp('applied_at');
        });
    }

    public function down(): void
    {
        if (\App\Models\CatalogDossierRelease::query()->exists()) {
            throw new RuntimeException('Cannot drop an applied catalogue release ledger.');
        }
        Schema::dropIfExists('catalog_dossier_releases');
    }
};
