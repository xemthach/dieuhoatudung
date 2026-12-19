<?php

namespace App\Services\Catalogue;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class HvacContentFacts
{
    public function __construct(private readonly HvacCatalogue $catalogue, private readonly HvacOffers $offers) {}

    public function context(Product $product): array
    {
        $taxonomy = $this->catalogue->verifiedTaxonomy($product);
        if (! $taxonomy) {
            return [];
        }
        $systemId = $taxonomy->product_kind === 'system' ? DB::table('hvac_systems')->where('product_id', $product->id)->value('id') : null;
        $bundle = $this->offers->availability($product);
        $members = $systemId ? $this->catalogue->systemMembers($systemId) : (($bundle['complete'] ?? false) ? $bundle['items'] : collect());

        return [
            'taxonomy' => HvacCatalogue::axes($taxonomy),
            'attributes' => ($systemId ? $this->catalogue->attributes(systemId: $systemId) : $this->catalogue->attributes($product))
                ->mapWithKeys(fn ($row) => [$row['code'] => ['value' => $row['value'], 'unit' => $row['unit'], 'label' => $row['label']]])->all(),
            'configuration' => $members->map(fn ($item) => [
                'model' => $item['product']->model_code, 'quantity' => $item['quantity'], 'requiredness' => $item['requiredness'],
            ])->all(),
            'compatibility' => $this->catalogue->compatibilities($product)->map(fn ($edge) => [
                'model' => $edge['product']->model_code, 'relation' => $edge['relation'],
                'from_subject' => $edge['from_subject'], 'requiredness' => $edge['requiredness'],
            ])->all(),
        ];
    }

    public static function violations(string $plain, array $context): array
    {
        if ($context === []) {
            return [];
        }
        $text = self::ascii($plain);
        $attributes = $context['attributes'];
        $issues = [];
        $matched = $attributes['matched_capacity_btu']['value'] ?? null;
        if ($matched !== null) {
            $text = preg_replace('/(?<!\d)'.preg_quote((string) $matched, '/').'\s*btu(?:\/h)?\b/u', '', $text);
        }
        if (! HvacProductView::supportsLegacyCapacity((object) $context['taxonomy'])
            && preg_match('/\b\d[\d., ]*\s*(?:btu(?:\/h)?|hp|ma luc)\b/u', $text)) {
            $issues[] = 'hvac_evidence:capacity_subject';
        }

        $quality = [
            'hepa_claim' => '/\b(?:hepa|h1[0-9])\b/u',
            'uv' => '/\b(?:uv(?:[- ]?c)?|ultraviolet|tia cuc tim)\b/u',
            'ion' => '/\b(?:ion am|ion hoa|ionizer|ioniser|ion)\b/u',
        ];
        foreach ($quality as $key => $pattern) {
            $known = $attributes[$key]['value'] ?? null;
            $remaining = is_string($known) ? self::removeVerifiedPhrase($text, $known) : $text;
            if (preg_match($pattern, $remaining)) {
                $issues[] = 'hvac_evidence:'.$key;
            }
        }

        $remaining = $text;
        foreach ($context['configuration'] as $item) {
            if ($item['requiredness'] === 'INCLUDED') {
                $remaining = self::removeVerifiedPhrase($remaining, 'bao gồm '.$item['model']);
            }
        }
        foreach ($context['compatibility'] as $item) {
            if ($item['requiredness'] !== 'CONDITIONAL' && $item['relation'] !== 'REPLACES') {
                $remaining = self::removeVerifiedPhrase($remaining, 'tương thích với '.$item['model']);
            }
            if ($item['requiredness'] === 'INCLUDED' && match ($item['relation']) {
                'CONTROLLED_BY', 'REQUIRES' => $item['from_subject'],
                'INCLUDED_WITH', 'PANEL_FOR', 'RECEIVER_FOR', 'FILTER_FOR' => ! $item['from_subject'],
                default => false,
            }) {
                $remaining = self::removeVerifiedPhrase($remaining, 'bao gồm '.$item['model']);
            }
        }
        if (preg_match('/\b(?:tuong thich voi|compatible with|fits model|(?:bao gom|kem san|di kem|includes?|supplied with)\s+(?:(?:\S+\s+){0,2}(?:remote|panel|receiver|mat na|dieu khien|bo nhan|mang loc)|(?=[a-z0-9._\/-]*\d)[a-z0-9][a-z0-9._\/-]{2,}))\b/u', $remaining)) {
            $issues[] = 'hvac_evidence:compatibility_or_inclusion';
        }

        return $issues;
    }

    private static function ascii(string $text): string
    {
        return Str::ascii(Str::lower($text));
    }

    private static function removeVerifiedPhrase(string $text, string $phrase): string
    {
        return preg_replace('/(?<![a-z0-9])'.preg_quote(self::ascii($phrase), '/').'(?![a-z0-9_\/-]|\.[a-z0-9])/u', '', $text);
    }
}
