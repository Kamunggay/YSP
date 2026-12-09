<?php

namespace Tests\Feature\Stage1B;

use App\Models\BrowserSession;
use App\Models\User;
use App\Services\Demo\DemoRehearsalSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DemoFlowRemediationTest extends TestCase
{
    use RefreshDatabase;

    private string $origin = 'https://opening.example.invalid';

    private function asOfficer(string $userId, ?string $actionKey = null): self
    {
        config(['app.url' => $this->origin]);
        app('url')->useOrigin($this->origin);
        app('url')->forceScheme('https');

        $session = new BrowserSession([
            'user_id' => $userId,
            'user_version' => User::findOrFail($userId)->version,
            'authentication_method' => 'authenticator',
            'authenticated_at' => now('UTC'),
            'expires_at' => now('UTC')->addHour(),
        ]);
        $token = $session->rotateToken();
        $session->save();

        $headers = [
            'Accept' => 'application/json',
            'Origin' => $this->origin,
            'X-XSRF-TOKEN' => $session->csrf_token,
        ];
        if ($actionKey !== null) {
            $headers['X-Action-Key'] = $actionKey;
        }

        return $this->flushHeaders()
            ->withCredentials()
            ->withUnencryptedCookie('ysp_session', $token)
            ->withHeaders($headers);
    }

    /** @return array<string, mixed> */
    private function ipcLine(string $custodianId): array
    {
        return [
            'line_id' => (string) Str::uuid(),
            'item_id' => DemoRehearsalSeeder::ITEM_KIT_A_ID,
            'variant_id' => DemoRehearsalSeeder::VARIANT_KIT_A_ID,
            'variant_material_version' => 1,
            'unit_id' => DemoRehearsalSeeder::UNIT_PCS_A_ID,
            'unit_material_version' => 1,
            'quantity_scale' => 0,
            'historical_variant_label' => 'Stage 1 Demo Kit Standard',
            'location_id' => DemoRehearsalSeeder::STOCKROOM_A_ID,
            'location_material_version' => 1,
            'regular_custodian_ids' => [$custodianId],
            'condition' => 'usable',
            'counted_quantity' => '12',
            'unit_value' => '25.00',
            'valuation_basis' => 'Synthetic acquisition cost',
            'provenance_reference' => 'Rehearsal Sheet 1',
            'restrictions' => [
                'state' => 'unrestricted',
                'allowed_uses' => ['internal_use', 'sale', 'booth_custody'],
                'event_ids' => [],
                'requesting_unit_ids' => [],
                'effective_from' => null,
                'effective_until' => null,
                'interpretation_id' => null,
                'source_condition_reference' => null,
            ],
        ];
    }

    public function test_incomplete_opening_seed_exposes_prereq_blockers_and_blocks_ipc_submit(): void
    {
        $this->artisan('ysp:seed-rehearsal', ['--incomplete-opening' => true])->assertExitCode(0);

        $res = $this->asOfficer(DemoRehearsalSeeder::LEADER_ID)
            ->get('/api/v1/chapters/'.DemoRehearsalSeeder::CHAPTER_A_ID.'/opening-setup');

        $res->assertOk()
            ->assertJsonPath('data.ready_to_submit', false)
            ->assertJsonPath('data.approved_cutoff_at', null);

        $prereqs = collect($res->json('data.prerequisites'))->keyBy('setting_key');
        $this->assertSame('effective', $prereqs->get('reference_series')['state']);
        $this->assertSame('unapproved', $prereqs->get('valuation_rounding')['state']);
        $this->assertSame('missing', $prereqs->get('ipc_authorization')['state']);

        // Create incomplete IPC and verify submit fails with structured chapter_setup_incomplete blockers.
        $createRes = $this->asOfficer(DemoRehearsalSeeder::LEADER_ID, (string) Str::uuid())
            ->postJson('/api/v1/chapters/'.DemoRehearsalSeeder::CHAPTER_A_ID.'/ipcs', [
                'material' => [
                    'cutoff_at' => '2026-12-08T00:00:00.000000Z',
                    'informal_movements_suspended' => true,
                    'policies' => [
                        ['setting_key' => 'reference_series', 'policy_id' => DemoRehearsalSeeder::POLICY_OPENING_REF_ID, 'version' => 1],
                    ],
                    'count_team' => [
                        ['user_id' => DemoRehearsalSeeder::LEADER_ID, 'regular_custodian' => true],
                    ],
                    'lines' => [
                        $this->ipcLine(DemoRehearsalSeeder::LEADER_ID),
                    ],
                    'notes' => 'Incomplete rehearsal draft',
                ],
            ]);

        $createRes->assertCreated();
        $ipcId = (string) $createRes->json('data.record.id');

        $submitRes = $this->asOfficer(DemoRehearsalSeeder::LEADER_ID, (string) Str::uuid())
            ->postJson('/api/v1/chapters/'.DemoRehearsalSeeder::CHAPTER_A_ID."/ipcs/{$ipcId}/submit", [
                'expected_revision' => 1,
                'material_version' => 1,
                'signed_ipc' => [
                    'evidence_id' => (string) Str::uuid(),
                    'version_id' => (string) Str::uuid(),
                    'attachments' => [
                        [
                            'attachment_id' => (string) Str::uuid(),
                            'sha256' => str_repeat('a', 64),
                        ],
                    ],
                ],
            ]);

        $submitRes->assertStatus(428)
            ->assertJsonPath('error.code', 'setup_blocked');
        $blockers = collect($submitRes->json('error.blockers'))->pluck('setting_key')->all();
        $this->assertContains('ipc_authorization', $blockers);
        $this->assertContains('valuation_rounding', $blockers);
    }

    public function test_complete_opening_setup_filters_counting_officers_and_enforces_ipc_count_permission(): void
    {
        $this->artisan('ysp:seed-rehearsal')->assertExitCode(0);

        $setupRes = $this->asOfficer(DemoRehearsalSeeder::LEADER_ID)
            ->get('/api/v1/chapters/'.DemoRehearsalSeeder::CHAPTER_A_ID.'/opening-setup');

        $setupRes->assertOk()
            ->assertJsonPath('data.ready_to_submit', true);
        $this->assertNotNull($setupRes->json('data.approved_cutoff_at'));

        $countingIds = collect($setupRes->json('data.counting_officers'))->pluck('user_id')->all();
        $this->assertContains(DemoRehearsalSeeder::LEADER_ID, $countingIds);
        $this->assertContains(DemoRehearsalSeeder::EFREN_ID, $countingIds);
        $this->assertContains(DemoRehearsalSeeder::INVENTORY_ONLY_ID, $countingIds);
        $this->assertNotContains(DemoRehearsalSeeder::GLENN_ID, $countingIds);
        $this->assertNotContains(DemoRehearsalSeeder::REQUESTER_ONLY_ID, $countingIds);

        // Creating IPC with requester.only (lacking ipc.count) in count_team must fail validation.
        $badTeam = $this->asOfficer(DemoRehearsalSeeder::LEADER_ID, (string) Str::uuid())
            ->postJson('/api/v1/chapters/'.DemoRehearsalSeeder::CHAPTER_A_ID.'/ipcs', [
                'material' => [
                    'cutoff_at' => '2026-12-08T00:00:00.000000Z',
                    'informal_movements_suspended' => true,
                    'policies' => [],
                    'count_team' => [
                        ['user_id' => DemoRehearsalSeeder::LEADER_ID, 'regular_custodian' => true],
                        ['user_id' => DemoRehearsalSeeder::REQUESTER_ONLY_ID, 'regular_custodian' => false],
                    ],
                    'lines' => [
                        $this->ipcLine(DemoRehearsalSeeder::LEADER_ID),
                    ],
                    'notes' => 'Invalid team test',
                ],
            ]);

        $badTeam->assertStatus(409)
            ->assertJsonPath('error.code', 'invalid_source');

        // Verify trigger_kind=so_shortage works cleanly for RepF list filter (ISS-15).
        $repfRes = $this->asOfficer(DemoRehearsalSeeder::GLENN_ID)
            ->get('/api/v1/chapters/'.DemoRehearsalSeeder::CHAPTER_A_ID.'/repfs?trigger_kind=so_shortage');
        $repfRes->assertOk()->assertJsonPath('data', []);
    }
}
