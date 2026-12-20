<?php

namespace App\Services\AI;

final class FactCheckBlockedException extends \RuntimeException
{
    public function __construct(public readonly array $draft)
    {
        parent::__construct('AI output bi chan fact-check: '.implode(', ', array_unique($draft['blocked_claims'] ?? [])));
    }
}
