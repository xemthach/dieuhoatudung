<?php

namespace App\Services\AI;

final class DealerFactCheckBlockedException extends \RuntimeException
{
    public const CODE = 'policy_blocked';

    public function __construct(
        public readonly array $blockedClaims,
        public readonly array $affectedFields,
        public readonly array $validationErrors,
        public readonly array $audit = [],
    ) {
        $claims = array_values(array_unique(array_map('strval', $blockedClaims)));
        parent::__construct('DEALER_FACT_CHECK_BLOCKED:'.implode('|', $claims));
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
