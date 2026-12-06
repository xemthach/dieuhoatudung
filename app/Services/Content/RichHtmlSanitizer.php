<?php

namespace App\Services\Content;

final class RichHtmlSanitizer
{
    private const ALLOWED_TAGS = '<h1><h2><h3><h4><p><br><ul><ol><li><blockquote><strong><b><em><i><u><s><code><pre><table><thead><tbody><tr><th><td><a><hr><figure><figcaption><img>';

    public function sanitize(string $html): string
    {
        $html = preg_replace('#<(script|style|iframe|object|embed|form|input|button|svg|math)[^>]*>.*?</\1>#is', '', $html) ?? '';
        $html = strip_tags($html, self::ALLOWED_TAGS);
        $html = preg_replace('/\s(on[a-z]+|style|class|id|contenteditable)=(["\'].*?["\']|[^\s>]*)/iu', '', $html) ?? '';
        $html = preg_replace('/href=(["\'])\s*(?:javascript|data):.*?\1/iu', 'href="#"', $html) ?? '';
        $html = preg_replace_callback('/<a\b[^>]*>/iu', static function (array $match): string {
            $previous = libxml_use_internal_errors(true);
            $dom = new \DOMDocument;
            $dom->loadHTML('<?xml encoding="UTF-8">'.$match[0].'</a>', LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $link = $dom->getElementsByTagName('a')->item(0);
            $href = trim($link?->getAttribute('href') ?? '');
            $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));
            $relative = str_starts_with($href, '#') || (str_starts_with($href, '/') && ! str_starts_with($href, '//'));
            if (preg_match('/[\s\x00-\x1F\x7F]/u', $href) || str_contains($href, '\\')
                || (! $relative && ! in_array($scheme, ['http', 'https', 'mailto', 'tel'], true))) {
                return '<a>';
            }

            return '<a href="'.e($href).'">';
        }, $html) ?? '';
        $html = preg_replace_callback('/<img\b[^>]*>/iu', static function (array $match): string {
            $previous = libxml_use_internal_errors(true);
            $dom = new \DOMDocument;
            $dom->loadHTML('<?xml encoding="UTF-8">'.$match[0], LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $image = $dom->getElementsByTagName('img')->item(0);
            if (! $image) {
                return '';
            }
            $src = trim($image->getAttribute('src'));
            if (! preg_match('#^(https?://[^\s]+|/(?!/)[^\s]*)$#i', $src) || str_contains($src, '\\')) {
                return '';
            }

            return '<img src="'.e($src).'" alt="'.e($image->getAttribute('alt')).'" loading="lazy">';
        }, $html) ?? '';

        return trim($html);
    }
}
