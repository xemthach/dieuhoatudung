<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hvac_exchange_packages', function (Blueprint $table): void {
            $table->id();
            $table->char('sha256', 64)->unique();
            $table->json('payload');
            $table->string('status', 16)->default('CANDIDATE');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hvac_exchange_packages');
    }
};
