<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

/**
 * Closed contract for Stage 3 prepareCustomerReleaseInventory participant
 * (PrepareCustomerReleaseInventoryInput and PrepareCustomerReleaseInventoryResult).
 */
interface CustomerReleaseInventoryParticipant
{
    public const REJECTION_REASONS = [
        'authority_denied',
        'version_conflict',
        'reservation_conflict',
        'stock_held',
        'stock_ineligible',
        'insufficient_release_coverage',
        'evidence_mismatch',
        'already_posted',
        'handover_unresolved',
    ];

    /**
     * Validate closed PrepareCustomerReleaseInventoryInput and execute inside the caller's MySQL transaction.
     *
     * @param  array<string, mixed>  $input
     * @return array{outcome: 'ready', posting: array<string, mixed>}|array{outcome: 'rejected', reason: string}
     */
    public function prepareCustomerReleaseInventory(array $input): array;
}
