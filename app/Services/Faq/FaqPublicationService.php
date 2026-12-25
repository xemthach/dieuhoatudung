<?php

namespace App\Services\Faq;

use App\Models\Faq;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class FaqPublicationService
{
    public function candidate(array $attributes, ?Model $context = null): Faq
    {
        return DB::transaction(function () use ($attributes, $context): Faq {
            $question = trim(strip_tags((string) ($attributes['question'] ?? '')));
            $answer = trim(strip_tags((string) ($attributes['answer'] ?? '')));
            if ($question === '' || $answer === '') {
                throw ValidationException::withMessages(['question' => 'Câu hỏi và câu trả lời không được để trống.']);
            }
            $fingerprint = hash('sha256', Faq::normalizeSearchText($question)."\0".Faq::normalizeSearchText($answer));
            $faq = Faq::query()->where('content_fingerprint', $fingerprint)->lockForUpdate()->first();
            if (! $faq) {
                $faq = Faq::create([
                    'question' => $question, 'answer' => $answer,
                    'group' => $attributes['group'] ?? null,
                    'source_type' => $attributes['source_type'] ?? 'ai',
                    'provenance' => $attributes['provenance'] ?? [],
                    'evidence' => $attributes['evidence'] ?? [],
                    'sort_order' => $attributes['sort_order'] ?? 0,
                    'is_active' => false,
                ]);
            }
            if ($context && method_exists($context, 'faqs')) {
                $context->faqs()->syncWithoutDetaching([$faq->id]);
            }
            return $faq;
        });
    }

    public function approve(Faq $faq, User $reviewer): Faq
    {
        Gate::forUser($reviewer)->authorize('faq.edit');

        return DB::transaction(function () use ($faq, $reviewer): Faq {
            $locked = $this->lockCurrent($faq);
            if ($locked->status === 'published' || $this->isApproved($locked)) {
                return $locked;
            }
            $this->validateEvidence($locked);
            $locked->forceFill([
                'status' => 'approved',
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
            ]);
            if (! $locked->save()) {
                throw new RuntimeException('FAQ approval was cancelled.');
            }

            return $locked;
        });
    }

    /** The single-record action explicitly combines review and publication. */
    public function publish(Faq $faq, User $publisher): Faq
    {
        return $this->publishRecord($faq, $publisher, reviewAndPublish: true);
    }

    public function publishApproved(Faq $faq, User $publisher): Faq
    {
        return $this->publishRecord($faq, $publisher, reviewAndPublish: false);
    }

    private function publishRecord(Faq $faq, User $publisher, bool $reviewAndPublish): Faq
    {
        Gate::forUser($publisher)->authorize('faq.publish');

        return DB::transaction(function () use ($faq, $publisher, $reviewAndPublish): Faq {
            $locked = $this->lockCurrent($faq);
            if ($locked->status === 'published') {
                return $locked;
            }
            $approved = $this->isApproved($locked);
            if (! $approved && ! $reviewAndPublish) {
                throw ValidationException::withMessages(['approval' => 'Chưa duyệt']);
            }
            $this->validateEvidence($locked);
            $time = now();
            $locked->authorizePublication($publisher);
            $locked->forceFill([
                'status' => 'published',
                'is_active' => true,
                'published_at' => $time,
                ...($approved ? [] : ['reviewed_by' => $publisher->id, 'reviewed_at' => $time]),
            ]);
            if (! $locked->save()) {
                throw new RuntimeException('FAQ publication was cancelled.');
            }
            DB::table('faq_revisions')->insertOrIgnore([
                'faq_id' => $locked->id, 'version' => $locked->version,
                'snapshot' => json_encode($locked->getAttributes(), JSON_THROW_ON_ERROR),
                'actor_id' => $publisher->id, 'created_at' => $time,
            ]);

            return $locked;
        });
    }

    private function lockCurrent(Faq $faq): Faq
    {
        $locked = Faq::query()->lockForUpdate()->findOrFail($faq->id);
        if ($locked->version !== $faq->version) {
            throw ValidationException::withMessages(['status' => 'Nội dung đã thay đổi; cần tải lại để duyệt.']);
        }

        return $locked;
    }

    private function isApproved(Faq $faq): bool
    {
        return $faq->status === 'approved' && $faq->reviewed_by !== null && $faq->reviewed_at !== null;
    }

    private function validateEvidence(Faq $faq): void
    {
        $evidence = $faq->evidence ?? [];
        if (! is_array($evidence) || empty($evidence['verified']) || empty($evidence['sources'])) {
            throw ValidationException::withMessages(['evidence' => 'Thiếu nguồn đã xác minh']);
        }
    }
}
