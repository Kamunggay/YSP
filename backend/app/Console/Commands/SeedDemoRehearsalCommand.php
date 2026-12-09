<?php

namespace App\Console\Commands;

use App\Services\Demo\DemoRehearsalSeeder;
use Illuminate\Console\Command;

class SeedDemoRehearsalCommand extends Command
{
    protected $signature = 'ysp:seed-rehearsal
        {--incomplete-opening : Leave Chapter A valuation_rounding unapproved and ipc_authorization missing to verify setup blockers}';

    protected $description = 'Reset and seed deterministic non-production Stage 1-4 rehearsal chapters, accounts, catalogue, and policies.';

    public function handle(DemoRehearsalSeeder $seeder): int
    {
        if (app()->environment('production')) {
            $this->error('Refusing to run ysp:seed-rehearsal in production.');

            return self::FAILURE;
        }

        $incompleteOpening = (bool) $this->option('incomplete-opening');
        $summary = $seeder->seed($incompleteOpening);

        $this->info(sprintf(
            'Seeded rehearsal dataset (incomplete_opening=%s) for REH-CH-A (%s) and REH-CH-B (%s) with %d accounts.',
            $incompleteOpening ? 'true' : 'false',
            $summary['chapter_a_id'],
            $summary['chapter_b_id'],
            count($summary['users']),
        ));

        return self::SUCCESS;
    }
}
