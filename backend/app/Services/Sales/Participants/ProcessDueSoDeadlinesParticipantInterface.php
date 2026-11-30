<?php

declare(strict_types=1);

namespace App\Services\Sales\Participants;

interface ProcessDueSoDeadlinesParticipantInterface
{
    /**
     * Evaluate due RSV-01 unpaid available-stock reservations and RSV-04 accepted-backorder
     * funding deadlines under commit-time row locks or durable CLI catch-up, plus RSV-09 late
     * payment recheck helpers. Zero public HTTP exposure.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function processDueSoDeadlines(array $input): array;
}
