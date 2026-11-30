<?php

declare(strict_types=1);

namespace App\Services\Sales\Participants;

interface VerifySoProcurementFundingGateParticipantInterface
{
    /**
     * Synchronous transaction-local SO procurement funding gate called inside RepF writes
     * for so_shortage lines. Verifies FINANCE-approved cost, buyer acceptance, active RSV-04
     * clock, and verified OR procurement_funding credit meeting approved cost.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function verifySoProcurementFundingGate(array $input): array;
}
