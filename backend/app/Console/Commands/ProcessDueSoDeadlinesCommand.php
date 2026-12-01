<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Sales\Participants\ProcessDueSoDeadlinesParticipantInterface;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ProcessDueSoDeadlinesCommand extends Command
{
    protected $signature = 'sales-orders:process-due-deadlines
        {--chapter= : Optional chapter UUID filter}
        {--so=* : Optional Sales Order UUID filter(s)}
        {--evaluated-at= : Internal UTC evaluation timestamp (ISO-8601)}
        {--json : Output the structured ProcessDueSoDeadlinesResult JSON}';

    protected $description = 'Evaluate due RSV-01 unpaid reservation and RSV-04 accepted-backorder funding clocks.';

    public function handle(ProcessDueSoDeadlinesParticipantInterface $processor): int
    {
        $evaluatedAtRaw = $this->option('evaluated-at');
        $evaluatedAt = now('UTC')->toImmutable();
        if (is_string($evaluatedAtRaw) && $evaluatedAtRaw !== '') {
            try {
                $evaluatedAt = CarbonImmutable::parse($evaluatedAtRaw)->utc();
            } catch (Throwable) {
                $this->error('Invalid --evaluated-at timestamp.');

                return self::FAILURE;
            }
        }

        $chapterId = $this->option('chapter');
        $soIds = array_values(array_filter((array) $this->option('so'), fn ($v) => is_string($v) && $v !== ''));

        $input = [
            'chapter_id' => is_string($chapterId) && $chapterId !== '' ? $chapterId : null,
            'evaluated_at' => is_string($evaluatedAtRaw) && $evaluatedAtRaw !== ''
                ? $evaluatedAt->format('Y-m-d\TH:i:s.u\Z')
                : null,
            'trigger_mode' => is_string($evaluatedAtRaw) && $evaluatedAtRaw !== '' ? 'cli_verification_seam' : 'scheduled_catch_up',
            'target_so_ids' => $soIds !== [] ? $soIds : null,
            'public_http_bypass_used' => false,
            'candidate_commitments' => [],
        ];

        $result = DB::transaction(fn (): array => $processor->processDueSoDeadlines($input));

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
        } else {
            $this->info(sprintf(
                'Processed due SO deadlines at %s (rsv_01=%d, rsv_04=%d, untouched=%d, rsv_09=%d).',
                $result['evaluated_at'],
                count($result['rsv_01_outcomes'] ?? []),
                count($result['rsv_04_outcomes'] ?? []),
                count($result['untouched_commitments'] ?? []),
                count($result['rsv_09_late_payment_routes'] ?? []),
            ));
        }

        return self::SUCCESS;
    }
}
