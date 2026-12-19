<?php

namespace App\Services\Catalogue;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use stdClass;

final class HvacEvidence
{
    public const SITE_MARKET = 'VN';

    public function registerDocument(array $data): int
    {
        $data = validator($data, [
            'brand_id' => ['required', 'exists:brands,id'],
            'document' => ['required', 'string', 'max:255'],
            'document_type' => ['required', Rule::in(HvacTaxonomy::DOCUMENT_TYPES)],
            'official_url' => ['required', 'url:https', 'max:2000'],
            'market_region' => ['required', 'regex:/^[A-Z]{2}$/D'],
            'revision' => ['required', 'string', 'max:80'],
            'sha256' => ['required', 'regex:/^[a-fA-F0-9]{64}$/D'],
            'retrieved_at' => ['required', 'date', 'before_or_equal:now'],
        ])->validate();

        return (int) DB::table('hvac_technical_evidence')->insertGetId($data + [
            'reference' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function verifyDocument(int $id, User $reviewer): void
    {
        self::authorizeReview($reviewer);
        $document = DB::table('hvac_technical_evidence')->find($id);
        if (! $document || $document->market_region !== self::SITE_MARKET) {
            HvacTaxonomy::reject('evidence', 'Cần tài liệu chính hãng có phạm vi Việt Nam.');
        }
        DB::table('hvac_technical_evidence')->where('id', $id)->where('status', 'CANDIDATE')->update([
            'status' => 'VERIFIED', 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function registerFact(
        int $documentId,
        string $claim,
        mixed $value,
        string $location,
        string $excerpt,
        ?Product $product = null,
        ?int $systemId = null,
        ?Product $related = null,
    ): int {
        validator([
            'document' => $documentId, 'claim' => $claim, 'location' => $location, 'excerpt' => $excerpt,
        ], [
            'document' => ['required', 'exists:hvac_technical_evidence,id'],
            'claim' => ['required', 'regex:/^[A-Za-z0-9_:-]{1,100}$/D'],
            'location' => ['required', 'string', 'max:255'],
            'excerpt' => ['required', 'string', 'max:8000'],
        ])->validate();

        $identity = $this->subjectIdentity($product, $systemId);
        if ($identity === null || ($related && self::productIdentity($related) === null)) {
            HvacTaxonomy::reject('evidence', 'Cần đúng một chủ thể có danh tính model và SKU xác định.');
        }

        return (int) DB::table('hvac_fact_evidence')->insertGetId([
            'reference' => (string) Str::uuid(),
            'technical_evidence_id' => $documentId,
            'product_id' => $product?->id,
            'system_id' => $systemId,
            'related_product_id' => $related?->id,
            'claim' => $claim,
            'value' => self::json($value),
            'page_or_table' => $location,
            'excerpt' => $excerpt,
            'subject_identity' => self::json($identity),
            'related_identity' => $related ? self::json(self::productIdentity($related)) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function verifyFact(int $id, User $reviewer): void
    {
        self::authorizeReview($reviewer);
        $fact = $this->fact($id);
        if (! $fact || ! $this->sourceApplies($fact)) {
            HvacTaxonomy::reject('evidence', 'Tài liệu chưa được duyệt hoặc danh tính model/thị trường đã đổi.');
        }
        DB::table('hvac_fact_evidence')->where('id', $id)->where('status', 'CANDIDATE')->update([
            'status' => 'VERIFIED', 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function revokeFact(int $id, User $reviewer): void
    {
        self::authorizeReview($reviewer);
        DB::table('hvac_fact_evidence')->where('id', $id)->where('status', 'VERIFIED')->update([
            'status' => 'REVOKED', 'updated_at' => now(),
        ]);
    }

    public static function authorizeReview(User $reviewer): void
    {
        abort_unless($reviewer->is_active && $reviewer->can('catalogue_dossier.review'), 403);
    }

    public function supports(
        int $id,
        string $claim,
        mixed $value,
        ?int $productId,
        ?int $systemId = null,
        ?int $relatedProductId = null,
    ): bool {
        $fact = $this->fact($id);

        return $fact !== null
            && $fact->status === 'VERIFIED'
            && $fact->reviewed_at !== null
            && $fact->claim === $claim
            && (int) $fact->product_id === (int) $productId
            && (int) $fact->system_id === (int) $systemId
            && (int) $fact->related_product_id === (int) $relatedProductId
            && self::json(json_decode($fact->value, true, flags: JSON_THROW_ON_ERROR)) === self::json($value)
            && $this->sourceApplies($fact);
    }

    public function trace(int $id): ?array
    {
        $fact = $this->fact($id);

        return $fact ? [
            'reference' => $fact->reference,
            'document' => $fact->document,
            'official_url' => $fact->official_url,
            'market_region' => $fact->market_region,
            'revision' => $fact->revision,
            'page_or_table' => $fact->page_or_table,
            'retrieved_at' => $fact->retrieved_at,
            'sha256' => $fact->sha256,
            'status' => $fact->status,
        ] : null;
    }

    public static function productIdentity(Product $product): ?array
    {
        if (blank($product->sku) || blank($product->model_code) || ! $product->brand_id) {
            return null;
        }

        return ['brand_id' => (int) $product->brand_id, 'sku' => trim($product->sku), 'model_code' => trim($product->model_code)];
    }

    private function subjectIdentity(?Product $product, ?int $systemId): ?array
    {
        if (($product === null) === ($systemId === null)) {
            return null;
        }
        if ($product) {
            return self::productIdentity($product);
        }
        $system = DB::table('hvac_systems')->find($systemId);
        if ($system === null || $system->product_id === null || ! ($anchor = Product::find($system->product_id))) {
            return null;
        }
        $identity = self::productIdentity($anchor);

        return $identity === null ? null : $identity + [
            'system_code' => $system->code, 'system_family' => $system->system_family, 'market_region' => $system->market_region,
        ];
    }

    private function fact(int $id): ?stdClass
    {
        return DB::table('hvac_fact_evidence as fact')
            ->join('hvac_technical_evidence as document', 'document.id', '=', 'fact.technical_evidence_id')
            ->where('fact.id', $id)
            ->first(['fact.*', 'document.status as document_status', 'document.brand_id as issuer', 'document.document',
                'document.official_url', 'document.market_region', 'document.revision', 'document.retrieved_at', 'document.sha256']);
    }

    private function sourceApplies(stdClass $fact): bool
    {
        if ($fact->document_status !== 'VERIFIED' || $fact->market_region !== self::SITE_MARKET) {
            return false;
        }
        $product = $fact->product_id ? Product::find($fact->product_id) : null;
        $systemId = $fact->system_id ? (int) $fact->system_id : null;
        $subject = $this->subjectIdentity($product, $systemId);
        $related = $fact->related_product_id ? Product::find($fact->related_product_id) : null;

        return $subject !== null
            && (int) $fact->issuer === $subject['brand_id']
            && ($subject['market_region'] ?? self::SITE_MARKET) === $fact->market_region
            && self::json($subject) === self::json(json_decode($fact->subject_identity, true, flags: JSON_THROW_ON_ERROR))
            && ($fact->related_product_id === null || ($related !== null
                && self::productIdentity($related) !== null
                && self::json(self::productIdentity($related)) === self::json(json_decode($fact->related_identity, true, flags: JSON_THROW_ON_ERROR))));
    }

    public static function json(mixed $value): string
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);
            }
            $value = array_map(fn ($item) => json_decode(self::json($item), true, flags: JSON_THROW_ON_ERROR), $value);
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
