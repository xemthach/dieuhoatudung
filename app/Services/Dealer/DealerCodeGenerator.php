<?php

namespace App\Services\Dealer;

use App\Models\Dealer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DealerCodeGenerator
{
    public function __construct(private readonly DealerOnboardingSettings $settings) {}

    public function generate(): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = $this->candidate();
            if (!Dealer::withTrashed()->where('code', $code)->exists()) {
                return $code;
            }
        }
        throw ValidationException::withMessages(['code' => 'Không thể tạo mã duy nhất. Hãy thử lại.']);
    }

    protected function candidate(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < (int)$this->settings->get('code_length'); $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $this->settings->get('code_prefix').'-'.$code;
    }

    public function signature(string $code): string
    {
        return hash_hmac('sha256', (auth()->id() ?? 'guest').'|'.$code, (string)config('app.key'));
    }

    public function isGeneratedPreview(string $code, ?string $signature): bool
    {
        return filled($signature) && hash_equals($this->signature($code), $signature);
    }

    public function authorizeManual(): void
    {
        if (!$this->settings->get('manual_code_override')) {
            throw ValidationException::withMessages(['code' => 'Chính sách hiện tại không cho phép nhập mã thủ công.']);
        }
        Gate::authorize('dealer.override_code');
    }
}
