<?php

use App\Http\Controllers\ActualIssueController;
use App\Http\Controllers\AdjController;
use App\Http\Controllers\AdjOperationController;
use App\Http\Controllers\BackorderCostController;
use App\Http\Controllers\BoothCheckoutController;
use App\Http\Controllers\BoothCloseoutController;
use App\Http\Controllers\BoothController;
use App\Http\Controllers\BoothCountController;
use App\Http\Controllers\BoothOperationController;
use App\Http\Controllers\BoothQueryController;
use App\Http\Controllers\BoothReportController;
use App\Http\Controllers\BoothReturnController;
use App\Http\Controllers\BoothSaleController;
use App\Http\Controllers\BrowserSessionController;
use App\Http\Controllers\BuyerController;
use App\Http\Controllers\CandidateListController;
use App\Http\Controllers\CatalogueController;
use App\Http\Controllers\ChapterAccessController;
use App\Http\Controllers\CustomerReleaseController;
use App\Http\Controllers\CustomerReleaseOperationController;
use App\Http\Controllers\DonationController;
use App\Http\Controllers\DonationMutationController;
use App\Http\Controllers\DonationOperationController;
use App\Http\Controllers\FinanceOperationController;
use App\Http\Controllers\FinanceReportController;
use App\Http\Controllers\FinancialResolutionController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InternalRfController;
use App\Http\Controllers\NotificationSubscriptionController;
use App\Http\Controllers\OfficerAlertController;
use App\Http\Controllers\OpeningInventoryController;
use App\Http\Controllers\PaperEvidenceController;
use App\Http\Controllers\PaymentAccountCandidateController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProcurementOperationController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\ReceivingDiscrepancyAndHoldController;
use App\Http\Controllers\ReceivingOperationController;
use App\Http\Controllers\ReceivingReportController;
use App\Http\Controllers\RepfController;
use App\Http\Controllers\RepfMutationController;
use App\Http\Controllers\ReservationAndHoldController;
use App\Http\Controllers\SalesInvoiceController;
use App\Http\Controllers\SalesOperationController;
use App\Http\Controllers\SalesOrderController;
use App\Http\Controllers\Stage2InventoryQueryController;
use App\Http\Controllers\Stage2ReportController;
use App\Http\Controllers\StockQueryController;
use App\Http\Controllers\SupplierFollowupController;
use App\Http\PaperEvidenceDownload;
use App\Services\Donations\DonationWorkflow;
use App\Services\Procurement\PurchaseOrderWorkflow;
use App\Services\Procurement\QuotationWorkflow;
use App\Services\Procurement\RepfWorkflow;
use App\Services\Receiving\ReceivingExceptionWorkflow;
use App\Services\Receiving\ReceivingReportWorkflow;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);

// ================= AUTH & SESSION (13 endpoints) =================
Route::prefix('v1/auth')->group(function () {
    Route::get('/csrf', [BrowserSessionController::class, 'csrf']);
    Route::post('/sign-in', [BrowserSessionController::class, 'signIn']);
    Route::get('/session', [BrowserSessionController::class, 'session']);
    Route::post('/sign-out', [BrowserSessionController::class, 'signOut']);
    Route::post('/authenticator/enrollments', [BrowserSessionController::class, 'beginEnrollment']);
    Route::post('/authenticator/enrollments/confirm', [BrowserSessionController::class, 'confirmEnrollment']);
    Route::post('/authenticator/challenge', [BrowserSessionController::class, 'completeAuthenticatorChallenge']);
    Route::post('/recovery/challenge', [BrowserSessionController::class, 'completeRecoveryChallenge']);
    Route::get('/recovery-codes', [BrowserSessionController::class, 'recoveryCodes']);
    Route::post('/recovery-codes/rotate', [BrowserSessionController::class, 'rotateRecoveryCodes']);
    Route::get('/memberships', [ChapterAccessController::class, 'memberships'])->middleware('browser.authority:reads');
    Route::post('/notification-subscriptions/authorize', [NotificationSubscriptionController::class, 'authorizeSession'])->middleware('browser.authority:notifications');
});

// ================= SECURED CHAPTER CONTEXT =================
Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads', 'stage-one.chapter')->group(function () {
    Route::get('/context', [ChapterAccessController::class, 'context']);
    Route::get('/access', [ChapterAccessController::class, 'access']);
    Route::get('/candidates/officers', [CandidateListController::class, 'officers'])->middleware('stage-one.action:candidates.read');
    Route::get('/candidates/requesting-units', [CandidateListController::class, 'requestingUnits'])->middleware('stage-one.action:candidates.read');
    Route::get('/candidates/evidence', [CandidateListController::class, 'evidence'])->middleware('stage-one.action:evidence.read');
    Route::get('/candidates/events', [CandidateListController::class, 'events'])->middleware('stage-one.action:candidates.read');
    Route::get('/candidates/buyers', [CandidateListController::class, 'buyers'])->middleware('stage-one.action:buyers.read');
    Route::get('/replenishment/needs', [Stage2InventoryQueryController::class, 'listReplenishmentNeeds'])->middleware('stage-one.action:replenishment.read');
    Route::get('/booths/{booth_id}/eligible-stock', [BoothQueryController::class, 'eligibleStock'])->middleware('stage-one.action:booth_sales.read');
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:evidence', 'stage-one.chapter')->name('paper-evidence.')->group(function () {
    Route::post('/evidence', [PaperEvidenceController::class, 'upload'])->middleware('stage-one.action:evidence.prepare')->name('upload');
    Route::get('/evidence/{evidence_id}', [PaperEvidenceController::class, 'show'])->middleware('stage-one.action:evidence.read')->name('show');
    Route::get('/evidence/{evidence_id}/versions', [PaperEvidenceController::class, 'versions'])->middleware('stage-one.action:evidence.read,history.read')->name('versions');
    Route::post('/evidence/{evidence_id}/versions', [PaperEvidenceController::class, 'upload'])->middleware('stage-one.action:evidence.prepare')->name('replace');
    Route::get('/evidence/{evidence_id}/versions/{version_id}', [PaperEvidenceController::class, 'showVersion'])->middleware('stage-one.action:evidence.read,history.read')->name('show-version');
    Route::get('/evidence/{evidence_id}/versions/{version_id}/attachments/{attachment_id}/content', [PaperEvidenceController::class, 'retrieveAttachment'])
        ->middleware('stage-one.action:'.implode(',', PaperEvidenceDownload::ACTIONS))->name('download');
});

Route::post('/v1/chapters/{chapter_id}/notification-subscriptions/authorize', [NotificationSubscriptionController::class, 'authorizeChapter'])
    ->middleware('browser.authority:notifications');

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads', 'stage-one.chapter', 'stage-one.action:repf.read')->group(function () {
    Route::get('/repfs', [RepfController::class, 'index']);
    Route::get('/repfs/{repf_id}', [RepfController::class, 'show']);
    Route::get('/repfs/{repf_id}/history', [RepfController::class, 'history']);
    Route::get('/repfs/{repf_id}/versions/{version}', [RepfController::class, 'version']);
    Route::get('/repfs/{repf_id}/related', [RepfController::class, 'related']);
    Route::get('/repfs/{repf_id}/print', [RepfController::class, 'print']);
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads', 'stage-one.chapter')->group(function () {
    Route::get('/procurement-operations/by-key', [ProcurementOperationController::class, 'byKey']);
    Route::get('/procurement-operations/{operation_id}', [ProcurementOperationController::class, 'show']);
    Route::get('/repfs/{repf_id}/quotations', [QuotationController::class, 'index'])->middleware('stage-one.action:quotation.read');
    Route::get('/purchase-orders', [PurchaseOrderController::class, 'index'])->middleware('stage-one.action:po.read');
    Route::get('/purchase-orders/{po_id}', [PurchaseOrderController::class, 'show'])->middleware('stage-one.action:po.read');
    Route::get('/purchase-orders/{po_id}/history', [PurchaseOrderController::class, 'history'])->middleware('stage-one.action:po.read,history.read');
    Route::get('/purchase-orders/{po_id}/versions/{version}', [PurchaseOrderController::class, 'version'])->middleware('stage-one.action:po.read,history.read');
    Route::get('/purchase-orders/{po_id}/related', [PurchaseOrderController::class, 'related'])->middleware('stage-one.action:po.read');
    Route::get('/purchase-orders/{po_id}/print', [PurchaseOrderController::class, 'print'])->middleware('stage-one.action:po.read');
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads,read_committed', 'stage-one.chapter')->group(function () {
    Route::post('/internal-rfs/{rf_id}/cancel', [InternalRfController::class, 'cancelInternalRf'])->middleware('stage-one.action:rf.draft', 'idempotent');
    foreach ([
        'createRepf' => ['POST', '/repfs'],
        'replaceRepf' => ['PUT', '/repfs/{repf_id}'],
        'submitRepf' => ['POST', '/repfs/{repf_id}/submit'],
        'reviewRepfBudget' => ['POST', '/repfs/{repf_id}/budget-review'],
        'resumeRepfReview' => ['POST', '/repfs/{repf_id}/resume-review'],
        'reviseRepf' => ['POST', '/repfs/{repf_id}/revise'],
        'cancelRepf' => ['POST', '/repfs/{repf_id}/cancel'],
    ] as $operation => [$method, $path]) {
        Route::match([$method], $path, RepfMutationController::class)
            ->name($operation)->middleware('stage-one.action:'.RepfWorkflow::ACTIONS[$operation]);
    }
    foreach ([
        'createRepfQuotation' => ['POST', '/repfs/{repf_id}/quotations'],
        'replaceRepfQuotation' => ['PUT', '/repfs/{repf_id}/quotations/{quotation_id}'],
        'deleteRepfQuotation' => ['DELETE', '/repfs/{repf_id}/quotations/{quotation_id}'],
        'recordSupplierSelection' => ['POST', '/repfs/{repf_id}/supplier-selection'],
    ] as $operation => [$method, $path]) {
        Route::match([$method], $path, [QuotationController::class, 'mutate'])
            ->name($operation)->middleware('stage-one.action:'.QuotationWorkflow::ACTIONS[$operation]);
    }
    foreach ([
        'createPurchaseOrder' => ['POST', '/purchase-orders'],
        'replacePurchaseOrder' => ['PUT', '/purchase-orders/{po_id}'],
        'submitPurchaseOrder' => ['POST', '/purchase-orders/{po_id}/submit'],
        'approvePurchaseOrder' => ['POST', '/purchase-orders/{po_id}/approve'],
        'returnPurchaseOrder' => ['POST', '/purchase-orders/{po_id}/return'],
        'rejectPurchaseOrder' => ['POST', '/purchase-orders/{po_id}/reject'],
        'recordPurchaseOrderAcknowledgment' => ['POST', '/purchase-orders/{po_id}/acknowledgment'],
        'proposePurchaseOrderAmendment' => ['POST', '/purchase-orders/{po_id}/amendments'],
        'approvePurchaseOrderAmendment' => ['POST', '/purchase-orders/{po_id}/amendments/{amendment_id}/approve'],
        'closeShortPurchaseOrder' => ['POST', '/purchase-orders/{po_id}/close-short'],
        'cancelPurchaseOrder' => ['POST', '/purchase-orders/{po_id}/cancel'],
    ] as $operation => [$method, $path]) {
        Route::match([$method], $path, [PurchaseOrderController::class, 'mutate'])
            ->name($operation)->middleware('stage-one.action:'.PurchaseOrderWorkflow::ACTIONS[$operation]);
    }
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads', 'stage-one.chapter')->group(function () {
    Route::get('/donations', [DonationController::class, 'index'])->middleware('stage-one.action:da.read');
    Route::get('/donations/{da_id}', [DonationController::class, 'show'])->middleware('stage-one.action:da.read');
    Route::get('/donations/{da_id}/history', [DonationController::class, 'history'])->middleware('stage-one.action:da.history_read,history.read');
    Route::get('/donations/{da_id}/versions/{version}', [DonationController::class, 'version'])->middleware('stage-one.action:da.history_read,history.read');
    Route::get('/donations/{da_id}/related', [DonationController::class, 'related'])->middleware('stage-one.action:da.read');
    Route::get('/donations/{da_id}/print', [DonationController::class, 'print'])->middleware('stage-one.action:da.read');
    Route::get('/donation-operations/by-key', [DonationOperationController::class, 'byKey'])->middleware('stage-one.action:da.read');
    Route::get('/donation-operations/{operation_id}', [DonationOperationController::class, 'show'])->middleware('stage-one.action:da.read');
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads,read_committed', 'stage-one.chapter')->group(function () {
    foreach ([
        'createDonation' => ['POST', '/donations'],
        'replaceDonation' => ['PUT', '/donations/{da_id}'],
        'submitDonation' => ['POST', '/donations/{da_id}/submit'],
        'acknowledgeDonation' => ['POST', '/donations/{da_id}/acknowledge'],
        'returnDonation' => ['POST', '/donations/{da_id}/return'],
        'declineDonation' => ['POST', '/donations/{da_id}/decline'],
        'reviseDonation' => ['POST', '/donations/{da_id}/revise'],
        'closeShortDonation' => ['POST', '/donations/{da_id}/close-short'],
        'cancelDonation' => ['POST', '/donations/{da_id}/cancel'],
        'resolveDonationRestriction' => ['POST', '/donations/{da_id}/restriction-resolutions'],
    ] as $operation => [$method, $path]) {
        Route::match([$method], $path, DonationMutationController::class)
            ->name($operation)->middleware('stage-one.action:'.DonationWorkflow::ACTIONS[$operation]);
    }
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads', 'stage-one.chapter')->group(function () {
    Route::get('/receiving-operations/by-key', [ReceivingOperationController::class, 'byKey'])->middleware('stage-one.action:receiving.read');
    Route::get('/receiving-operations/{operation_id}', [ReceivingOperationController::class, 'show'])->middleware('stage-one.action:receiving.read');

    Route::get('/receiving-reports', [ReceivingReportController::class, 'index'])->middleware('stage-one.action:receiving.read');
    Route::get('/receiving-reports/{rm_id}', [ReceivingReportController::class, 'show'])->middleware('stage-one.action:receiving.read');
    Route::get('/receiving-reports/{rm_id}/movements', [ReceivingReportController::class, 'movements'])->middleware('stage-one.action:receiving.read');
    Route::get('/receiving-reports/{rm_id}/discrepancies', [ReceivingReportController::class, 'discrepancies'])->middleware('stage-one.action:receiving.read');
    Route::get('/receiving-reports/{rm_id}/history', [ReceivingReportController::class, 'history'])->middleware('stage-one.action:receiving.read,history.read');
    Route::get('/receiving-reports/{rm_id}/versions/{version}', [ReceivingReportController::class, 'version'])->middleware('stage-one.action:receiving.read,history.read');
    Route::get('/receiving-reports/{rm_id}/related', [ReceivingReportController::class, 'related'])->middleware('stage-one.action:receiving.read');
    Route::get('/receiving-reports/{rm_id}/print', [ReceivingReportController::class, 'print'])->middleware('stage-one.action:receiving.read');

    Route::get('/receiving-discrepancies', [ReceivingDiscrepancyAndHoldController::class, 'indexDiscrepancies'])->middleware('stage-one.action:receiving.read');
    Route::get('/receiving-discrepancies/{discrepancy_id}', [ReceivingDiscrepancyAndHoldController::class, 'showDiscrepancy'])->middleware('stage-one.action:receiving.read');

    Route::get('/receiving-holds', [ReceivingDiscrepancyAndHoldController::class, 'indexHolds'])->middleware('stage-one.action:receiving.read');
    Route::get('/receiving-holds/{hold_id}', [ReceivingDiscrepancyAndHoldController::class, 'showHold'])->middleware('stage-one.action:receiving.read');
    Route::get('/receiving-holds/{hold_id}/history', [ReceivingDiscrepancyAndHoldController::class, 'holdHistory'])->middleware('stage-one.action:receiving.read,history.read');
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads,read_committed', 'stage-one.chapter')->group(function () {
    foreach ([
        'createReceivingReport' => ['POST', '/receiving-reports'],
        'replaceReceivingReport' => ['PUT', '/receiving-reports/{rm_id}'],
        'inspectReceivingReport' => ['POST', '/receiving-reports/{rm_id}/inspection'],
        'matchReceivingReportEvidence' => ['POST', '/receiving-reports/{rm_id}/evidence-match'],
        'postReceivingReport' => ['POST', '/receiving-reports/{rm_id}/post'],
        'cancelReceivingReport' => ['POST', '/receiving-reports/{rm_id}/cancel'],
    ] as $operation => [$method, $path]) {
        Route::match([$method], $path, [ReceivingReportController::class, 'mutate'])
            ->name($operation)->middleware('stage-one.action:'.ReceivingReportWorkflow::ACTIONS[$operation]);
    }
    foreach ([
        'notifySupplierOfReceivingDiscrepancy' => ['POST', '/receiving-discrepancies/{discrepancy_id}/notify-supplier'],
        'resolveReceivingDiscrepancy' => ['POST', '/receiving-discrepancies/{discrepancy_id}/resolutions'],
    ] as $operation => [$method, $path]) {
        Route::match([$method], $path, [ReceivingDiscrepancyAndHoldController::class, 'mutateDiscrepancy'])
            ->name($operation)->middleware('stage-one.action:'.ReceivingExceptionWorkflow::DISCREPANCY_ACTIONS[$operation]);
    }
    foreach ([
        'createReceivingHold' => ['POST', '/receiving-holds'],
        'linkReceivingHoldSource' => ['POST', '/receiving-holds/{hold_id}/link-source'],
        'rejectReturnReceivingHold' => ['POST', '/receiving-holds/{hold_id}/reject-return'],
    ] as $operation => [$method, $path]) {
        Route::match([$method], $path, [ReceivingDiscrepancyAndHoldController::class, 'mutateHold'])
            ->name($operation)->middleware('stage-one.action:'.ReceivingExceptionWorkflow::HOLD_ACTIONS[$operation]);
    }
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads', 'stage-one.chapter')->group(function () {
    Route::get('/alerts', OfficerAlertController::class)->middleware('stage-one.action:alerts.read');
    foreach (['inventory', 'procurement', 'control'] as $kind) {
        Route::get("/reports/{$kind}", [Stage2ReportController::class, 'show'])
            ->defaults('report_kind', $kind)->defaults('print', false)->middleware("stage-one.action:reports.{$kind}.read");
        Route::get("/reports/{$kind}/print", [Stage2ReportController::class, 'show'])
            ->defaults('report_kind', $kind)->defaults('print', true)->middleware("stage-one.action:reports.{$kind}.read");
    }
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority', 'stage-one.chapter')->group(function () {
    // Catalogue Operations (static paths before dynamic {operation_id})
    Route::get('/catalogue/operations/by-key', [CatalogueController::class, 'findOperationByKey'])->middleware('stage-one.action:catalogue.maintain');
    Route::get('/catalogue/operations/{operation_id}', [CatalogueController::class, 'readOperation'])->middleware('stage-one.action:catalogue.maintain');

    // Catalogue Read
    Route::get('/catalogue/items', [CatalogueController::class, 'listItems'])->middleware('stage-one.action:catalogue.read');
    Route::get('/catalogue/items/{resource_id}', [CatalogueController::class, 'readItem'])->middleware('stage-one.action:catalogue.read');
    Route::get('/catalogue/items/{resource_id}/history', [CatalogueController::class, 'listItemHistory'])->middleware('stage-one.action:history.read,catalogue.read');
    Route::get('/catalogue/items/{resource_id}/versions/{material_version}', [CatalogueController::class, 'readItemVersion'])->middleware('stage-one.action:history.read,catalogue.read');

    Route::get('/catalogue/variants', [CatalogueController::class, 'listVariants'])->middleware('stage-one.action:catalogue.read');
    Route::get('/catalogue/variants/{resource_id}', [CatalogueController::class, 'readVariant'])->middleware('stage-one.action:catalogue.read');
    Route::get('/catalogue/variants/{resource_id}/history', [CatalogueController::class, 'listVariantHistory'])->middleware('stage-one.action:history.read,catalogue.read');
    Route::get('/catalogue/variants/{resource_id}/versions/{material_version}', [CatalogueController::class, 'readVariantVersion'])->middleware('stage-one.action:history.read,catalogue.read');

    Route::get('/catalogue/units', [CatalogueController::class, 'listUnits'])->middleware('stage-one.action:catalogue.read');
    Route::get('/catalogue/units/{resource_id}', [CatalogueController::class, 'readUnit'])->middleware('stage-one.action:catalogue.read');
    Route::get('/catalogue/units/{resource_id}/history', [CatalogueController::class, 'listUnitHistory'])->middleware('stage-one.action:history.read,catalogue.read');
    Route::get('/catalogue/units/{resource_id}/versions/{material_version}', [CatalogueController::class, 'readUnitVersion'])->middleware('stage-one.action:history.read,catalogue.read');

    Route::get('/catalogue/locations', [CatalogueController::class, 'listLocations'])->middleware('stage-one.action:catalogue.read');
    Route::get('/catalogue/locations/{resource_id}', [CatalogueController::class, 'readLocation'])->middleware('stage-one.action:catalogue.read');
    Route::get('/catalogue/locations/{resource_id}/history', [CatalogueController::class, 'listLocationHistory'])->middleware('stage-one.action:history.read,catalogue.read');
    Route::get('/catalogue/locations/{resource_id}/versions/{material_version}', [CatalogueController::class, 'readLocationVersion'])->middleware('stage-one.action:history.read,catalogue.read');

    // Catalogue writes
    Route::post('/catalogue/items', [CatalogueController::class, 'createItem'])->middleware('stage-one.action:catalogue.maintain', 'idempotent');
    Route::put('/catalogue/items/{resource_id}', [CatalogueController::class, 'replaceItem'])->middleware('stage-one.action:catalogue.maintain', 'idempotent');

    Route::post('/catalogue/variants', [CatalogueController::class, 'createVariant'])->middleware('stage-one.action:catalogue.maintain', 'idempotent');
    Route::put('/catalogue/variants/{resource_id}', [CatalogueController::class, 'replaceVariant'])->middleware('stage-one.action:catalogue.maintain', 'idempotent');

    Route::post('/catalogue/units', [CatalogueController::class, 'createUnit'])->middleware('stage-one.action:catalogue.maintain', 'idempotent');
    Route::put('/catalogue/units/{resource_id}', [CatalogueController::class, 'replaceUnit'])->middleware('stage-one.action:catalogue.maintain', 'idempotent');

    Route::post('/catalogue/locations', [CatalogueController::class, 'createLocation'])->middleware('stage-one.action:catalogue.maintain', 'idempotent');
    Route::put('/catalogue/locations/{resource_id}', [CatalogueController::class, 'replaceLocation'])->middleware('stage-one.action:catalogue.maintain', 'idempotent');

    // ================= STOCK QUERIES =================
    Route::get('/stock', [StockQueryController::class, 'listStockSummaries'])->middleware('stage-one.action:stock.read');
    Route::get('/stock/variants/{variant_id}', [StockQueryController::class, 'readVariantStock'])->middleware('stage-one.action:stock.read');
    Route::get('/stock/lots', [StockQueryController::class, 'listStockLots'])->middleware('stage-one.action:stock.read');
    Route::get('/stock/lots/{stock_lot_id}', [StockQueryController::class, 'readStockLot'])->middleware('stage-one.action:stock.read');
    Route::get('/allocation-queue', [Stage2InventoryQueryController::class, 'listAllocationQueue'])->middleware('stage-one.action:allocation_queue.read');
    Route::get('/stock/lots/{stock_lot_id}/eligibility', [StockQueryController::class, 'readStockEligibility'])->middleware('stage-one.action:stock.read');
    Route::get('/stock/lots/{stock_lot_id}/history', [StockQueryController::class, 'listStockLotHistory'])->middleware('stage-one.action:history.read,stock.read');

    // ================= OPENING INVENTORY (IPC & OPENING RM) =================
    Route::get('/opening-actions/by-key', [OpeningInventoryController::class, 'findOpeningActionByKey'])->middleware('stage-one.action:opening.result.read');
    Route::get('/opening-actions/{operation_id}', [OpeningInventoryController::class, 'readOpeningAction'])->middleware('stage-one.action:opening.result.read');
    Route::get('/opening-baseline', [OpeningInventoryController::class, 'readChapterOpeningBaseline'])->middleware('stage-one.action:stock.read');
    Route::get('/opening-setup', [OpeningInventoryController::class, 'readChapterOpeningSetup'])->middleware('stage-one.action:ipc.read');

    // IPC
    Route::get('/ipcs', [OpeningInventoryController::class, 'listIpcs'])->middleware('stage-one.action:ipc.read');
    Route::post('/ipcs', [OpeningInventoryController::class, 'createIpc'])->middleware('stage-one.action:ipc.draft');
    Route::get('/ipcs/{ipc_id}', [OpeningInventoryController::class, 'readIpc'])->middleware('stage-one.action:ipc.read');
    Route::put('/ipcs/{ipc_id}', [OpeningInventoryController::class, 'replaceIpc'])->middleware('stage-one.action:ipc.draft');
    Route::put('/ipcs/{ipc_id}/my-count', [OpeningInventoryController::class, 'saveMyIpcCount'])->middleware('stage-one.action:ipc.count');
    Route::post('/ipcs/{ipc_id}/submit', [OpeningInventoryController::class, 'submitIpc'])->middleware('stage-one.action:ipc.draft');
    Route::post('/ipcs/{ipc_id}/authorizations', [OpeningInventoryController::class, 'authorizeIpc'])->middleware('stage-one.action:ipc.authorize');
    Route::get('/ipcs/{ipc_id}/history', [OpeningInventoryController::class, 'listIpcHistory'])->middleware('stage-one.action:ipc.read,history.read');
    Route::get('/ipcs/{ipc_id}/versions/{revision}', [OpeningInventoryController::class, 'readIpcRevision'])->middleware('stage-one.action:ipc.read,history.read');
    Route::get('/ipcs/{ipc_id}/related', [OpeningInventoryController::class, 'readIpcRelated'])->middleware('stage-one.action:ipc.read,history.read');
    Route::get('/ipcs/{ipc_id}/print', [OpeningInventoryController::class, 'printIpc'])->middleware('stage-one.action:ipc.read');

    // Opening RM
    Route::get('/opening-rms', [OpeningInventoryController::class, 'listOpeningRms'])->middleware('stage-one.action:opening_rm.read');
    Route::post('/opening-rms', [OpeningInventoryController::class, 'createOpeningRm'])->middleware('stage-one.action:opening_rm.prepare');
    Route::get('/opening-rms/{rm_id}', [OpeningInventoryController::class, 'readOpeningRm'])->middleware('stage-one.action:opening_rm.read');
    Route::put('/opening-rms/{rm_id}', [OpeningInventoryController::class, 'replaceOpeningRm'])->middleware('stage-one.action:opening_rm.prepare');
    Route::post('/opening-rms/{rm_id}/inspection', [OpeningInventoryController::class, 'inspectOpeningRm'])->middleware('stage-one.action:opening_rm.prepare');
    Route::post('/opening-rms/{rm_id}/evidence-match', [OpeningInventoryController::class, 'matchOpeningRmEvidence'])->middleware('stage-one.action:opening_rm.prepare,evidence.read');
    Route::post('/opening-rms/{rm_id}/post', [OpeningInventoryController::class, 'postOpeningRm'])->middleware('stage-one.action:opening_rm.post');
    Route::get('/opening-rms/{rm_id}/movements', [OpeningInventoryController::class, 'listOpeningRmMovements'])->middleware('stage-one.action:stock.read,history.read');
    Route::get('/opening-rms/{rm_id}/findings', [OpeningInventoryController::class, 'listOpeningRmFindings'])->middleware('stage-one.action:stock.read,history.read');
    Route::get('/opening-rms/{rm_id}/history', [OpeningInventoryController::class, 'listOpeningRmHistory'])->middleware('stage-one.action:opening_rm.read,history.read');
    Route::get('/opening-rms/{rm_id}/versions/{revision}', [OpeningInventoryController::class, 'readOpeningRmRevision'])->middleware('stage-one.action:opening_rm.read,history.read');
    Route::get('/opening-rms/{rm_id}/related', [OpeningInventoryController::class, 'readOpeningRmRelated'])->middleware('stage-one.action:opening_rm.read,history.read');
    Route::get('/opening-rms/{rm_id}/print', [OpeningInventoryController::class, 'printOpeningRm'])->middleware('stage-one.action:opening_rm.read');

    // ================= INTERNAL RFS (TICKET 06 - 14 endpoints) =================
    // Static operation-results routes BEFORE dynamic {rf_id}
    Route::get('/internal-rfs/operation-results', [InternalRfController::class, 'findInternalRfOperationResult'])->middleware('stage-one.action:rf.read');
    Route::get('/internal-rfs/operation-results/{operation_id}', [InternalRfController::class, 'readInternalRfOperationResult'])->middleware('stage-one.action:rf.read');
    Route::get('/internal-rfs', [InternalRfController::class, 'listInternalRfs'])->middleware('stage-one.action:rf.read');
    Route::get('/internal-rfs/{rf_id}', [InternalRfController::class, 'readInternalRf'])->middleware('stage-one.action:rf.read');
    Route::get('/internal-rfs/{rf_id}/history', [InternalRfController::class, 'listInternalRfHistory'])->middleware('stage-one.action:rf.read,history.read');
    Route::get('/internal-rfs/{rf_id}/versions/{version}', [InternalRfController::class, 'readInternalRfVersion'])->middleware('stage-one.action:rf.read,history.read');
    Route::get('/internal-rfs/{rf_id}/related-records', [InternalRfController::class, 'listInternalRfRelatedRecords'])->middleware('stage-one.action:rf.read,history.read');

    Route::post('/internal-rfs', [InternalRfController::class, 'createInternalRf'])->middleware('stage-one.action:rf.draft', 'idempotent');
    Route::put('/internal-rfs/{rf_id}', [InternalRfController::class, 'replaceInternalRfDraft'])->middleware('stage-one.action:rf.draft', 'idempotent');
    Route::post('/internal-rfs/{rf_id}/submit', [InternalRfController::class, 'submitInternalRf'])->middleware('stage-one.action:rf.submit', 'idempotent');
    Route::post('/internal-rfs/{rf_id}/revise', [InternalRfController::class, 'reviseInternalRf'])->middleware('stage-one.action:rf.draft', 'idempotent');

    Route::post('/internal-rfs/{rf_id}/approve', [InternalRfController::class, 'approveInternalRf'])->middleware('stage-one.action:rf.approve', 'idempotent');
    Route::post('/internal-rfs/{rf_id}/return', [InternalRfController::class, 'returnInternalRf'])->middleware('stage-one.action:rf.approve', 'idempotent');

    // ================= RESERVATIONS & STOCK HOLDS (TICKET 07 - 17 endpoints) =================
    // Static reservation-operations/by-key BEFORE {operation_id}
    Route::get('/reservation-operations/by-key', [ReservationAndHoldController::class, 'findReservationOperation'])->middleware('stage-one.action:stock.read');
    Route::get('/reservation-operations/{operation_id}', [ReservationAndHoldController::class, 'readReservationOperation'])->middleware('stage-one.action:stock.read');
    Route::get('/internal-rfs/{rf_id}/reservation-preparations/{preparation_id}', [ReservationAndHoldController::class, 'readRfReservationPreparation'])->middleware('stage-one.action:rf.reserve,rf.read,stock.read');
    Route::get('/internal-rfs/{rf_id}/reservations', [ReservationAndHoldController::class, 'listRfReservations'])->middleware('stage-one.action:rf.read,stock.read');
    Route::get('/internal-rfs/{rf_id}/reservations/{reservation_id}', [ReservationAndHoldController::class, 'readRfReservation'])->middleware('stage-one.action:rf.read,stock.read');
    Route::get('/internal-rfs/{rf_id}/reservations/{reservation_id}/history', [ReservationAndHoldController::class, 'listRfReservationHistory'])->middleware('stage-one.action:history.read,rf.read,stock.read');
    Route::get('/internal-rfs/{rf_id}/allocation-review', [ReservationAndHoldController::class, 'readRfAllocationReview'])->middleware('stage-one.action:rf.read,stock.read');
    Route::get('/stock-holds', [ReservationAndHoldController::class, 'listStockHolds'])->middleware('stage-one.action:stock.read');
    Route::get('/stock-holds/{hold_id}', [ReservationAndHoldController::class, 'readStockHold'])->middleware('stage-one.action:stock.read');
    Route::get('/stock-holds/{hold_id}/history', [ReservationAndHoldController::class, 'listStockHoldHistory'])->middleware('stage-one.action:history.read,stock.read');

    Route::post('/internal-rfs/{rf_id}/reservation-preparations', [ReservationAndHoldController::class, 'prepareRfReservation'])->middleware('stage-one.action:rf.reserve,rf.read,stock.read', 'idempotent');
    Route::post('/internal-rfs/{rf_id}/reservation-preparations/{preparation_id}/commit', [ReservationAndHoldController::class, 'commitRfReservation'])->middleware('stage-one.action:rf.reserve,rf.read,stock.read', 'idempotent');
    Route::post('/internal-rfs/{rf_id}/reservations/{reservation_id}/release', [ReservationAndHoldController::class, 'releaseRfReservation'])->middleware('stage-one.action:rf.reserve,rf.read,stock.read', 'idempotent');
    Route::post('/internal-rfs/{rf_id}/reservations/{reservation_id}/reallocate', [ReservationAndHoldController::class, 'reallocateRfReservation'])->middleware('stage-one.action:rf.reallocate,rf.read,stock.read', 'idempotent');
    Route::post('/stock-holds', [ReservationAndHoldController::class, 'placeStockHold'])->middleware('stage-one.action:hold.place,stock.read', 'idempotent');
    Route::put('/stock-holds/{hold_id}/clearance-proposal', [ReservationAndHoldController::class, 'proposeStockHoldClearance'])->middleware('stage-one.action:hold.clear,stock.read', 'idempotent');
    Route::post('/stock-holds/{hold_id}/clear', [ReservationAndHoldController::class, 'clearStockHold'])->middleware('stage-one.action:hold.clear,evidence.read,stock.read', 'idempotent');

    // ================= ACTUAL ISSUES (TICKET 08 - 14 endpoints) =================
    // Static actual-issue-operations/by-key BEFORE {operation_id}
    Route::get('/actual-issue-operations/by-key', [ActualIssueController::class, 'operationsByKey'])->middleware('stage-one.action:issue.prepare,rf.read,stock.read,evidence.read');
    Route::get('/actual-issue-operations/{operation_id}', [ActualIssueController::class, 'operationsById'])->middleware('stage-one.action:issue.prepare,rf.read,stock.read,evidence.read');
    Route::get('/internal-rfs/{rf_id}/actual-issues', [ActualIssueController::class, 'index'])->middleware('stage-one.action:issue.prepare,rf.read,stock.read,evidence.read');
    Route::get('/actual-issues/{issue_id}', [ActualIssueController::class, 'show'])->middleware('stage-one.action:issue.prepare,rf.read,stock.read,evidence.read');
    Route::get('/actual-issues/{issue_id}/print', [ActualIssueController::class, 'print'])->middleware('stage-one.action:issue.prepare,rf.read,stock.read,evidence.read');
    Route::get('/actual-issues/{issue_id}/history', [ActualIssueController::class, 'history'])->middleware('stage-one.action:history.read,rf.read,stock.read,issue.prepare,evidence.read');
    Route::get('/actual-issues/{issue_id}/movements', [ActualIssueController::class, 'movements'])->middleware('stage-one.action:stock.read,rf.read,issue.prepare,evidence.read');
    Route::get('/actual-issues/{issue_id}/related', [ActualIssueController::class, 'related'])->middleware('stage-one.action:issue.prepare,rf.read,stock.read,evidence.read');
    Route::get('/actual-issues/{issue_id}/reconciliation', [ActualIssueController::class, 'showReconciliation'])->middleware('stage-one.action:issue.post,rf.read,stock.read,evidence.read');

    Route::post('/internal-rfs/{rf_id}/actual-issues', [ActualIssueController::class, 'prepare'])->middleware('stage-one.action:issue.prepare,rf.read,stock.read,evidence.read', 'idempotent');
    Route::put('/actual-issues/{issue_id}', [ActualIssueController::class, 'revise'])->middleware('stage-one.action:issue.prepare,rf.read,stock.read,evidence.read', 'idempotent');
    Route::post('/actual-issues/{issue_id}/acknowledgments', [ActualIssueController::class, 'matchAcknowledgment'])->middleware('stage-one.action:issue.prepare,rf.read,stock.read,evidence.read,issue.post', 'idempotent');
    Route::post('/actual-issues/{issue_id}/post', [ActualIssueController::class, 'post'])->middleware('stage-one.action:issue.post,rf.read,stock.read,evidence.read', 'idempotent');
    Route::post('/actual-issues/{issue_id}/reconciliations', [ActualIssueController::class, 'reconciliations'])->middleware('stage-one.action:issue.post,rf.read,stock.read,evidence.read', 'idempotent');

});

// ================= STAGE 3 SALES ORDERS, BUYERS & OPERATIONS =================
Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads', 'stage-one.chapter')->group(function () {
    Route::get('/buyers', [BuyerController::class, 'index'])->middleware('stage-one.action:buyers.read');
    Route::get('/buyers/{buyer_id}', [BuyerController::class, 'show'])->middleware('stage-one.action:buyers.read');

    Route::get('/sales-operations/by-key', [SalesOperationController::class, 'byKey'])->middleware('stage-one.action:sales_operations.read');
    Route::get('/sales-operations/{operation_id}', [SalesOperationController::class, 'show'])->middleware('stage-one.action:sales_operations.read');

    Route::get('/sales-orders', [SalesOrderController::class, 'index'])->middleware('stage-one.action:sales_orders.read');
    Route::get('/sales-orders/{so_id}', [SalesOrderController::class, 'show'])->middleware('stage-one.action:sales_orders.read');
    Route::get('/sales-orders/{so_id}/communications', [SalesOrderController::class, 'listCommunications'])->middleware('stage-one.action:sales_orders.read');
    Route::get('/sales-orders/{so_id}/history', [SalesOrderController::class, 'history'])->middleware('stage-one.action:sales_orders.read');
    Route::get('/sales-orders/{so_id}/versions/{version}', [SalesOrderController::class, 'version'])->middleware('stage-one.action:sales_orders.read');
    Route::get('/sales-orders/{so_id}/related', [SalesOrderController::class, 'related'])->middleware('stage-one.action:sales_orders.read');
    Route::get('/sales-orders/{so_id}/print', [SalesOrderController::class, 'print'])->middleware('stage-one.action:sales_orders.read');
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads,read_committed', 'stage-one.chapter')->group(function () {
    Route::post('/buyers', [BuyerController::class, 'store'])->name('createBuyer')->middleware('stage-one.action:buyers.manage');
    Route::put('/buyers/{buyer_id}', [BuyerController::class, 'update'])->name('replaceBuyer')->middleware('stage-one.action:buyers.manage');

    Route::post('/sales-orders', [SalesOrderController::class, 'store'])->name('createSalesOrder')->middleware('stage-one.action:sales_orders.manage');
    Route::put('/sales-orders/{so_id}', [SalesOrderController::class, 'update'])->name('replaceSalesOrder')->middleware('stage-one.action:sales_orders.manage');
    Route::post('/sales-orders/{so_id}/submit', [SalesOrderController::class, 'submit'])->name('submitSalesOrder')->middleware('stage-one.action:sales_orders.manage');
    Route::post('/sales-orders/{so_id}/review', [SalesOrderController::class, 'review'])->name('reviewSalesOrder')->middleware('stage-one.action:sales_orders.review');
    Route::post('/sales-orders/{so_id}/revise', [SalesOrderController::class, 'revise'])->name('reviseSalesOrder')->middleware('stage-one.action:sales_orders.manage');
    Route::post('/sales-orders/{so_id}/reservations', [SalesOrderController::class, 'reserve'])->name('reserveSalesOrderStock')->middleware('stage-one.action:sales_orders.reserve');
    Route::post('/sales-orders/{so_id}/acceptance', [SalesOrderController::class, 'acceptance'])->name('recordSalesOrderAcceptance')->middleware('stage-one.action:sales_orders.manage');
    Route::post('/sales-orders/{so_id}/communications', [SalesOrderController::class, 'storeCommunication'])->name('recordSalesOrderCommunication')->middleware('stage-one.action:sales_orders.manage');
    Route::post('/sales-orders/{so_id}/cancel', [SalesOrderController::class, 'cancel'])->name('cancelSalesOrder')->middleware('stage-one.action:sales_orders.cancel');
});

// ================= STAGE 3A EFREN SI, VERIFIED PAYMENT/OR & BACKORDER COST GATE =================
Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads', 'stage-one.chapter')->group(function () {
    Route::get('/candidates/payment-accounts', [PaymentAccountCandidateController::class, 'index'])->middleware('stage-one.action:payment_accounts.read');

    Route::get('/sales-invoices', [SalesInvoiceController::class, 'index'])->middleware('stage-one.action:sales_invoices.read');
    Route::get('/sales-invoices/{si_id}', [SalesInvoiceController::class, 'show'])->middleware('stage-one.action:sales_invoices.read');
    Route::get('/sales-invoices/{si_id}/history', [SalesInvoiceController::class, 'history'])->middleware('stage-one.action:sales_invoices.read');
    Route::get('/sales-invoices/{si_id}/related', [SalesInvoiceController::class, 'related'])->middleware('stage-one.action:sales_invoices.read');
    Route::get('/sales-invoices/{si_id}/print', [SalesInvoiceController::class, 'print'])->middleware('stage-one.action:sales_invoices.read');

    Route::get('/payments', [PaymentController::class, 'index'])->middleware('stage-one.action:payments.read');
    Route::get('/payments/{payment_id}', [PaymentController::class, 'show'])->middleware('stage-one.action:payments.read');
    Route::get('/payments/{payment_id}/history', [PaymentController::class, 'history'])->middleware('stage-one.action:payments.read');
    Route::get('/payments/{payment_id}/related', [PaymentController::class, 'related'])->middleware('stage-one.action:payments.read');
    Route::get('/payments/{payment_id}/print', [PaymentController::class, 'print'])->middleware('stage-one.action:payments.read');
    Route::get('/sales-orders/{so_id}/financial-summary', [PaymentController::class, 'financialSummary'])->middleware('stage-one.action:payments.read');

    Route::get('/finance-operations/by-key', [FinanceOperationController::class, 'byKey'])->middleware('stage-one.action:finance_operations.read');
    Route::get('/finance-operations/{operation_id}', [FinanceOperationController::class, 'show'])->middleware('stage-one.action:finance_operations.read');

    Route::get('/sales-orders/{so_id}/customer-releases', [CustomerReleaseController::class, 'index'])->middleware('stage-one.action:customer_releases.read');
    Route::get('/customer-release-operations/by-key', [CustomerReleaseOperationController::class, 'byKey'])->middleware('stage-one.action:customer_release_operations.read');
    Route::get('/customer-release-operations/{operation_id}', [CustomerReleaseOperationController::class, 'show'])->middleware('stage-one.action:customer_release_operations.read');
    Route::get('/customer-releases/{release_id}', [CustomerReleaseController::class, 'show'])->middleware('stage-one.action:customer_releases.read');
    Route::get('/customer-releases/{release_id}/reconciliation', [CustomerReleaseController::class, 'reconciliation'])->middleware('stage-one.action:customer_releases.read');
    Route::get('/customer-releases/{release_id}/history', [CustomerReleaseController::class, 'history'])->middleware('stage-one.action:customer_releases.read');
    Route::get('/customer-releases/{release_id}/movements', [CustomerReleaseController::class, 'movements'])->middleware('stage-one.action:customer_releases.read');
    Route::get('/customer-releases/{release_id}/related', [CustomerReleaseController::class, 'related'])->middleware('stage-one.action:customer_releases.read');
    Route::get('/customer-releases/{release_id}/print', [CustomerReleaseController::class, 'print'])->middleware('stage-one.action:customer_releases.read');

    Route::get('/booth-operations/by-key', [BoothOperationController::class, 'byKey'])->middleware('stage-one.action:booth_operations.read');
    Route::get('/booth-operations/{operation_id}', [BoothOperationController::class, 'show'])->middleware('stage-one.action:booth_operations.read');
    Route::get('/adj-operations/by-key', [AdjOperationController::class, 'byKey'])->middleware('stage-one.action:adj_operations.read');
    Route::get('/adj-operations/{operation_id}', [AdjOperationController::class, 'show'])->middleware('stage-one.action:adj_operations.read');
    Route::get('/candidates/booths', [BoothController::class, 'candidates'])->middleware('stage-one.action:booths.read');
    Route::get('/booths', [BoothController::class, 'index'])->middleware('stage-one.action:booths.read');
    Route::get('/booths/{booth_id}', [BoothController::class, 'show'])->middleware('stage-one.action:booths.read');
    Route::get('/booths/{booth_id}/history', [BoothController::class, 'history'])->middleware('stage-one.action:booths.read');
    Route::get('/booths/{booth_id}/related', [BoothController::class, 'related'])->middleware('stage-one.action:booths.read');
    Route::get('/booths/{booth_id}/print', [BoothController::class, 'print'])->middleware('stage-one.action:booths.read');
    Route::get('/booths/{booth_id}/float-movements', [BoothController::class, 'listFloatMovements'])->middleware('stage-one.action:booth_remittances.read');
    Route::get('/booths/{booth_id}/checkouts', [BoothCheckoutController::class, 'index'])->middleware('stage-one.action:booth_checkouts.read');
    Route::get('/booths/{booth_id}/checkouts/{checkout_id}', [BoothCheckoutController::class, 'show'])->middleware('stage-one.action:booth_checkouts.read');
    Route::get('/booths/{booth_id}/checkouts/{checkout_id}/print', [BoothCheckoutController::class, 'print'])->middleware('stage-one.action:booth_checkouts.read');
    Route::get('/booths/{booth_id}/sales', [BoothSaleController::class, 'index'])->middleware('stage-one.action:booth_sales.read');
    Route::get('/booths/{booth_id}/sales/{sale_id}', [BoothSaleController::class, 'show'])->middleware('stage-one.action:booth_sales.read');
    Route::get('/booths/{booth_id}/sales/{sale_id}/print', [BoothSaleController::class, 'print'])->middleware('stage-one.action:booth_sales.read');
    Route::get('/booths/{booth_id}/manual-or-books', [BoothSaleController::class, 'listManualOrBooks'])->middleware('stage-one.action:booth_manual_or.read');
    Route::get('/booths/{booth_id}/counts', [BoothCountController::class, 'index'])->middleware('stage-one.action:booth_counts.read');
    Route::get('/booths/{booth_id}/returns', [BoothReturnController::class, 'index'])->middleware('stage-one.action:booth_returns.read');
    Route::get('/booths/{booth_id}/returns/{return_id}/print', [BoothReturnController::class, 'print'])->middleware('stage-one.action:booth_returns.read');
    Route::get('/booths/{booth_id}/remittances', [BoothCloseoutController::class, 'listRemittances'])->middleware('stage-one.action:booth_remittances.read');
    Route::get('/supplier-followups', [SupplierFollowupController::class, 'index'])->middleware('stage-one.action:supplier_followups.read');
    Route::get('/supplier-followups/{followup_id}', [SupplierFollowupController::class, 'show'])->middleware('stage-one.action:supplier_followups.read');
    Route::get('/supplier-followups/{followup_id}/history', [SupplierFollowupController::class, 'history'])->middleware('stage-one.action:supplier_followups.read');
    Route::get('/adjs', [AdjController::class, 'index'])->middleware('stage-one.action:adjs.read');
    Route::get('/adjs/{adj_id}', [AdjController::class, 'show'])->middleware('stage-one.action:adjs.read');
    Route::get('/adjs/{adj_id}/history', [AdjController::class, 'history'])->middleware('stage-one.action:adjs.read');
    Route::get('/adjs/{adj_id}/versions/{version}', [AdjController::class, 'showVersion'])->middleware('stage-one.action:adjs.read');
    Route::get('/adjs/{adj_id}/related', [AdjController::class, 'related'])->middleware('stage-one.action:adjs.read');
    Route::get('/adjs/{adj_id}/print', [AdjController::class, 'print'])->middleware('stage-one.action:adjs.read');
    Route::get('/candidates/claim-sources', [AdjController::class, 'claimSourceCandidates'])->middleware('stage-one.action:adjs.read');
    Route::get('/candidates/financial-obligations', [FinancialResolutionController::class, 'obligationCandidates'])->middleware('stage-one.action:financial_resolutions.read');
    Route::get('/financial-resolutions', [FinancialResolutionController::class, 'index'])->middleware('stage-one.action:financial_resolutions.read');
    Route::get('/financial-resolutions/{resolution_id}', [FinancialResolutionController::class, 'show'])->middleware('stage-one.action:financial_resolutions.read');
    Route::get('/financial-resolutions/{resolution_id}/history', [FinancialResolutionController::class, 'history'])->middleware('stage-one.action:financial_resolutions.read');
    Route::get('/financial-resolutions/{resolution_id}/related', [FinancialResolutionController::class, 'related'])->middleware('stage-one.action:financial_resolutions.read');
    Route::get('/financial-resolutions/{resolution_id}/print', [FinancialResolutionController::class, 'print'])->middleware('stage-one.action:financial_resolutions.read');
});

// The report uses one MySQL repeatable-read snapshot for its cohort and all linked records.
Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads,repeatable_read', 'stage-one.chapter')->group(function () {
    Route::get('/reports/finance', [FinanceReportController::class, 'show'])->middleware('stage-one.action:reports.finance.read');
    Route::get('/reports/finance/print', [FinanceReportController::class, 'print'])->middleware('stage-one.action:reports.finance.read');
    Route::get('/reports/booths', [BoothReportController::class, 'show'])->middleware('stage-one.action:reports.booths.read');
    Route::get('/reports/booths/print', [BoothReportController::class, 'print'])->middleware('stage-one.action:reports.booths.read');
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads,read_committed', 'stage-one.chapter')->group(function () {
    Route::post('/sales-orders/{so_id}/sales-invoices', [SalesInvoiceController::class, 'store'])->name('issueSalesInvoice')->middleware('stage-one.action:sales_invoices.manage');
    Route::post('/sales-invoices/{si_id}/adjustments', [SalesInvoiceController::class, 'adjust'])->name('recordSalesInvoiceAdjustment')->middleware('stage-one.action:sales_invoices.adjust');

    Route::post('/payments', [PaymentController::class, 'store'])->name('recordPaymentSubmission')->middleware('stage-one.action:payments.submit');
    Route::post('/payments/{payment_id}/verify', [PaymentController::class, 'verify'])->name('verifyPaymentAndIssueOr')->middleware('stage-one.action:payments.verify');
    Route::post('/payments/{payment_id}/reject', [PaymentController::class, 'reject'])->name('rejectPaymentSubmission')->middleware('stage-one.action:payments.verify');
    Route::post('/payments/{payment_id}/allocations', [PaymentController::class, 'allocate'])->name('allocatePaymentCredit')->middleware('stage-one.action:payments.allocate');

    Route::post('/sales-orders/{so_id}/backorder-cost-approvals', [BackorderCostController::class, 'approve'])->name('approveBackorderProcurementCost')->middleware('stage-one.action:sales_orders.approve_backorder_cost');
    Route::post('/sales-orders/{so_id}/backorder-cost-reviews', [BackorderCostController::class, 'resolve'])->name('resolveBackorderCostExceedance')->middleware('stage-one.action:sales_orders.resolve_backorder_cost');
});

Route::prefix('v1/chapters/{chapter_id}')->middleware('browser.authority:reads,read_committed,3', 'stage-one.chapter')->group(function () {
    Route::post('/sales-orders/{so_id}/customer-releases', [CustomerReleaseController::class, 'prepare'])->name('prepareCustomerRelease')->middleware('stage-one.action:customer_releases.prepare');
    Route::put('/customer-releases/{release_id}', [CustomerReleaseController::class, 'revise'])->name('reviseCustomerRelease')->middleware('stage-one.action:customer_releases.prepare');
    Route::post('/customer-releases/{release_id}/cancel', [CustomerReleaseController::class, 'cancel'])->name('cancelCustomerRelease')->middleware('stage-one.action:customer_releases.prepare');
    Route::post('/customer-releases/{release_id}/acknowledgments', [CustomerReleaseController::class, 'acknowledge'])->name('matchCustomerReleaseAcknowledgment')->middleware('stage-one.action:customer_releases.acknowledge');
    Route::post('/customer-releases/{release_id}/post', [CustomerReleaseController::class, 'post'])->name('postCustomerRelease')->middleware('stage-one.action:customer_releases.post');
    Route::post('/customer-releases/{release_id}/reconciliations', [CustomerReleaseController::class, 'recordReconciliation'])->name('recordCustomerReleaseReconciliation')->middleware('stage-one.action:customer_releases.reconcile');

    Route::post('/booths', [BoothController::class, 'store'])->name('createBooth')->middleware('stage-one.action:booths.manage');
    Route::put('/booths/{booth_id}', [BoothController::class, 'update'])->name('replaceBooth')->middleware('stage-one.action:booths.manage');
    Route::post('/booths/{booth_id}/submit', [BoothController::class, 'submit'])->name('submitBooth')->middleware('stage-one.action:booths.manage');
    Route::post('/booths/{booth_id}/approve-operational', [BoothController::class, 'approveOperational'])->name('approveBoothOperational')->middleware('stage-one.action:booths.approve_operational');
    Route::post('/booths/{booth_id}/approve-financial', [BoothController::class, 'approveFinancial'])->name('approveBoothFinancial')->middleware('stage-one.action:booths.approve_financial');
    Route::post('/booths/{booth_id}/return', [BoothController::class, 'returnForRevision'])->name('returnBoothForRevision')->middleware('stage-one.action:booths.approve_operational|booths.approve_financial');
    Route::post('/booths/{booth_id}/revise', [BoothController::class, 'revise'])->name('reviseBooth')->middleware('stage-one.action:booths.manage');
    Route::post('/booths/{booth_id}/cancel', [BoothController::class, 'cancel'])->name('cancelBooth')->middleware('stage-one.action:booths.manage');
    Route::post('/booths/{booth_id}/float-movements', [BoothController::class, 'recordFloatMovement'])->name('recordBoothFloatMovement')->middleware('stage-one.action:booth_remittances.manage');
    Route::post('/booths/{booth_id}/checkouts', [BoothCheckoutController::class, 'store'])->name('prepareBoothCheckout')->middleware('stage-one.action:booth_checkouts.prepare');
    Route::post('/booths/{booth_id}/checkouts/{checkout_id}/acknowledgments', [BoothCheckoutController::class, 'acknowledge'])->name('matchBoothCheckoutAcknowledgment')->middleware('stage-one.action:booth_checkouts.acknowledge');
    Route::post('/booths/{booth_id}/checkouts/{checkout_id}/post', [BoothCheckoutController::class, 'post'])->name('postBoothCheckout')->middleware('stage-one.action:booth_checkouts.post');
    Route::post('/booths/{booth_id}/checkouts/{checkout_id}/cancel', [BoothCheckoutController::class, 'cancel'])->name('cancelBoothCheckout')->middleware('stage-one.action:booth_checkouts.prepare');
    Route::post('/booths/{booth_id}/sales', [BoothSaleController::class, 'storeLive'])->name('recordBoothLiveSale')->middleware('stage-one.action:booth_sales.record');
    Route::post('/booths/{booth_id}/manual-or-books', [BoothSaleController::class, 'allocateManualOrBook'])->name('allocateBoothManualOrBook')->middleware('stage-one.action:booth_manual_or.allocate');
    Route::post('/booths/{booth_id}/manual-or-books/{book_id}/void-receipt', [BoothSaleController::class, 'voidManualOrReceipt'])->name('voidBoothManualOrReceipt')->middleware('stage-one.action:booth_manual_or.manage');
    Route::post('/booths/{booth_id}/manual-or-books/{book_id}/reconcile', [BoothSaleController::class, 'reconcileManualOrBook'])->name('reconcileBoothManualOrBook')->middleware('stage-one.action:booth_manual_or.reconcile');
    Route::post('/booths/{booth_id}/manual-sales', [BoothSaleController::class, 'storeManualSale'])->name('recordBoothManualSale')->middleware('stage-one.action:booth_manual_or.record_sale');
    Route::post('/booths/{booth_id}/counts', [BoothCountController::class, 'store'])->name('recordBoothClosingCount')->middleware('stage-one.action:booth_counts.record');
    Route::post('/booths/{booth_id}/returns', [BoothReturnController::class, 'store'])->name('prepareBoothReturn')->middleware('stage-one.action:booth_returns.prepare');
    Route::post('/booths/{booth_id}/returns/{return_id}/acknowledgments', [BoothReturnController::class, 'acknowledge'])->name('matchBoothReturnAcknowledgment')->middleware('stage-one.action:booth_returns.acknowledge');
    Route::post('/booths/{booth_id}/returns/{return_id}/post', [BoothReturnController::class, 'post'])->name('postBoothReturn')->middleware('stage-one.action:booth_returns.post');
    Route::post('/booths/{booth_id}/returns/{return_id}/cancel', [BoothReturnController::class, 'cancel'])->name('cancelBoothReturn')->middleware('stage-one.action:booth_returns.prepare');
    Route::post('/booths/{booth_id}/remittances', [BoothCloseoutController::class, 'recordRemittance'])->name('recordBoothRemittance')->middleware('stage-one.action:booth_remittances.manage|booth_remittances.independent_verify');
    Route::post('/booths/{booth_id}/closeout-review', [BoothCloseoutController::class, 'recordCloseoutReview'])->name('recordBoothCloseoutReview')->middleware('stage-one.action:booth_remittances.review');
    Route::post('/booths/{booth_id}/close', [BoothCloseoutController::class, 'close'])->name('closeBooth')->middleware('stage-one.action:booths.close');
    Route::post('/supplier-followups', [SupplierFollowupController::class, 'store'])->name('createSupplierFollowup')->middleware('stage-one.action:supplier_followups.manage');
    Route::post('/supplier-followups/{followup_id}/contact', [SupplierFollowupController::class, 'contact'])->name('recordSupplierFollowupContact')->middleware('stage-one.action:supplier_followups.manage');
    Route::post('/supplier-followups/{followup_id}/resolve', [SupplierFollowupController::class, 'resolve'])->name('resolveSupplierFollowup')->middleware('stage-one.action:supplier_followups.resolve');
    Route::post('/adjs', [AdjController::class, 'store'])->name('createAdj')->middleware('stage-one.action:adjs.manage');
    Route::put('/adjs/{adj_id}', [AdjController::class, 'replace'])->name('replaceAdj')->middleware('stage-one.action:adjs.manage');
    Route::post('/adjs/{adj_id}/submit', [AdjController::class, 'submit'])->name('submitAdj')->middleware('stage-one.action:adjs.manage');
    Route::post('/adjs/{adj_id}/recount', [AdjController::class, 'recount'])->name('recordAdjRecount')->middleware('stage-one.action:adjs.recount');
    Route::post('/adjs/{adj_id}/approvals', [AdjController::class, 'approve'])->name('approveAdj')->middleware('stage-one.action:adjs.approve');
    Route::post('/adjs/{adj_id}/return', [AdjController::class, 'returnForRevision'])->name('returnAdjForRevision')->middleware('stage-one.action:adjs.approve');
    Route::post('/adjs/{adj_id}/reject', [AdjController::class, 'reject'])->name('rejectAdj')->middleware('stage-one.action:adjs.approve');
    Route::post('/adjs/{adj_id}/revise', [AdjController::class, 'revise'])->name('reviseAdj')->middleware('stage-one.action:adjs.manage');
    Route::post('/adjs/{adj_id}/cancel', [AdjController::class, 'cancel'])->name('cancelAdj')->middleware('stage-one.action:adjs.manage');
    Route::post('/adjs/{adj_id}/post', [AdjController::class, 'post'])->name('postAdj')->middleware('stage-one.action:adjs.post');
    Route::post('/adjs/{adj_id}/inspection', [AdjController::class, 'inspect'])->name('recordAdjInspection')->middleware('stage-one.action:adjs.inspect');
    Route::post('/adjs/{adj_id}/replacement-handover/prepare', [AdjController::class, 'prepareReplacementHandover'])->name('prepareAdjReplacementHandover')->middleware('stage-one.action:adjs.handover');
    Route::post('/adjs/{adj_id}/replacement-handover/acknowledgments', [AdjController::class, 'matchReplacementAcknowledgment'])->name('matchAdjReplacementAcknowledgment')->middleware('stage-one.action:adjs.handover');
    Route::post('/adjs/{adj_id}/replacement-handover/post', [AdjController::class, 'postReplacementHandover'])->name('postAdjReplacementHandover')->middleware('stage-one.action:adjs.handover');
    Route::post('/adjs/{adj_id}/quarantine-dispositions', [AdjController::class, 'disposeQuarantine'])->name('recordAdjQuarantineDisposition')->middleware('stage-one.action:adjs.dispose_quarantine');
    Route::post('/financial-resolutions', [FinancialResolutionController::class, 'store'])->name('createFinancialResolution')->middleware('stage-one.action:financial_resolutions.manage');
    Route::post('/financial-resolutions/{resolution_id}/approve', [FinancialResolutionController::class, 'approve'])->name('approveFinancialResolution')->middleware('stage-one.action:financial_resolutions.approve');
    Route::post('/financial-resolutions/{resolution_id}/reject', [FinancialResolutionController::class, 'reject'])->name('rejectFinancialResolution')->middleware('stage-one.action:financial_resolutions.approve');
    Route::post('/financial-resolutions/{resolution_id}/execute', [FinancialResolutionController::class, 'execute'])->name('executeFinancialResolution')->middleware('stage-one.action:financial_resolutions.execute');
    Route::post('/financial-resolutions/{resolution_id}/collect-additional-payment', [FinancialResolutionController::class, 'collectAdditionalPayment'])->name('collectUnequalExchangePayment')->middleware('stage-one.action:financial_resolutions.execute');
});
