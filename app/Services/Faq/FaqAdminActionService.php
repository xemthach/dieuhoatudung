<?php

namespace App\Services\Faq;

use App\Models\Faq;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

class FaqAdminActionService
{
    public function duplicateAsDraft(Faq $faq): Faq
    {
        $this->assertReady();
        Gate::authorize('faq.create');

        return DB::transaction(function () use ($faq): Faq {
            $source = Faq::query()->findOrFail($faq->id);
            $copy = $source->replicate([
                'status',
                'reviewed_by',
                'reviewed_at',
                'published_at',
                'content_fingerprint',
                'normalized_search_text',
                'version',
            ]);
            $copy->is_active = false;
            $copy->version = 1;
            $provenance = is_array($faq->provenance) ? $faq->provenance : [];
            $copy->provenance = array_merge($provenance, ['duplicated_from' => $faq->id]);
            $copy->save();

            $topicIds = $faq->topics()->pluck('faq_topics.id')->all();
            if ($topicIds !== []) {
                $copy->topics()->sync($topicIds);
            }

            if (Schema::hasTable('faqables')) {
                $pivots = DB::table('faqables')->where('faq_id', $faq->id)->get();
                foreach ($pivots as $pivot) {
                    DB::table('faqables')->insert([
                        'faq_id' => $copy->id,
                        'faqable_id' => $pivot->faqable_id,
                        'faqable_type' => $pivot->faqable_type,
                        'sort_order' => $pivot->sort_order,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            return $copy->fresh();
        });
    }

    public function setActive(Faq $faq, bool $active): Faq
    {
        $this->assertReady();
        Gate::authorize('faq.edit');
        $faq->forceFill(['is_active' => $active])->save();

        return $faq->fresh();
    }

    public function assignTopics(iterable $faqs, array $topicIds): void
    {
        $this->assertReady();
        Gate::authorize('faq.edit');
        $topicIds = array_values(array_unique(array_map('intval', $topicIds)));
        foreach ($faqs as $faq) {
            if ($faq instanceof Faq) {
                $faq->topics()->syncWithoutDetaching($topicIds);
            }
        }
    }

    public function isPubliclyPreviewable(Faq $faq): bool
    {
        return $faq->status === 'published'
            && (bool) $faq->is_active
            && $faq->reviewed_by
            && $faq->reviewed_at
            && ! $faq->trashed();
    }

    public function publicPreviewUrl(Faq $faq): ?string
    {
        if (! $this->isPubliclyPreviewable($faq)) {
            return null;
        }

        return route('faq.dieu-hoa', ['q' => $faq->question]);
    }

    public function revisions(Faq $faq): array
    {
        if (! Schema::hasTable('faq_revisions')) {
            return [];
        }

        return DB::table('faq_revisions')
            ->where('faq_id', $faq->id)
            ->orderByDesc('version')
            ->limit(30)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    private function assertReady(): void
    {
        abort_unless(app(FaqSchema::class)->ready(), 403, 'Migration FAQ chưa hoàn tất.');
    }
}
