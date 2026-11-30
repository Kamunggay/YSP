<?php

declare(strict_types=1);

namespace App\Services\Sales\Participants;

interface ReserveSoStockParticipantInterface
{
    /**
     * Synchronously evaluate sale-eligible stockroom lots and commit lot-interval
     * SO reservations inside the caller's MySQL transaction.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function reserveSoStock(array $input): array;
}
