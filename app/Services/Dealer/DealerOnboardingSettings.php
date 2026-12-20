<?php

namespace App\Services\Dealer;

use App\Services\Settings\SettingService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class DealerOnboardingSettings
{
    public const DEFAULTS = [
        'code_prefix' => 'DL', 'code_length' => 6, 'auto_generate_code' => true,
        'manual_code_override' => false, 'auto_generate_slug' => true,
        'logo_default_mode' => 'INITIALS_LOGO', 'logo_initials_rule' => 'last_two',
        'logo_background' => '#0F766E', 'logo_foreground' => '#FFFFFF',
        'logo_size' => 256, 'logo_radius' => 32, 'logo_palette' => ['#0F766E', '#1D4ED8', '#7C3AED'],
        'default_logo' => null, 'cover_collection' => 'dealer_cover_wallpapers',
        'random_cover_enabled' => true, 'default_cover' => null,
        'ai_default_prompt' => 'default_v1', 'ai_default_tone' => 'professional',
        'ai_default_length' => 'standard', 'ai_generate_seo_enabled' => true,
        'ai_draft_review_required' => true,
    ];

    public function __construct(private readonly SettingService $settings) {}

    public function get(string $key): mixed
    {
        return $this->describe($key)['effective'];
    }

    public function describe(string $key): array
    {
        if (!array_key_exists($key, self::DEFAULTS)) {
            throw new \InvalidArgumentException('Unknown Dealer onboarding setting.');
        }
        $configured = $this->settings->get('dealer_onboarding.'.$key);
        $effective = $configured ?? self::DEFAULTS[$key];
        $source = $configured === null ? 'default' : 'configured';
        if (in_array($key, ['ai_generate_seo_enabled', 'ai_draft_review_required', 'auto_generate_code', 'manual_code_override', 'auto_generate_slug', 'random_cover_enabled'], true) && $configured !== null) {
            $effective = filter_var($configured, FILTER_VALIDATE_BOOLEAN);
        }
        if ($key === 'ai_draft_review_required') {
            $wanted = $configured === null ? true : filter_var($configured, FILTER_VALIDATE_BOOLEAN);
            if ($configured !== null && $wanted === false) {
                return ['configured' => false, 'effective' => true, 'source' => 'mandatory_contract'];
            }
            $effective = true;
            $source = $configured === null ? 'default' : 'configured';
            $configured = $configured === null ? true : $wanted;
        }

        return compact('configured', 'effective', 'source');
    }

    public function all(): array
    {
        return array_map(fn ($key) => $this->get($key), array_combine(array_keys(self::DEFAULTS), array_keys(self::DEFAULTS)));
    }

    public function save(array $data): void
    {
        Gate::authorize('settings.edit');
        $data = array_intersect_key($data, self::DEFAULTS);
        Validator::make($data, [
            'code_prefix' => ['required', 'regex:/^[A-Z0-9]{1,12}$/'],
            'code_length' => ['required', 'integer', 'between:6,24'],
            'logo_default_mode' => ['required', Rule::in(['INITIALS_LOGO', 'PROJECT_DEFAULT', 'MANUAL_UPLOAD'])],
            'logo_initials_rule' => ['required', Rule::in(['first_two', 'last_two'])],
            'logo_background' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'logo_foreground' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'logo_size' => ['required', 'integer', 'between:64,1024'],
            'logo_radius' => ['required', 'integer', 'between:0,512'],
            'logo_palette' => ['required', 'array', 'min:1', 'max:20'],
            'logo_palette.*' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'cover_collection' => ['required', 'regex:/^[a-z0-9_-]{1,100}$/'],
            'default_logo' => ['nullable', 'string', 'max:1000'],
            'default_cover' => ['nullable', 'string', 'max:1000'],
            'ai_default_prompt' => ['required', Rule::in(array_keys(config('ai-dealer.prompt_templates', [])))],
            'ai_default_tone' => ['required', Rule::in(array_keys(config('ai-dealer.tones', [])))],
            'ai_default_length' => ['required', Rule::in(['concise', 'standard', 'detailed'])],
            'auto_generate_code' => ['boolean'], 'manual_code_override' => ['boolean'],
            'auto_generate_slug' => ['boolean'], 'random_cover_enabled' => ['boolean'],
            'ai_generate_seo_enabled' => ['boolean'], 'ai_draft_review_required' => ['boolean'],
        ])->validate();
        foreach ($data as $key => $value) {
            $this->settings->set('dealer_onboarding.'.$key, $value, type: is_int($value) ? 'integer' : 'text');
        }
    }
}
