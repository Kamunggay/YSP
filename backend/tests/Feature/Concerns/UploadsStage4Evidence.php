<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use Illuminate\Support\Str;

trait UploadsStage4Evidence
{
    /** @return array{evidence_id: string, version_id: string, attachments: list<array{attachment_id: string, sha256: string}>} */
    private function uploadAndPickPngEvidence(string $chapterId, string $actorId, string $purpose, string $recordId, bool $withInk): array
    {
        $image = imagecreatetruecolor(64, 32);
        if ($withInk) {
            imageline($image, 4, 18, 50, 8, 0xFFFFFF);
        }
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        $base = "/api/v1/chapters/{$chapterId}";
        $upload = $this->sendRawMultipartPaper(
            "{$base}/evidence",
            $actorId,
            (string) Str::uuid(),
            ['purpose' => $purpose, 'record_id' => $recordId],
            [['filename' => 'evidence.png', 'media_type' => 'image/png', 'bytes' => $bytes]],
        )->assertCreated()->assertJsonPath('data.attachments.0.sha256', hash('sha256', $bytes))->json('data');

        $query = http_build_query(['purpose' => $purpose, 'record_id' => $recordId, 'q' => $upload['version_id']]);
        $candidate = $this->asBrowserOfficer($actorId)->get("{$base}/candidates/evidence?{$query}")
            ->assertOk()->assertHeader('Cache-Control', 'no-store')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.version_id', $upload['version_id'])->json('data.0');

        return [
            'evidence_id' => $candidate['evidence_id'],
            'version_id' => $candidate['version_id'],
            'attachments' => array_map(
                fn (array $attachment): array => ['attachment_id' => $attachment['attachment_id'], 'sha256' => $attachment['sha256']],
                $candidate['attachments'],
            ),
        ];
    }
}
