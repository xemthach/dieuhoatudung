<?php

namespace App\Services\Faq;

use App\Models\Faq;

class FaqHighlighter
{
    public function highlight(string $text, string $query): string
    {
        $text = strip_tags($text);
        $needle = Faq::normalizeSearchText(trim($query));
        if ($needle === '') {
            return e($text);
        }
        $characters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $folded = '';
        $offsets = [];
        foreach ($characters as $index => $character) {
            $part = Faq::normalizeSearchText($character);
            // Preserve spaces when mapping normalized offsets to original characters.
            if (preg_match('/\s/u', $character)) {
                $part = ' ';
            }
            for ($i = 0; $i < strlen($part); $i++) {
                $offsets[] = $index;
            }
            $folded .= $part;
        }
        $marked = [];
        foreach (array_slice(explode(' ', $needle), 0, 12) as $token) {
            if ($token === '') {
                continue;
            }
            $start = 0;
            while (($position = strpos($folded, $token, $start)) !== false) {
                $from = $offsets[$position] ?? null;
                $to = $offsets[$position + strlen($token) - 1] ?? null;
                if ($from !== null && $to !== null) {
                    for ($i = $from; $i <= $to; $i++) {
                        $marked[$i] = true;
                    }
                }
                $start = $position + max(1, strlen($token));
            }
        }
        $html = '';
        $open = false;
        foreach ($characters as $index => $character) {
            $next = isset($marked[$index]);
            if ($next !== $open) {
                $html .= $next ? '<mark>' : '</mark>';
                $open = $next;
            }
            $html .= e($character);
        }
        return $html.($open ? '</mark>' : '');
    }
}
