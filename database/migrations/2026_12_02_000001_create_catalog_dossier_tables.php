<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_dossier_sources', function (Blueprint $table): void {
            $table->id();
            $table->char('sha256', 64)->unique();
            $table->string('source_code', 24)->nullable();
            $table->string('brand', 100);
            $table->string('catalog_title')->nullable();
            $table->string('filename');
            $table->string('relative_path', 1000)->nullable();
            $table->string('market', 80)->nullable();
            $table->string('channel', 80)->nullable();
            $table->string('edition', 80)->nullable();
            $table->string('language', 40)->nullable();
            $table->unsignedInteger('page_count');
            $table->string('review_state', 32)->default('needs_review');
            $table->timestamps();
        });

        Schema::create('catalog_dossier_models', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('catalog_dossier_source_id')->constrained('catalog_dossier_sources')->restrictOnDelete();
            $table->char('model_key', 64)->unique();
            $table->string('model_raw', 255);
            $table->string('lookup_key', 255)->index();
            $table->string('role', 64);
            $table->json('aliases_json')->nullable();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('review_state', 32)->default('needs_review');
            $table->timestamps();
            $table->index(['catalog_dossier_source_id', 'role']);
            $table->index(['product_id', 'review_state']);
        });

        Schema::create('catalog_dossier_statements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('catalog_dossier_model_id')->constrained('catalog_dossier_models')->restrictOnDelete();
            $table->char('fingerprint', 64)->unique();
            $table->string('kind', 24);
            $table->string('field_key', 180);
            $table->string('label', 255)->nullable();
            $table->string('scope', 80)->nullable();
            $table->string('paired_model', 255)->nullable();
            $table->text('raw_value')->nullable();
            $table->decimal('numeric_value', 24, 8)->nullable();
            $table->decimal('minimum_value', 24, 8)->nullable();
            $table->decimal('maximum_value', 24, 8)->nullable();
            $table->string('unit', 80)->nullable();
            $table->text('condition_text')->nullable();
            $table->text('detail')->nullable();
            $table->string('feature_state', 32)->nullable();
            $table->string('target_model', 255)->nullable();
            $table->unsignedSmallInteger('quantity')->nullable();
            $table->unsignedInteger('pdf_page');
            $table->string('printed_page', 40)->nullable();
            $table->json('region_json')->nullable();
            $table->string('extraction_method', 48)->default('reference_review');
            $table->string('review_state', 32)->default('needs_review');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_reason')->nullable();
            $table->timestamps();
            $table->index(['catalog_dossier_model_id', 'kind', 'field_key'], 'dossier_statement_model_kind_field_index');
            $table->index(['review_state', 'kind']);
        });

        Schema::create('catalog_dossier_pages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('catalog_dossier_source_id')->constrained('catalog_dossier_sources')->restrictOnDelete();
            $table->unsignedInteger('pdf_page');
            $table->char('page_identity', 64)->unique();
            $table->unsignedInteger('native_chars')->default(0);
            $table->boolean('ocr_attempted')->default(false);
            $table->unsignedInteger('candidate_strings')->default(0);
            $table->unsignedSmallInteger('image_count')->default(0);
            $table->string('page_kind', 48)->default('needs_classification');
            $table->json('regions_json')->nullable();
            $table->string('review_state', 32)->default('needs_review');
            $table->timestamps();
            $table->unique(['catalog_dossier_source_id', 'pdf_page'], 'dossier_source_page_unique');
        });

        Schema::create('catalog_dossier_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('format', 16);
            $table->char('file_sha256', 64);
            $table->string('private_path', 1000);
            $table->string('status', 32)->default('preview');
            $table->char('database_digest', 64);
            $table->json('preview_json');
            $table->json('errors_json')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('catalog_dossier_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('catalog_dossier_model_id')->nullable()->constrained('catalog_dossier_models')->restrictOnDelete();
            $table->foreignId('catalog_dossier_statement_id')->nullable()->constrained('catalog_dossier_statements')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $table->text('reason');
            $table->char('evidence_digest', 64);
            $table->timestamps();
            $table->index(['catalog_dossier_model_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['catalog_dossier_reviews', 'catalog_dossier_batches', 'catalog_dossier_pages', 'catalog_dossier_statements', 'catalog_dossier_models', 'catalog_dossier_sources'] as $table) {
            if (Schema::hasTable($table)) {
                // A populated catalogue dossier is evidence. Refuse destructive rollback.
                if (\Illuminate\Support\Facades\DB::table($table)->exists()) {
                    throw new \RuntimeException("Refusing to drop populated {$table}; take an explicit verified archive first.");
                }
            }
        }
        Schema::dropIfExists('catalog_dossier_reviews');
        Schema::dropIfExists('catalog_dossier_batches');
        Schema::dropIfExists('catalog_dossier_pages');
        Schema::dropIfExists('catalog_dossier_statements');
        Schema::dropIfExists('catalog_dossier_models');
        Schema::dropIfExists('catalog_dossier_sources');
    }
};
