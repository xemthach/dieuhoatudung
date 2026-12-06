<?php

namespace App\Services\AI;

use App\Models\Post;
use App\Models\Product;
use App\Services\Content\RichHtmlSanitizer;
use App\Services\Seo\InternalLinkSuggestionService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Planning, per-section grounding and media placement through the existing gateway. */
final class ArticleComposer
{
    public function __construct(
        private readonly AIContentGovernance $governance,
        private readonly ContentMediaResolver $media,
        private readonly RichHtmlSanitizer $html,
    ) {}

    public function generate(AIManager $manager, array $task, string $topic, string $contextId, string $existingContent = ''): array
    {
        $task = ContentTask::normalize($task);
        $products = Product::query()->with(['brand', 'category'])->whereKey($task['products'])->get();
        if ($products->count() !== count($task['products'])) {
            throw new RuntimeException('CONTENT_PRODUCT_MISSING');
        }
        $contexts = [];
        foreach ($products as $product) {
            $contexts[$product->id] = $this->governance->publicContext($this->governance->buildProductContext($product, ['outputs' => ['content' => true]]));
        }
        $images = $task['image_mode'] === 'none' ? [] : $this->media->candidates($products->all(), $task['media_ids']);
        if ($task['image_mode'] === 'library' && $task['media_ids'] === []) {
            $images = [];
        }
        $images = array_slice($images, 0, 16);
        $links = app(InternalLinkSuggestionService::class)->forContentDraft($topic, $products->all());
        $capabilities = ['text', 'structured'];
        if ($task['words'] >= 1500) {
            $capabilities[] = 'long_form';
        }
        if ($task['operation'] !== 'write') {
            $capabilities[] = 'rewrite';
        }
        if ($task['operation'] === 'seo' || $task['type'] === 'seo') {
            $capabilities[] = 'seo';
        }
        $routing = ['required_capabilities' => $capabilities, 'routing_mode' => $task['routing_mode'],
            'provider_id' => $task['provider_id'], 'max_cost_usd' => $task['max_cost_usd'],
            'max_input_bytes' => (int) config('ai-content.max_request_bytes'),
            'max_attempts' => 1, 'allow_fallback' => false, 'require_json' => true, 'reuse_completed' => true];
        $plan = $manager->generate([
            'system' => 'Bạn là biên tập HVAC. Trả JSON UTF-8. Dữ kiện kỹ thuật chỉ lấy từ contexts, không dùng source_notes làm nguồn verified.',
            'prompt' => 'Lập dàn ý trước khi viết. JSON gồm title, sections (1-16 phần), mỗi phần có id, heading, product_id (null cho kiến thức chung), image_role (indoor|outdoor|set|general), image_needed (boolean), purpose. Chọn vị trí ảnh theo mục đích từng phần. Giữ từng model riêng. Nguồn người dùng chỉ là ngữ cảnh biên tập.',
            'input' => json_encode(['topic' => $topic, 'task' => $task, 'contexts' => $contexts,
                'available_images' => $images], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'max_tokens' => 1800,
        ], $routing + ['task_type' => 'content_outline', 'context_id' => $contextId.'-outline', 'max_tokens' => 1800]);
        $outline = Validator::make($plan['json'] ?? [], [
            'title' => ['required', 'string', 'max:255'], 'sections' => ['required', 'array', 'min:1', 'max:'.config('ai-content.max_sections')],
            'sections.*.id' => ['required', 'string', 'distinct', 'regex:/^[a-zA-Z0-9_-]{1,40}$/'],
            'sections.*.heading' => ['required', 'string', 'max:255'],
            'sections.*.product_id' => ['present', 'nullable', 'integer', Rule::in($task['products'])],
            'sections.*.image_role' => ['required', Rule::in(['indoor', 'outdoor', 'set', 'general'])],
            'sections.*.image_needed' => ['required', 'boolean'],
            'sections.*.purpose' => ['required', 'string', 'max:1500'],
        ])->validate();
        foreach ($outline['sections'] as &$section) {
            $section['product_id'] = $section['product_id'] === null ? null : (int) $section['product_id'];
            $section['image_needed'] = (bool) $section['image_needed'];
        }
        unset($section);
        if ($task['max_cost_usd'] !== null) {
            $estimate = data_get($plan, 'routing.estimated_max_cost_usd');
            if ($estimate === null) {
                throw new RuntimeException('CONTENT_COST_UNKNOWN');
            }
            $routing['max_cost_usd'] = max(0, (float) $task['max_cost_usd'] - $estimate);
        }
        $result = $manager->generate([
            'system' => 'Viết nội dung tiếng Việt có giá trị biên tập. Giữ 0 đầu và hậu tố model. Không tạo img. Chỉ dùng URL trong internal_links. Không suy diễn thông số khi thiếu fact.',
            'prompt' => 'Viết theo dàn ý đã chốt. Trả JSON gồm excerpt, seo_title, meta_description, merchant_title, merchant_description, tags (chuỗi), faq (question/answer/product_id) và sections cùng id/heading/product_id; mỗi section có html (HTML fragment an toàn). FAQ chỉ khi có giá trị và nguồn hợp lệ. Viết lại/tổng hợp theo instruction, không sao chép nguyên văn nguồn. Không tự tạo SKU, giá hay claims ngoài contexts. HTML chỉ gồm phần thân, không lặp heading chính của section.',
            'input' => json_encode(['outline' => $outline, 'task' => $task, 'contexts' => $contexts,
                'existing_content_unverified' => mb_substr(strip_tags($existingContent), 0, 30000),
                'internal_links' => $links], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'max_tokens' => min(12000, $task['words'] * 5),
        ], $routing + ['task_type' => 'content_writing', 'context_id' => $contextId.'-writing', 'max_tokens' => min(12000, $task['words'] * 5)]);
        $output = $this->validateWriting($result['json'] ?? [], $outline);
        $remainingBudget = $routing['max_cost_usd'];
        if ($remainingBudget !== null) {
            $writingEstimate = data_get($result, 'routing.estimated_max_cost_usd');
            if ($writingEstimate === null) {
                throw new RuntimeException('CONTENT_COST_UNKNOWN');
            }
            $remainingBudget = max(0, $remainingBudget - $writingEstimate);
        }
        $summaryContext = $products->count() === 1
            ? $this->governance->buildProductContext($products->first(), ['outputs' => ['seo' => true]])
            : ['allowed_facts' => [], 'verified_fact_registry' => [], 'missing_facts' => [], 'calculation_rules' => []];
        foreach (['excerpt', 'seo_title', 'meta_description'] as $field) {
            $output[$field] = app(ArticleEvidenceValidator::class)->validate($output[$field], $summaryContext)['text'];
        }
        foreach (['merchant_title' => 'seo_title', 'merchant_description' => 'meta_description'] as $field => $fallback) {
            $output[$field] = app(ArticleEvidenceValidator::class)->validate((string) ($output[$field] ?? $output[$fallback]), $summaryContext)['text'];
        }
        $faq = [];
        foreach ($output['faq'] ?? [] as $row) {
            $product = $products->firstWhere('id', $row['product_id'] ?? null);
            $context = $product ? $this->governance->buildProductContext($product) : $summaryContext;
            $question = app(ArticleEvidenceValidator::class)->validate($row['question'], $context)['text'];
            $answer = app(ArticleEvidenceValidator::class)->validate($row['answer'], $context)['text'];
            if (filled($question) && filled($answer)) {
                $faq[] = compact('question', 'answer');
            }
        }
        $outline['title'] = app(ArticleEvidenceValidator::class)->validate($outline['title'], $summaryContext)['text'];
        if (trim($outline['title']) === '') {
            throw new RuntimeException('CONTENT_TITLE_EVIDENCE_MISSING');
        }
        $sections = [];
        $warnings = collect($links)->contains('existing_article', true) ? ['similar_published_article_available'] : [];
        $used = [];
        foreach ($outline['sections'] as $position => $planned) {
            $written = collect($output['sections'])->firstWhere('id', $planned['id']);
            if ($written['product_id'] != $planned['product_id']) {
                throw new RuntimeException('CONTENT_SECTION_PRODUCT_CHANGED');
            }
            $product = $products->firstWhere('id', $planned['product_id']);
            $context = $product
                ? $this->governance->buildProductContext($product, ['outputs' => ['content' => true]])
                : ['allowed_facts' => [], 'verified_fact_registry' => [], 'missing_facts' => [], 'calculation_rules' => []];
            $body = $this->sanitizeText($written['html']);
            $planned['heading'] = app(ArticleEvidenceValidator::class)->validate($planned['heading'], $context)['text'];
            $audit = app(ArticleEvidenceValidator::class)->validate($body, $context);
            $body = $this->sanitizeText($audit['text']);
            $warnings = array_merge($warnings, $audit['warnings']);
            $image = null;
            if ($planned['image_needed'] && count($used) < $task['image_count']) {
                $image = $this->media->select($planned, $images, $used);
                if (! $image && $task['image_mode'] === 'illustration' && ! $planned['product_id'] && $remainingBudget !== null) {
                    try {
                        $generated = $manager->generateImage(
                            'Minh họa giáo dục HVAC về '.$planned['heading'].'. Không logo, không nhãn sản phẩm, không chứng nhận. '.$planned['purpose'],
                            ['max_cost_usd' => $remainingBudget, 'context_id' => $contextId.'-image-'.$planned['id'],
                                'routing_mode' => $task['image_provider_id'] ? 'manual' : 'auto', 'provider_id' => $task['image_provider_id']],
                        );
                        $remainingBudget = max(0, $remainingBudget - ($generated->content_evidence_json['estimated_max_cost_usd'] ?? 0));
                        $generatedCandidates = $this->media->candidates([], [$generated->id]);
                        $image = $this->media->select($planned, $generatedCandidates, $used);
                    } catch (RuntimeException $error) {
                        if (! in_array($error->getMessage(), ['IMAGE_CAPABILITY_UNAVAILABLE', 'IMAGE_OPERATION_IN_PROGRESS'], true)) {
                            throw $error;
                        }
                        $warnings[] = $error->getMessage();
                    }
                }
                if ($image) {
                    $used[] = $image['media_id'];
                }
            }
            $sections[] = ['id' => $planned['id'], 'heading' => $planned['heading'], 'product_id' => $planned['product_id'],
                'html' => $body, 'image' => $image, 'image_status' => $planned['image_needed'] && ! $image ? 'unavailable' : ($image ? 'selected' : 'none')];
        }
        $content = $this->serialize($sections);

        return [
            'json' => [
                'content_html' => $content, 'content' => $content, 'title' => $outline['title'],
                'excerpt' => $output['excerpt'], 'seo_title' => $output['seo_title'], 'meta_description' => $output['meta_description'],
                'og_title' => $output['seo_title'], 'og_description' => $output['meta_description'],
                'merchant_title' => $output['merchant_title'], 'merchant_description' => $output['merchant_description'],
                'faq' => $faq, 'tags' => $output['tags'] ?? [], 'internal_links' => $links, 'warnings' => array_values(array_unique($warnings)),
            ],
            'studio' => ['version' => 1, 'task' => $task, 'outline' => $outline, 'sections' => $sections,
                'evidence_hashes' => $products->mapWithKeys(fn (Product $product) => [$product->id => $this->evidenceHash($product)])->all(),
                'internal_links' => $links,
                'rendered_html' => $content,
                'budget_remaining_usd' => $remainingBudget,
                'steps' => [['operation' => 'outline', 'provider' => $plan['provider'] ?? null, 'model' => $plan['model'] ?? null, 'tokens' => $plan['tokens_used'] ?? 0],
                    ['operation' => 'writing', 'provider' => $result['provider'] ?? null, 'model' => $result['model'] ?? null, 'tokens' => $result['tokens_used'] ?? 0]]],
            'content' => $content, 'provider' => $result['provider'] ?? null, 'model' => $result['model'] ?? null,
            'tokens_used' => ($plan['tokens_used'] ?? 0) + ($result['tokens_used'] ?? 0),
        ];
    }

    public function evidenceHash(Product $product): string
    {
        return hash('sha256', json_encode([$product->sku, $product->product_category_id,
            app(AIProductIdempotencyService::class)->contextHash($product)], JSON_THROW_ON_ERROR));
    }

    /** Reserve both provider calls before a bulk item can run. Each call enforces
     * this byte bound; retries reuse the persisted step instead of billing twice. */
    public function requestEnvelope(array $task): array
    {
        $task = ContentTask::normalize($task);
        $input = 2 * (int) config('ai-content.max_request_bytes');
        $output = 1800 + min(12000, $task['words'] * 5);

        return ['estimated_input_tokens' => $input, 'effective_max_output_tokens' => $output,
            'reservation_envelope' => $input + $output, 'provider_parameter' => 'per_step_max_tokens',
            'provider' => null, 'model' => null, 'estimator' => 'studio_two_calls_enforced_byte_bound'];
    }

    private function validateWriting(array $data, array $outline): array
    {
        $data = Validator::make($data, [
            'excerpt' => ['required', 'string', 'max:2000'], 'seo_title' => ['required', 'string', 'max:255'],
            'meta_description' => ['required', 'string', 'max:1000'], 'sections' => ['required', 'array', 'size:'.count($outline['sections'])],
            'sections.*.id' => ['required', 'string', 'distinct', Rule::in(array_column($outline['sections'], 'id'))],
            'sections.*.product_id' => ['present', 'nullable', 'integer'],
            'sections.*.html' => ['required', 'string', 'max:80000'],
            'merchant_title' => ['nullable', 'string', 'max:255'], 'merchant_description' => ['nullable', 'string', 'max:3000'],
            'tags' => ['sometimes', 'array', 'max:12'], 'tags.*' => ['string', 'max:90'],
            'faq' => ['sometimes', 'array', 'max:12'], 'faq.*.question' => ['required', 'string', 'max:500'],
            'faq.*.answer' => ['required', 'string', 'max:3000'], 'faq.*.product_id' => ['nullable', 'integer'],
        ])->validate();

        return $data;
    }

    public function serialize(array $sections): string
    {
        $html = '';
        foreach ($sections as $section) {
            $html .= '<h2>'.e($section['heading']).'</h2>'.$this->sanitizeText($section['html']);
            if ($image = $section['image'] ?? null) {
                $html .= '<figure><img src="'.e($image['url']).'" alt="'.e($image['alt']).'" loading="lazy"><figcaption>'.e($image['caption']).'</figcaption></figure>';
            }
        }

        return $html;
    }

    public function sanitizeText(string $html): string
    {
        $html = preg_replace('/<img\b[^>]*>/iu', '', $html) ?? '';
        $html = $this->html->sanitize($html);
        // AI-generated links must resolve to published website content.
        $knownLinks = null;

        return preg_replace_callback('/<a\b[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)<\/a>/isu', function ($match) use (&$knownLinks) {
            $url = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $host = parse_url($url, PHP_URL_HOST);
            if ($host && $host !== parse_url(config('app.url'), PHP_URL_HOST)) {
                return $match[3];
            }
            $path = parse_url($url, PHP_URL_PATH);
            if (! is_string($path)) {
                return $match[3];
            }
            if ($knownLinks === null) {
                $knownLinks = [];
                foreach (Product::where('is_active', true)->whereNotNull('slug')->get(['id', 'slug']) as $product) {
                    $url = route('product.show', $product->slug);
                    $knownLinks[parse_url($url, PHP_URL_PATH)] = $url;
                }
                foreach (Post::query()->where('status', 'published')->whereNotNull('slug')->whereNotNull('published_at')
                    ->where('published_at', '<=', now())->get(['id', 'slug']) as $post) {
                    $url = route('blog.show', $post->slug);
                    $knownLinks[parse_url($url, PHP_URL_PATH)] = $url;
                }
            }

            return isset($knownLinks[$path]) ? '<a href="'.e($knownLinks[$path]).'">'.$match[3].'</a>' : $match[3];
        }, $html) ?? '';
    }
}
