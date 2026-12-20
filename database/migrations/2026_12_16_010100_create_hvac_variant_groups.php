<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hvac_variant_groups', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->string('axis', 16);
            $table->timestamps();
        });
        Schema::create('hvac_variant_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->constrained('hvac_variant_groups')->restrictOnDelete();
            $table->foreignId('product_id')->unique()->constrained()->restrictOnDelete();
            $table->string('label', 100);
            $table->foreignId('fact_evidence_id')->constrained('hvac_fact_evidence')->restrictOnDelete();
            $table->unique(['group_id', 'label']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hvac_variant_members');
        Schema::dropIfExists('hvac_variant_groups');
    }
};
