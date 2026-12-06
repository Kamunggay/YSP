<?php

declare(strict_types=1);

namespace App\Services\Stage4;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Shared formatting and Asia/Manila UTC window helpers for Stage 4A read projections.
 */
final class Stage4Value
{
    public static function instant(mixed $value): string
    {
        if ($value instanceof CarbonImmutable) {
            return $value->utc()->format('Y-m-d\TH:i:s.u\Z');
        }
        if ($value instanceof Carbon) {
            return $value->toImmutable()->utc()->format('Y-m-d\TH:i:s.u\Z');
        }

        return CarbonImmutable::parse((string) ($value ?: 'now'), 'UTC')->utc()->format('Y-m-d\TH:i:s.u\Z');
    }

    public static function php(mixed $value): string
    {
        return (string) BigDecimal::of((string) $value)->toScale(2, RoundingMode::HalfUp);
    }

    public static function inOptionalPeriod(mixed $instant, ?CarbonImmutable $fromUtc, ?CarbonImmutable $untilUtc): bool
    {
        if ($fromUtc === null || $untilUtc === null || $instant === null) {
            return true;
        }
        $at = $instant instanceof CarbonImmutable
            ? $instant
            : ($instant instanceof Carbon ? $instant->toImmutable() : CarbonImmutable::parse((string) $instant, 'UTC'));

        return $at->gte($fromUtc) && $at->lt($untilUtc);
    }
}
