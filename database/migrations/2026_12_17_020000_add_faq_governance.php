<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faqs', function (Blueprint $table): void {
            // Legacy records require review; is_active alone is not approval.
            $table->string('status', 24)->default('needs_review')->index();
            $table->string('source_type', 24)->default('imported');
            $table->string('content_fingerprint', 64)->nullable()->index();
            $table->boolean('is_global')->default(false);
            $table->boolean('is_featured')->default(false);
            $table->integer('editorial_priority')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->json('provenance')->nullable();
            $table->json('evidence')->nullable();
            $table->index(['status', 'is_active', 'deleted_at', 'sort_order'], 'faqs_public_order');
        });

        Schema::create('faq_topics', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });
        Schema::create('faq_topic', function (Blueprint $table): void {
            $table->foreignId('faq_id')->constrained('faqs')->cascadeOnDelete();
            $table->foreignId('faq_topic_id')->constrained('faq_topics')->cascadeOnDelete();
            $table->primary(['faq_id', 'faq_topic_id']);
        });
        Schema::create('faq_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('faq_id')->constrained('faqs')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->unique(['faq_id', 'version']);
        });
        Schema::create('faq_feedback', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('faq_id')->constrained('faqs')->cascadeOnDelete();
            $table->boolean('helpful');
            $table->string('reason', 500)->nullable();
            $table->string('session_hash', 64);
            $table->date('day');
            $table->timestamp('created_at');
            $table->unique(['faq_id', 'session_hash', 'day']);
        });
        Schema::create('faq_search_queries', function (Blueprint $table): void {
            $table->id();
            $table->string('query_hash', 64);
            $table->string('normalized_query', 200);
            $table->date('day');
            $table->unsignedInteger('searches')->default(0);
            $table->unsignedInteger('zero_results')->default(0);
            $table->unique(['query_hash', 'day']);
        });
    }

    public function down(): void
    {
        // Intentionally additive: rollback the UI flag, never destroy FAQ history.
    }
};
