<?php

declare(strict_types=1);

namespace App\Services\Sales\Participants;

interface CheckAndConsumeReleaseCoverageParticipantInterface
{
    /**
     * Synchronous transaction-local release coverage gate and consumption participant.
     * Enforces line-isolated verified credit and PAY-06 single-count consumption of
     * procurement_funding and release_coverage allocations.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function checkAndConsumeReleaseCoverage(array $input, bool $consume = true): array;
}
