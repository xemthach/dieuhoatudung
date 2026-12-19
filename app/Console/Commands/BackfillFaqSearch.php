<?php

namespace App\Console\Commands;

use App\Models\Faq;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillFaqSearch extends Command
{
    protected $signature = 'faq:backfill {--apply : Persist normalized fields; never approve or delete FAQ} {--after=0 : Resume after this FAQ ID}';

    protected $description = 'Audit/backfill FAQ search fingerprints in chunks without changing legacy content or approval';

    public function handle(): int
    {
        $count = 0;
        DB::table('faqs')->where('id', '>', max(0, (int) $this->option('after')))
            ->orderBy('id')->chunkById(200, function ($rows) use (&$count): void {
                foreach ($rows as $row) {
                    $question = Faq::normalizeSearchText($row->question);
                    $answer = Faq::normalizeSearchText(strip_tags($row->answer));
                    if ($this->option('apply')) {
                        DB::table('faqs')->where('id', $row->id)->update([
                            'content_fingerprint' => hash('sha256', $question."\0".$answer),
                            'normalized_search_text' => Faq::normalizeSearchText(trim(implode(' ', array_filter([$row->group, $row->question, strip_tags($row->answer)])))),
                        ]);
                    }
                    $count++;
                }
                $this->line('last_id='.$rows->last()->id);
            });
        $this->info(($this->option('apply') ? 'Updated ' : 'Dry run: ').$count.' FAQ rows; no approval/content/relation changes.');
        return self::SUCCESS;
    }
}
