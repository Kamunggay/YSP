<?php

namespace App\Services\Shared;

use App\Exceptions\ContractException;
use App\Services\Authority\ChapterAuthority;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

final class SnapshotPage
{
    public static function response(
        Request $request,
        string $chapterId,
        string $scope,
        array $filters,
        int $limit,
        ?string $rawCursor,
        array $items,
        int $snapshotVersion,
        array $snapshotContext = [],
        bool $filterMismatchIsStale = false,
    ): JsonResponse {
        $digest = $snapshotContext === []
            ? null
            : CanonicalJson::sha256([$snapshotVersion, $items, $snapshotContext]);
        $effectiveVersion = $snapshotContext === []
            ? $snapshotVersion
            : 1 + ((int) hexdec(substr((string) $digest, 0, 8)) % 2147483647);

        return response()
            ->json(self::paginate(
                $request,
                $chapterId,
                $scope,
                $filters,
                $limit,
                $rawCursor,
                ['data' => $items],
                $effectiveVersion,
                $digest,
                filterMismatchIsStale: $filterMismatchIsStale,
            ))
            ->header('Cache-Control', 'no-store');
    }

    public static function sections(
        Request $request,
        string $chapterId,
        string $scope,
        array $filters,
        int $limit,
        ?string $rawCursor,
        array $sections,
        array $snapshotContext = [],
        ?CarbonImmutable $observedAt = null,
    ): array {
        $digest = CanonicalJson::sha256([$sections, $snapshotContext]);
        $version = 1 + ((int) hexdec(substr($digest, 0, 8)) % 2147483647);

        return self::paginate($request, $chapterId, $scope, $filters, $limit, $rawCursor, $sections, $version, $digest, $observedAt);
    }

    public static function observedAt(?string $cursor): CarbonImmutable
    {
        $decoded = $cursor === null ? [] : self::decode($cursor);
        if ($cursor !== null && ! isset($decoded['observed_at'])) {
            throw new ContractException(400, 'invalid_selector', 'Invalid report cursor.');
        }

        return isset($decoded['observed_at'])
            ? CarbonImmutable::parse($decoded['observed_at'], 'UTC')
            : CarbonImmutable::now('UTC');
    }

    private static function paginate(
        Request $request,
        string $chapterId,
        string $scope,
        array $filters,
        int $limit,
        ?string $rawCursor,
        array $sections,
        int $snapshotVersion,
        ?string $snapshotHash = null,
        ?CarbonImmutable $observedAt = null,
        bool $filterMismatchIsStale = false,
    ): array {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $userId = $request->user()->id;
        $filtersHash = CanonicalJson::sha256($filters);
        $grantsHash = hash('sha256', CanonicalJson::encode($authority->grants->map(fn ($grant) => [
            $grant->id, $grant->duty_code, (int) $grant->version, $grant->scope,
        ])->all()));
        $snapshotHash ??= CanonicalJson::sha256([$snapshotVersion, $sections['data']]);
        $offset = 0;
        $expires = now('UTC')->addMinutes(5)->timestamp;

        if ($rawCursor !== null) {
            $decoded = self::decode($rawCursor);
            if (($decoded['scope'] ?? null) !== $scope
                || ($decoded['user'] ?? null) !== $userId
                || ($decoded['chapter'] ?? null) !== $chapterId
                || ($decoded['limit'] ?? null) !== $limit
                || (! $filterMismatchIsStale && ($decoded['filters'] ?? null) !== $filtersHash)) {
                throw new ContractException(400, 'invalid_selector', 'Cursor does not match request selectors.');
            }
            if (($decoded['expires'] ?? 0) <= now('UTC')->timestamp
                || ($decoded['authority_version'] ?? null) !== $authority->version
                || ($decoded['grants'] ?? null) !== $grantsHash
                || ($decoded['filters'] ?? null) !== $filtersHash
                || ($decoded['snapshot'] ?? null) !== $snapshotHash) {
                throw new ContractException(409, 'snapshot_stale', 'List snapshot is stale; restart pagination.');
            }
            $maxCount = max(array_map(count(...), $sections));
            $offset = (int) $decoded['offset'];
            if ($offset <= 0 || ($maxCount > 0 && $offset >= $maxCount) || ($maxCount === 0 && $offset > 0)) {
                throw new ContractException(400, 'invalid_selector', 'Invalid pagination cursor offset.');
            }
            $expires = (int) $decoded['expires'];
        }

        $slice = array_map(fn (array $items) => array_slice($items, $offset, $limit), $sections);
        $nextCursor = $offset + $limit < max(array_map(count(...), $sections))
            ? Crypt::encryptString(json_encode([
                'scope' => $scope,
                'user' => $userId,
                'chapter' => $chapterId,
                'authority_version' => $authority->version,
                'grants' => $grantsHash,
                'filters' => $filtersHash,
                'limit' => $limit,
                'snapshot' => $snapshotHash,
                'offset' => $offset + $limit,
                'expires' => $expires,
                ...($observedAt === null ? [] : ['observed_at' => $observedAt->toISOString()]),
            ], JSON_THROW_ON_ERROR))
            : null;

        return $slice + [
            'page' => [
                'next_cursor' => $nextCursor,
                'snapshot_version' => max(1, $snapshotVersion),
            ],
        ];
    }

    private static function decode(string $cursor): array
    {
        if (strlen($cursor) > 1024 || trim($cursor) === '') {
            throw new ContractException(400, 'invalid_selector', 'Invalid cursor.');
        }
        try {
            $value = json_decode(Crypt::decryptString($cursor), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw new ContractException(400, 'invalid_selector', 'Invalid cursor.');
        }
        if (! is_array($value) || ! is_int($value['offset'] ?? null)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid cursor.');
        }

        return $value;
    }
}
