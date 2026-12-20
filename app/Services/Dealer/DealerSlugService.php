<?php

namespace App\Services\Dealer;

use App\Models\Dealer;
use App\Models\Redirect;
use App\Services\SlugGeneratorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DealerSlugService
{
    public function save(Dealer $dealer, array $data): Dealer
    {
        return DB::transaction(function () use ($dealer, $data) {
            $dealer = Dealer::lockForUpdate()->findOrFail($dealer->id);
            unset($data['_code_signature']);
            if (array_key_exists('code', $data) && $data['code'] !== $dealer->code) {
                app(DealerCodeGenerator::class)->authorizeManual();
                if (blank($data['code'])) {
                    throw ValidationException::withMessages(['code' => 'Không được xóa mã đại lý hiện có.']);
                }
            }
            $old = $dealer->slug;
            $wasPublic = $dealer->is_active;
            $slug = app(SlugGeneratorService::class)->normalize($data['slug'] ?? $old, 'dai-ly');
            $data['slug'] = $slug;
            if ($slug !== $old) {
                if (Dealer::withTrashed()->where('slug', $slug)->whereKeyNot($dealer->id)->exists()
                    || Redirect::withTrashed()->where('source_url', route('dealers.show', $slug, false))->exists()) {
                    throw ValidationException::withMessages(['slug' => 'Slug hoặc URL lịch sử đã được sử dụng. Chọn slug khác.']);
                }
                $data['slug'] = $slug;
            }
            $dealer->update($data);
            if ($slug !== $old && $wasPublic) {
                Redirect::create(['source_url' => route('dealers.show', $old, false),
                    'target_url' => route('dealers.show', $dealer->slug, false), 'status_code' => 301, 'is_active' => true]);
            }

            return $dealer;
        });
    }
}
