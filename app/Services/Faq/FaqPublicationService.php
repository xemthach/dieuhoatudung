<?php

namespace App\Services\Faq;

use App\Models\Faq;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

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

    public function publish(Faq $faq, User $reviewer): Faq
    {
        Gate::forUser($reviewer)->authorize('faq.publish');
        return DB::transaction(function () use ($faq, $reviewer): Faq {
            $locked = Faq::query()->lockForUpdate()->findOrFail($faq->id);
            if ($locked->version !== $faq->version) {
                throw ValidationException::withMessages(['status' => 'Nội dung đã thay đổi; cần tải lại để duyệt.']);
            }
            $evidence = $locked->evidence ?? [];
            if (! is_array($evidence) || empty($evidence['verified']) || empty($evidence['sources'])) {
                throw ValidationException::withMessages(['evidence' => 'Cần nguồn đã xác minh trước khi xuất bản.']);
            }
            $locked->authorizePublication($reviewer);
            $locked->forceFill(['status' => 'published', 'is_active' => true,
                'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'published_at' => now()])->save();
            DB::table('faq_revisions')->insertOrIgnore([
                'faq_id' => $locked->id, 'version' => $locked->version,
                'snapshot' => json_encode($locked->getAttributes(), JSON_THROW_ON_ERROR),
                'actor_id' => $reviewer->id, 'created_at' => now(),
            ]);
            return $locked;
        });
    }
}
