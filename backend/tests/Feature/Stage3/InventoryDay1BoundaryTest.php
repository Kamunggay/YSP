<?php

namespace Tests\Feature\Stage3;

use App\Services\Inventory\Participants\ApplyLotRestrictionResolutionParticipant;
use App\Services\Inventory\Participants\PrepareActualIssueInventoryParticipant;
use App\Services\Inventory\Participants\PrepareOpeningInventoryParticipant;
use App\Services\Inventory\Participants\PrepareReceivingInventoryParticipant;
use App\Services\Inventory\Participants\PrepareRfDemandChangeParticipant;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class InventoryDay1BoundaryTest extends TestCase
{
    public function test_stage3_contracts_assign_zero_public_inventory_routes_and_preserve_stage1_stage2_compatibility(): void
    {
        $handoff = str_replace("\r\n", "\n", (string) file_get_contents(base_path('../contracts/stage3/handoff.yaml')));
        $openapi = str_replace("\r\n", "\n", (string) file_get_contents(base_path('../contracts/stage3/openapi.yaml')));
        $events = str_replace("\r\n", "\n", (string) file_get_contents(base_path('../contracts/stage3/events.yaml')));
        $validatePy = str_replace("\r\n", "\n", (string) file_get_contents(base_path('../contracts/stage3/validate.py')));

        $this->assertNotSame('', $handoff);
        $this->assertNotSame('', $openapi);
        $this->assertNotSame('', $events);
        $this->assertNotSame('', $validatePy);

        $this->assertMatchesRegularExpression(
            '/prepareCustomerReleaseInventory:\s+owner:\s+Efren\s+callers:[\s\S]+?public_http_route_permitted:\s+false\s+source_free_posting_permitted:\s+false/',
            $handoff
        );
        for ($step = 1; $step <= 9; $step++) {
            $this->assertMatchesRegularExpression("/- step: {$step}\b/", $handoff);
            $this->assertMatchesRegularExpression("/step: {$step}\b/", $openapi);
        }

        $this->assertStringContainsString("x-stage3-inventory-participants:\n  prepareCustomerReleaseInventory:", $openapi);
        $this->assertStringContainsString('existing_operations_intact: true', $openapi);

        foreach ([
            '/prepare-customer-release-inventory',
            '/reserve-so-stock',
            '/consume-so-reservation',
            '/stock-movements/post',
        ] as $forbiddenPath) {
            $this->assertStringContainsString("\"{$forbiddenPath}\"", $validatePy);
        }

        // Physical stock deduction co-emits inherited stage1.stock-lot.changed.v1 without inventing a Stage 3 stock event.
        $this->assertStringContainsString('  stage1.stock-lot.changed.v1:', $events);
        foreach ([
            'stage3.buyer.changed.v1',
            'stage3.sales-order.changed.v1',
            'stage3.sales-invoice.changed.v1',
            'stage3.payment.changed.v1',
            'stage3.customer-release.changed.v1',
        ] as $eventName) {
            $this->assertStringContainsString("  {$eventName}:", $events);
        }
    }

    public function test_router_and_http_boundary_reject_forbidden_inventory_participant_and_source_free_posting_routes(): void
    {
        $apiUris = collect(Route::getRoutes()->getRoutes())
            ->map(fn (LaravelRoute $route) => '/'.ltrim($route->uri(), '/'))
            ->all();

        $forbiddenFragments = [
            '/prepare-customer-release-inventory',
            '/reserve-so-stock',
            '/consume-so-reservation',
            '/stock-movements/post',
            '/booths',
            '/adj/',
        ];

        foreach ($forbiddenFragments as $fragment) {
            foreach ($apiUris as $uri) {
                $this->assertStringNotContainsString(
                    $fragment,
                    $uri,
                    "Stage 3 Inventory boundary violated: unexpected route {$uri} matches {$fragment}"
                );
            }
        }

        $chapterId = (string) Str::uuid();
        foreach ([
            ['POST', "/api/v1/chapters/{$chapterId}/prepare-customer-release-inventory"],
            ['POST', "/api/v1/chapters/{$chapterId}/reserve-so-stock"],
            ['POST', "/api/v1/chapters/{$chapterId}/consume-so-reservation"],
            ['POST', "/api/v1/chapters/{$chapterId}/stock-movements/post"],
            ['GET', "/api/v1/chapters/{$chapterId}/booths"],
            ['POST', "/api/v1/chapters/{$chapterId}/adj/1"],
        ] as [$method, $path]) {
            $this->json($method, $path)->assertNotFound();
        }
    }

    public function test_stage1_stock_read_routes_and_stage1_stage2_inventory_participants_remain_intact(): void
    {
        $registered = collect(Route::getRoutes()->getRoutes())
            ->mapWithKeys(fn (LaravelRoute $route) => [
                implode(',', $route->methods()).' /'.ltrim($route->uri(), '/') => true,
            ]);

        foreach ([
            'GET,HEAD /api/v1/chapters/{chapter_id}/stock',
            'GET,HEAD /api/v1/chapters/{chapter_id}/stock/variants/{variant_id}',
            'GET,HEAD /api/v1/chapters/{chapter_id}/stock/lots',
            'GET,HEAD /api/v1/chapters/{chapter_id}/stock/lots/{stock_lot_id}',
            'GET,HEAD /api/v1/chapters/{chapter_id}/stock/lots/{stock_lot_id}/eligibility',
            'GET,HEAD /api/v1/chapters/{chapter_id}/stock/lots/{stock_lot_id}/history',
        ] as $routeSignature) {
            $this->assertTrue(
                $registered->has($routeSignature),
                "Missing Stage 1 stock read route: {$routeSignature}"
            );
        }

        foreach ([
            PrepareOpeningInventoryParticipant::class,
            PrepareActualIssueInventoryParticipant::class,
            PrepareReceivingInventoryParticipant::class,
            ApplyLotRestrictionResolutionParticipant::class,
            PrepareRfDemandChangeParticipant::class,
        ] as $participantClass) {
            $this->assertTrue(class_exists($participantClass), "Missing Stage 1/2 participant {$participantClass}");
        }
    }
}
