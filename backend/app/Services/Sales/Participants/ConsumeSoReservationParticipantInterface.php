<?php

declare(strict_types=1);

namespace App\Services\Sales\Participants;

interface ConsumeSoReservationParticipantInterface
{
    /**
     * Synchronously consume protected SO reservation intervals inside the caller's
     * postCustomerRelease commit transaction. Rejects unprotected or expired/released reservations.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function consumeSoReservation(array $input): array;
}
