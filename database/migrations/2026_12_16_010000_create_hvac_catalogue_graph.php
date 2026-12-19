<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hvac_technical_evidence', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('brand_id')->constrained()->restrictOnDelete();
            $table->string('document');
            $table->string('document_type', 32);
            $table->text('official_url');
            $table->string('market_region', 2);
            $table->string('revision', 80);
            $table->timestamp('retrieved_at');
            $table->char('sha256', 64);
            $table->string('status', 16)->default('CANDIDATE');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('hvac_systems', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 120)->unique();
            $table->foreignId('product_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('system_family', 32);
            $table->string('market_region', 2);
            $table->timestamps();
        });

        Schema::create('hvac_fact_evidence', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('technical_evidence_id')->constrained('hvac_technical_evidence')->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('system_id')->nullable()->constrained('hvac_systems')->restrictOnDelete();
            $table->foreignId('related_product_id')->nullable()->constrained('products')->restrictOnDelete();
            $table->string('claim', 100);
            $table->json('value');
            $table->string('page_or_table');
            $table->text('excerpt');
            $table->json('subject_identity');
            $table->json('related_identity')->nullable();
            $table->string('status', 16)->default('CANDIDATE');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('hvac_product_taxonomies', function (Blueprint $table): void {
            $table->foreignId('product_id')->primary()->constrained()->restrictOnDelete();
            $table->string('product_family', 32);
            $table->string('product_kind', 24);
            $table->string('system_family', 32)->nullable();
            $table->string('component_role', 32)->nullable();
            $table->string('form_factor', 32)->nullable();
            $table->string('sell_mode', 32);
            $table->string('market_region', 2)->nullable();
            $table->string('status', 16)->default('CANDIDATE');
            $table->foreignId('fact_evidence_id')->nullable()->constrained('hvac_fact_evidence')->restrictOnDelete();
            $table->string('legacy_basis')->nullable();
            $table->timestamps();
            $table->index(['product_family', 'product_kind', 'status'], 'hvac_taxonomy_kind_status');
        });

        Schema::create('hvac_product_compatibilities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('related_product_id')->constrained('products')->restrictOnDelete();
            $table->string('relation', 32);
            $table->string('requiredness', 24);
            $table->foreignId('condition_product_id')->nullable()->constrained('products')->restrictOnDelete();
            $table->string('market_region', 2);
            $table->foreignId('fact_evidence_id')->constrained('hvac_fact_evidence')->restrictOnDelete();
            $table->unique(['product_id', 'related_product_id', 'relation', 'market_region'], 'hvac_compatibility_pair');
            $table->timestamps();
        });

        Schema::create('hvac_system_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('system_id')->constrained('hvac_systems')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('quantity');
            $table->string('requiredness', 24);
            $table->foreignId('fact_evidence_id')->constrained('hvac_fact_evidence')->restrictOnDelete();
            $table->unique(['system_id', 'product_id']);
            $table->timestamps();
        });

        Schema::create('hvac_attribute_definitions', function (Blueprint $table): void {
            $table->string('code', 80)->primary();
            $table->string('label');
            $table->string('data_type', 16);
            $table->string('unit', 30)->nullable();
            $table->json('owners');
        });

        Schema::create('hvac_attribute_values', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('system_id')->nullable()->constrained('hvac_systems')->restrictOnDelete();
            $table->string('attribute_code', 80);
            $table->foreign('attribute_code')->references('code')->on('hvac_attribute_definitions')->restrictOnDelete();
            $table->json('value');
            $table->foreignId('fact_evidence_id')->constrained('hvac_fact_evidence')->restrictOnDelete();
            $table->unique(['product_id', 'attribute_code']);
            $table->unique(['system_id', 'attribute_code']);
            $table->timestamps();
        });

        Schema::create('hvac_bundles', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 120)->unique();
            $table->foreignId('product_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('main_product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('system_id')->nullable()->constrained('hvac_systems')->restrictOnDelete();
            $table->string('market_region', 2);
            $table->boolean('retailer_created')->default(false);
            $table->timestamps();
        });

        Schema::create('hvac_bundle_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bundle_id')->constrained('hvac_bundles')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('quantity');
            $table->string('requiredness', 24);
            $table->unique(['bundle_id', 'product_id']);
            $table->timestamps();
        });

        Schema::create('hvac_item_inventory', function (Blueprint $table): void {
            $table->foreignId('product_id')->primary()->constrained()->restrictOnDelete();
            $table->unsignedInteger('available_quantity');
            $table->timestamps();
        });

        Schema::create('hvac_item_warranties', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('scope', 48);
            $table->unsignedSmallInteger('months');
            $table->foreignId('fact_evidence_id')->constrained('hvac_fact_evidence')->restrictOnDelete();
            $table->unique(['product_id', 'scope']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach ([
            'hvac_item_warranties', 'hvac_item_inventory', 'hvac_bundle_items', 'hvac_bundles',
            'hvac_attribute_values', 'hvac_attribute_definitions', 'hvac_system_members',
            'hvac_product_compatibilities', 'hvac_product_taxonomies', 'hvac_fact_evidence',
            'hvac_systems', 'hvac_technical_evidence',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
