<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Exceptions\ContractException;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use stdClass;

/**
 * Shared Stage 3 request validation & query-selector parser built on OpeningDraftInput/AuthInput.
 */
final class Stage3Input
{
    public const SIGNED_PHP_MONEY = '/\A-?(0|[1-9][0-9]{0,11})\.[0-9]{2}\z/';

    /** @return array{string, array<string, mixed>} */
    public static function write(Request $request, callable $validator): array
    {
        return OpeningDraftInput::parseWrite($request, $validator);
    }

    /**
     * @param  list<string>  $allowed
     * @return array<string, string>
     */
    public static function selectors(Request $request, array $allowed = []): array
    {
        return OpeningDraftInput::selectors($request, $allowed);
    }

    public static function requireUuid(string $value, string $label = 'identifier'): string
    {
        return OpeningDraftInput::requireUuid($value, $label);
    }

    /**
     * Enforce a closed JSON object (additionalProperties: false) with exact required keys.
     *
     * @param  list<string>  $required
     * @param  list<array<string, string>>  $errors
     * @return array<string, mixed>
     */
    public static function closedObject(mixed $raw, array $required, string $pointer, array &$errors): array
    {
        if (! $raw instanceof stdClass) {
            $errors[] = self::error($pointer, 'invalid_type', 'Expected a JSON object.');

            return [];
        }
        $props = get_object_vars($raw);
        foreach ($required as $key) {
            if (! array_key_exists($key, $props)) {
                $errors[] = self::error("{$pointer}/{$key}", 'required', "Missing required field {$key}.");
            }
        }
        foreach (array_keys($props) as $key) {
            if (! in_array($key, $required, true)) {
                $errors[] = self::error("{$pointer}/{$key}", 'unknown_property', "Unexpected property {$key}.");
            }
        }

        return $props;
    }

    /** @param list<array<string, string>> $errors */
    public static function positiveInt(mixed $value, string $pointer, array &$errors, int $max = 2147483647): int
    {
        if (! is_int($value) || $value < 1 || $value > $max) {
            $errors[] = self::error($pointer, 'invalid_integer', 'Expected a positive integer.');

            return 0;
        }

        return $value;
    }

    /** @param list<array<string, string>> $errors */
    public static function boolField(mixed $value, string $pointer, array &$errors): bool
    {
        if (! is_bool($value)) {
            $errors[] = self::error($pointer, 'invalid_type', 'Expected a boolean.');

            return false;
        }

        return $value;
    }

    /** @param list<array<string, string>> $errors */
    public static function text(mixed $value, string $pointer, array &$errors, int $max = 500, bool $nullable = false): ?string
    {
        if ($value === null) {
            if ($nullable) {
                return null;
            }
            $errors[] = self::error($pointer, 'required', 'Expected non-empty text.');

            return null;
        }
        if (! is_string($value) || trim($value) === '' || ! preg_match('/\S/u', $value) || mb_strlen($value) > $max) {
            $errors[] = self::error($pointer, 'invalid_string', "Expected non-blank text up to {$max} characters.");

            return null;
        }

        return $value;
    }

    /** @param list<array<string, string>> $errors */
    public static function uuid(mixed $value, string $pointer, array &$errors, bool $nullable = false): ?string
    {
        if ($value === null && $nullable) {
            return null;
        }
        if (! is_string($value) || ! preg_match(AuthInput::UUID, $value)) {
            $errors[] = self::error($pointer, 'invalid_uuid', 'Expected a valid UUID.');

            return null;
        }

        return $value;
    }

    /** @param list<string> $allowed
     * @param  list<array<string, string>>  $errors
     */
    public static function enum(mixed $value, array $allowed, string $pointer, array &$errors): string
    {
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            $errors[] = self::error($pointer, 'invalid_enum', 'Value is not permitted.');

            return '';
        }

        return $value;
    }

    /** @param list<array<string, string>> $errors */
    public static function money(mixed $value, string $pointer, array &$errors, bool $positive = false, bool $negative = false): string
    {
        if (! is_string($value) || ! preg_match(self::SIGNED_PHP_MONEY, $value)) {
            $errors[] = self::error($pointer, 'invalid_amount', 'Expected canonical PHP money amount with 2 decimal places.');

            return '0.00';
        }
        $dec = BigDecimal::of($value);
        if ($positive && ! $dec->isPositive()) {
            $errors[] = self::error($pointer, 'invalid_amount', 'Amount must be greater than zero.');
        } elseif ($negative && ! $dec->isNegative()) {
            $errors[] = self::error($pointer, 'invalid_amount', 'Amount must be negative.');
        } elseif (! $negative && $dec->isNegative()) {
            $errors[] = self::error($pointer, 'invalid_amount', 'Amount cannot be negative.');
        }

        return $value;
    }

    /** @param list<array<string, string>> $errors */
    public static function quantity(mixed $value, string $pointer, array &$errors, bool $positive = false): string
    {
        if (! is_string($value) || ! preg_match(OpeningDraftInput::STOCK_QTY, $value)) {
            $errors[] = self::error($pointer, 'invalid_quantity', 'Expected canonical stock quantity string.');

            return '0';
        }
        if ($positive && ! BigDecimal::of($value)->isPositive()) {
            $errors[] = self::error($pointer, 'invalid_quantity', 'Quantity must be greater than zero.');
        }

        return $value;
    }

    /** @param list<array<string, string>> $errors */
    public static function instant(mixed $value, string $pointer, array &$errors, bool $nullable = false): ?CarbonImmutable
    {
        if ($value === null && $nullable) {
            return null;
        }
        if (! is_string($value) || ! preg_match(OpeningDraftInput::UTC_INSTANT, $value)) {
            $errors[] = self::error($pointer, 'invalid_instant', 'Expected UTC instant with microsecond precision.');

            return null;
        }
        $parsed = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s.u\Z', $value, 'UTC');
        if (! $parsed || $parsed->format('Y-m-d\TH:i:s.u\Z') !== $value) {
            $errors[] = self::error($pointer, 'invalid_instant', 'Invalid UTC calendar timestamp.');

            return null;
        }

        return $parsed;
    }

    public static function parseLimit(?string $raw): int
    {
        if ($raw === null) {
            return 25;
        }
        if (! preg_match('/\A(?:[1-9][0-9]?|100)\z/', $raw)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid limit selector.');
        }

        return (int) $raw;
    }

    public static function parseSearch(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw, ' ');
        if ($trimmed === '' || ! preg_match('/\S/u', $trimmed)
            || ! mb_check_encoding($trimmed, 'UTF-8') || mb_strlen($trimmed) > 80
            || preg_match('/[\x00-\x1f\x7f]/', $trimmed)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid search selector.');
        }

        return $trimmed;
    }

    /** @return array{pointer: string, code: string, message: string} */
    public static function error(string $pointer, string $code, string $message): array
    {
        return ['pointer' => $pointer, 'code' => $code, 'message' => $message];
    }
}
