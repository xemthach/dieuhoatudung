<?php

namespace Tests\Feature;

use App\Enums\AIContentJobStatus;
use App\Filament\Resources\AiContentJobs\Pages\EditAiContentJob;
use App\Models\AiContentJob;
use App\Models\Faq;
use App\Models\Post;
use App\Services\AI\PostAiWorkflowService;
use App\Services\Faq\FaqPublicationService;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PostAiFaqCandidateWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        if (! class_exists(FaqPublicationService::class)) {
            $this->markTestSkipped('FaqPublicationService is provided by the main thread.');
        }
    }

    public function test_apply_creates_faq_candidates_without_detaching_existing_relations(): void
    {
        $user = $this->actor(['post.edit', 'post.view', 'ai_content_job.view']);
        $post = Post::factory()->create(['content' => '<p>Original content</p>']);
        $existing = Faq::factory()->create([
            'question' => 'Existing question?',
            'answer' => 'Existing answer.',
            'group' => 'blog',
        ]);
        $post->faqs()->syncWithoutDetaching([$existing->id => ['sort_order' => 1]]);

        $job = $this->postJob($post, $user->id);
        $workflow = app(PostAiWorkflowService::class);
        $workflow->approve($post, $job, $user);
        $result = $workflow->apply($post, $job->refresh(), $user);

        $this->assertSame('APPLIED', $result['result']);
        $attached = $post->fresh()->faqs()->orderBy('faqs.id')->get();
        $this->assertTrue($attached->contains('id', $existing->id));
        $candidate = $attached->firstWhere('question', 'AI question?');
        $this->assertNotNull($candidate);
        $this->assertFalse((bool) $candidate->is_active);
        $this->assertSame('ai', $candidate->source_type);
        $provenance = is_array($candidate->provenance) ? $candidate->provenance : json_decode((string) $candidate->provenance, true);
        $this->assertSame($job->id, $provenance['job_id']);
        $this->assertSame(['capacity' => 'verified'], $provenance['verified']);
    }

    public function test_recovery_publish_repeats_completed_and_untargeted_guards_before_writes(): void
    {
        $user = $this->actor(['post.create', 'ai_content_job.view']);
        $postCount = Post::count();
        $job = AiContentJob::create([
            'topic' => 'Recovery stale',
            'status' => AIContentJobStatus::CompletedVerified,
            'created_by' => $user->id,
            'input_payload' => [],
            'output_draft' => '<p>Draft</p>',
            'output_faq' => [['question' => 'Q?', 'answer' => 'A']],
        ]);

        $page = Livewire::actingAs($user)
            ->test(EditAiContentJob::class, ['record' => $job->getRouteKey()]);
        $job->update(['status' => AIContentJobStatus::Processing]);
        $this->assertRecoveryActionDoesNotWrite($page, $postCount);
        $this->assertSame(AIContentJobStatus::Processing, $job->fresh()->status);

        $targeted = AiContentJob::create([
            'topic' => 'Recovery targeted',
            'status' => AIContentJobStatus::CompletedVerified,
            'created_by' => $user->id,
            'input_payload' => [],
            'output_draft' => '<p>Draft</p>',
            'output_faq' => [['question' => 'Q?', 'answer' => 'A']],
        ]);
        $targetedPage = Livewire::actingAs($user)
            ->test(EditAiContentJob::class, ['record' => $targeted->getRouteKey()]);
        $targeted->update(['input_payload' => ['target_post_id' => 99]]);
        $this->assertRecoveryActionDoesNotWrite($targetedPage, $postCount);
        $this->assertSame(99, (int) data_get($targeted->fresh()->input_payload, 'target_post_id'));
        $this->assertNotSame(AIContentJobStatus::Reviewed, $targeted->fresh()->status);
    }

    private function assertRecoveryActionDoesNotWrite(\Livewire\Features\SupportTesting\Testable $page, int $postCount): void
    {
        try {
            $page->callAction('publish_to_post');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        } catch (\PHPUnit\Framework\AssertionFailedError) {
            // Filament may refuse a now-hidden action; that is also a write guard.
        }
        $this->assertSame($postCount, Post::count());
    }

    private function postJob(Post $post, int $userId): AiContentJob
    {
        return AiContentJob::create([
            'topic' => $post->title,
            'status' => AIContentJobStatus::CompletedVerified,
            'created_by' => $userId,
            'input_payload' => [
                'target_post_id' => $post->id,
                'requested_fields' => ['faq'],
            ],
            'output_draft' => '<p>Unused</p>',
            'output_faq' => [['question' => 'AI question?', 'answer' => 'AI answer.']],
            'output_meta' => [
                'ai_governance' => [
                    'used_facts' => ['capacity' => 'verified'],
                ],
            ],
        ]);
    }

    private function actor(array $permissions)
    {
        $user = UserFactory::new()->create(['is_active' => true]);
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $user->givePermissionTo($permissions);
        $this->actingAs($user);

        return $user;
    }
}
