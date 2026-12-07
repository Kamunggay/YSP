<?php

declare(strict_types=1);

namespace App\Services\Shared;

use Illuminate\Http\Response;

final class PrintableHtmlResponse
{
    public const PRINT_CSP = "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'";

    /** @return array<string, string> */
    public static function headers(): array
    {
        return [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => self::PRINT_CSP,
            'X-Content-Type-Options' => 'nosniff',
        ];
    }

    /** @param array<string, mixed> $data */
    public static function view(string $view, array $data = []): Response
    {
        return response(view($view, $data)->render(), 200, self::headers());
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, list<array<string, mixed>>>  $sections
     * @param  array<string, mixed>  $totals
     * @param  array<string, mixed>  $labels
     */
    public static function report(array $metadata, array $sections, array $totals, array $labels = []): Response
    {
        $stockUnits = array_values(is_array($labels['stock_units'] ?? null) ? $labels['stock_units'] : []);
        $unitByVariant = [];
        foreach ($stockUnits as $entry) {
            if (is_array($entry) && isset($entry['variant_id'], $entry['unit'])) {
                $unitByVariant[(string) $entry['variant_id']] = (string) $entry['unit'];
            }
        }

        $formattedTotals = [];
        foreach ($totals as $field => $value) {
            $formattedTotals[(string) $field] = str_ends_with((string) $field, '_php')
                ? 'PHP '.(string) $value
                : $value;
        }

        $formattedSections = [];
        foreach ($sections as $section => $rows) {
            $formattedSections[(string) $section] = array_map(
                fn (array $row): array => self::sanitizeValue($row, $unitByVariant),
                $rows,
            );
        }

        return self::view('reports.printable', [
            'metadata' => $metadata,
            'businessTimezone' => (string) ($labels['business_timezone'] ?? 'Asia/Manila'),
            'stockUnits' => $stockUnits,
            'totals' => $formattedTotals,
            'sections' => $formattedSections,
            'labels' => $labels,
        ]);
    }

    /**
     * Strip raw evidence/signature URLs or image payloads while preserving safe identifiers,
     * and attach explicit unit and PHP currency labels for printable HTML output.
     *
     * @param  array<string, string>  $unitByVariant
     */
    private static function sanitizeValue(mixed $value, array $unitByVariant, ?string $contextUnit = null, ?string $key = null): mixed
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if ($value === null) {
            return '—';
        }
        if (is_scalar($value)) {
            $str = (string) $value;
            if ($key !== null && (str_ends_with($key, '_php') || $key === 'amount_php')) {
                return 'PHP '.$str;
            }
            if ($key !== null && $contextUnit !== null && str_ends_with($key, 'quantity')) {
                return $str.' '.$contextUnit;
            }
            if (preg_match('/\A(?:https?:\/\/|data:image\/)/i', $str) === 1) {
                return '[omitted]';
            }

            return $str;
        }
        if (! is_array($value)) {
            return '[omitted]';
        }

        $rowUnit = $contextUnit
            ?? (isset($value['unit_code']) ? (string) $value['unit_code'] : null)
            ?? (isset($value['unit']) && is_string($value['unit']) ? $value['unit'] : null)
            ?? (isset($value['variant_id']) ? ($unitByVariant[(string) $value['variant_id']] ?? null) : null);

        $out = [];
        foreach ($value as $k => $item) {
            $field = (string) $k;
            if (self::isRedactedPrintKey($field)) {
                if (is_array($item)) {
                    $evId = $item['evidence_id'] ?? $item['bytes']['evidence_id'] ?? null;
                    if (is_string($evId) && $evId !== '') {
                        $out[$field] = 'Evidence '.$evId;
                    }
                }

                continue;
            }
            $out[$k] = self::sanitizeValue($item, $unitByVariant, $rowUnit, is_string($k) ? $k : null);
        }

        return $out;
    }

    private static function isRedactedPrintKey(string $key): bool
    {
        if (in_array($key, ['evidence', 'supplier_followup_evidence', 'refund_execution_proof', 'signed_ipc', 'attachments'], true)) {
            return true;
        }

        return str_contains($key, 'url') || str_contains($key, 'signature_image') || str_contains($key, 'image_data');
    }
}
