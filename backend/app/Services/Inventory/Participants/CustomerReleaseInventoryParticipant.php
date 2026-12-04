<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

interface CustomerReleaseInventoryParticipant
{
    /**
     * Execute Efren's synchronous physical stock deduction inside postCustomerRelease's
     * single outer database transaction. Zero public HTTP routes or nested commits.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function prepareCustomerReleaseInventory(array $input): array;
}
