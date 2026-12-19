<?php

namespace App\Services\AI;

use App\Enums\AIContentJobStatus;
use App\Enums\AIReviewStatus;
use App\Filament\Resources\Shared\Forms\ContentStudioFields;
use App\Jobs\GenerateBlogDraftJob;
use App\Models\AiContentJob;
use App\Models\Faq;
use App\Models\Post;
use App\Services\Faq\FaqPublicationService;
use App\Models\Tag;
use App\Models\User;
use App\Services\Content\RichHtmlSanitizer;
use App\Support\SchemaColumns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class PostAiWorkflowService
{
    public const OUTPUTS = [
        'content' => 'Nội dung bài viết',
        'seo' => 'SEO title và meta description',
        'faq' => 'FAQ',
        'tags' => 'Thẻ nội dung',
    ];

    public function __construct(
        private AIProviderPool $providerPool,
        private AIWorkerReadinessService $workerReadiness,
    ) {}

    /** @return array{job:AiContentJob,dispatched:bool,worker_disabled:bool,worker_ready:bool,worker_message:string} */
    public function createForPost(Post $post, array $formState, User $actor, bool $newlyCreated = false): array
    {
        abort_unless($actor->can('ai_content_job.create'), 403);
        abort_unless($actor->can($newlyCreated ? 'post.create' : 'post.edit'), 403);

        $intent = data_get($formState, 'search_intent');
        $intent = $intent instanceof \BackedEnum ? $intent->value : $intent;
        $payload = [
            'category' => (string) (data_get($formState, 'ai_content_category') ?: 'Kiến thức HVAC'),
            'audience' => data_get($formState, 'ai_audience'),
            'product_id' => data_get($formState, 'ai_related_product_id'),
            'brand_id' => data_get($formState, 'ai_related_brand_id'),
            'target_type' => Post::class,
            'target_post_id' => (int) $post->id,
            'operation' => filled($post->content) ? 'regenerate' : 'generate',
            'requested_fields' => array_values((array) (data_get($formState, 'ai_requested_fields') ?: array_keys(self::OUTPUTS))),
            'current_content_hash' => hash('sha256', (string) $post->content),
            'required_target_permission' => $newlyCreated ? 'post.create' : 'post.edit',
        ];
        $payload['requested_fields_hash'] = $this->targetHash($post, $payload['requested_fields']);
        $studio = ContentStudioFields::task($formState);
        if ($studio) {
            $studio['primary_keyword'] = $studio['primary_keyword'] ?: (string) (data_get($formState, 'primary_keyword') ?: $post->primary_keyword);
            $studio['audience'] = $studio['audience'] ?: (string) data_get($formState, 'ai_audience');
            $studio['search_intent'] = strtolower((string) ($intent ?: $studio['search_intent']));
            $payload['studio_task'] = $studio;
            $payload['existing_content'] = mb_substr(strip_tags((string) $post->content), 0, 30000);
        }

        $job = AiContentJob::create(array_merge([
            'topic' => (string) (data_get($formState, 'title') ?: $post->title),
            'primary_keyword' => data_get($formState, 'primary_keyword') ?: $post->primary_keyword,
            'intent' => $intent ?: $post->search_intent?->value,
            'post_category_id' => data_get($formState, 'post_category_id') ?: $post->post_category_id,
            'input_payload' => $payload,
            'status' => AIContentJobStatus::Pending,
            'created_by' => $actor->id,
        ], SchemaColumns::existing('ai_content_jobs', [
            'module' => 'ai_blog',
            'queue_name' => config('ai.governed_queue', 'ai_governed'),
        ])));

        $payload['context_id'] = 'hvac_blog_job_'.$job->id;
        $job->update(['input_payload' => $payload]);
        $dispatched = false;

        if ($this->providerPool->hasAvailableProviders()) {
            $job->update(['status' => AIContentJobStatus::Queued]);
            GenerateBlogDraftJob::dispatch($job->id)->onQueue(config('ai.governed_queue', 'ai_governed'));
            $dispatched = true;
        }

        $worker = $this->workerReadiness->snapshot();

        return [
            'job' => $job->refresh(),
            'dispatched' => $dispatched,
            'worker_disabled' => $worker['desired'] === AIWorkerDesiredStateService::DISABLED,
            'worker_ready' => $worker['ready'],
            'worker_message' => $worker['message'],
        ];
    }

    public function latestForPost(Post|int $post): ?AiContentJob
    {
        $id = $post instanceof Post ? $post->id : $post;

        return AiContentJob::query()
            ->where('input_payload->target_post_id', (int) $id)
            ->latest('id')
            ->first();
    }

    public function approve(Post $post, AiContentJob $job, User $actor): void
    {
        abort_unless($actor->can('post.edit') && $actor->can('ai_content_job.view'), 403);
        $this->assertTargets($post, $job);
        if (! in_array($job->status, [AIContentJobStatus::Completed, AIContentJobStatus::CompletedVerified, AIContentJobStatus::CompletedWithWarnings], true)) {
            throw new RuntimeException('AI_DRAFT_NOT_READY_FOR_REVIEW');
        }

        $job->update(['status' => AIContentJobStatus::Reviewed, 'reviewed_by' => $actor->id]);
    }

    /** @return array{result:string,fields:array<int,string>} */
    public function apply(Post $post, AiContentJob $job, User $actor): array
    {
        abort_unless($actor->can('post.edit') && $actor->can('ai_content_job.view'), 403);

        return DB::transaction(function () use ($post, $job, $actor): array {
            $job = AiContentJob::query()->lockForUpdate()->findOrFail($job->id);
            $post = Post::query()->lockForUpdate()->findOrFail($post->id);

            return $this->applyReviewed($post, $job, $actor);
        });
    }

    private function applyReviewed(Post $post, AiContentJob $job, User $actor): array
    {
        $this->assertTargets($post, $job);
        if ($job->status !== AIContentJobStatus::Reviewed) {
            throw new RuntimeException('AI_DRAFT_APPROVAL_REQUIRED');
        }

        $payload = (array) $job->input_payload;
        if (filled($payload['applied_at'] ?? null)) {
            return ['result' => 'NOOP_ALREADY_APPLIED', 'fields' => (array) ($payload['applied_fields'] ?? [])];
        }

        $requested = array_values((array) ($payload['requested_fields'] ?? array_keys(self::OUTPUTS)));
        if (array_key_exists('requested_fields_hash', $payload)) {
            if (! hash_equals((string) $payload['requested_fields_hash'], $this->targetHash($post, $requested))) {
                throw new RuntimeException('AI_POST_TARGET_CONTENT_CHANGED');
            }
        } elseif (filled($payload['current_content_hash'] ?? null)
            && ! hash_equals($payload['current_content_hash'], hash('sha256', (string) $post->content))) {
            throw new RuntimeException('AI_POST_TARGET_CONTENT_CHANGED');
        }
        $meta = (array) $job->output_meta;
        $policyVersion = data_get($meta,'ai_governance.fact_check.policy_version');
        if ($policyVersion && ! hash_equals($policyVersion,app(AiGuardPolicy::class)->factSnapshot()['version'])) {
            throw new RuntimeException('AI_FACT_POLICY_CHANGED_REVIEW_REQUIRED');
        }
        if (($meta['quarantined'] ?? false) || data_get($meta,'ai_governance.blocked_claims',[])) {
            throw new RuntimeException('AI_FACT_CHECK_BLOCKED');
        }
        if ($studio = $meta['studio'] ?? null) {
            app(ContentDraftEditor::class)->assertReadyForApply($studio, $job->output_draft);
        }
        $changes = [];
        if (in_array('content', $requested, true)) {
            $changes['content'] = (string) $job->output_draft;
            $changes['excerpt'] = $meta['excerpt'] ?? $post->excerpt;
        }
        if (in_array('seo', $requested, true)) {
            $changes['seo_title'] = $meta['seo_title'] ?? $post->seo_title;
            $changes['seo_description'] = $meta['meta_description'] ?? $post->seo_description;
            $changes['og_title'] = $meta['og_title'] ?? $post->og_title;
            $changes['og_description'] = $meta['og_description'] ?? $post->og_description;
        }
        $changes['ai_generated'] = true;
        $changes['ai_review_status'] = AIReviewStatus::Approved;

        if (array_key_exists('content', $changes)) {
            $changes['content'] = app(RichHtmlSanitizer::class)->sanitize((string) $changes['content']);
        }
        $post->update($changes);
        if (in_array('tags', $requested, true)) {
            $this->syncTags($post, (array) $job->output_tags);
        }
        if (in_array('faq', $requested, true)) {
            $this->syncFaq($post, (array) $job->output_faq, $job);
        }
        $job->update(['input_payload' => array_merge($payload, [
            'applied_at' => now()->toIso8601String(),
            'applied_by' => $actor->id,
            'applied_fields' => $requested,
        ])]);

        return ['result' => 'APPLIED', 'fields' => $requested];
    }

    public function reject(Post $post, AiContentJob $job, User $actor): void
    {
        abort_unless($actor->can('post.edit') && $actor->can('ai_content_job.view'), 403);
        $this->assertTargets($post, $job);
        $job->update([
            'status' => AIContentJobStatus::Cancelled,
            'reviewed_by' => $actor->id,
            'failed_reason' => 'draft_rejected_by_reviewer',
            'finished_at' => $job->finished_at ?: now(),
        ]);
    }

    private function assertTargets(Post $post, AiContentJob $job): void
    {
        if ((int) data_get($job->input_payload, 'target_post_id') !== (int) $post->id) {
            throw new RuntimeException('AI_JOB_POST_SCOPE_MISMATCH');
        }
    }

    private function targetHash(Post $post, array $requested): string
    {
        $snapshot = ['post_id' => $post->id];
        if (in_array('content', $requested, true)) {
            $snapshot['content'] = $post->only(['content', 'excerpt']);
        }
        if (in_array('seo', $requested, true)) {
            $snapshot['seo'] = $post->only(['seo_title', 'seo_description', 'og_title', 'og_description']);
        }
        if (in_array('faq', $requested, true)) {
            $snapshot['faq'] = $post->faqs()->orderBy('faqs.id')->get()
                ->map(fn (Faq $faq) => [$faq->id, $faq->question, $faq->answer, $faq->pivot->sort_order])->all();
        }
        if (in_array('tags', $requested, true)) {
            $snapshot['tags'] = $post->tags()->orderBy('tags.id')->pluck('tags.id')->all();
        }

        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    private function syncTags(Post $post, array $tags): void
    {
        $ids = collect($tags)->map(function ($item) {
            $name = is_string($item) ? $item : ($item['name'] ?? null);
            if (blank($name)) {
                return null;
            }

            return Tag::firstOrCreate(['name' => trim($name)], [
                'slug' => Str::slug($name),
                'type' => is_array($item) ? ($item['type'] ?? 'topic') : 'topic',
            ])->id;
        })->filter()->values()->all();
        if ($ids !== []) {
            $post->tags()->sync($ids);
        }
    }

    private function syncFaq(Post $post, array $items, AiContentJob $job): void
    {
        $publisher = app(FaqPublicationService::class);
        $verified = data_get($job->output_meta, 'ai_governance.used_facts')
            ?? data_get($job->output_meta, 'used_verified_facts')
            ?? data_get($job->output_meta, 'verified');

        foreach ($items as $item) {
            if (blank($item['question'] ?? null) || blank($item['answer'] ?? null)) {
                continue;
            }

            $publisher->candidate([
                'question' => $item['question'],
                'answer' => $item['answer'],
                'group' => 'blog',
                'source_type' => 'ai',
                'provenance' => ['job_id' => $job->id] + array_filter([
                    'verified' => $verified,
                ], fn ($value) => $value !== null && $value !== []),
            ], $post);
        }
    }
}
