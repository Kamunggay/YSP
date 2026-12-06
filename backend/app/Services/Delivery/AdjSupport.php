<?php

declare(strict_types=1);

namespace App\Services\Delivery;

final class AdjSupport
{
    public const ACTIONS = [
        'createAdj' => 'adjs.manage',
        'replaceAdj' => 'adjs.manage',
        'submitAdj' => 'adjs.manage',
        'recordAdjRecount' => 'adjs.recount',
        'approveAdj' => 'adjs.approve',
        'returnAdjForRevision' => 'adjs.approve',
        'rejectAdj' => 'adjs.approve',
        'reviseAdj' => 'adjs.manage',
        'cancelAdj' => 'adjs.manage',
        'postAdj' => 'adjs.post',
    ];
}
