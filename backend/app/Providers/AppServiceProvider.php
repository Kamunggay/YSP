<?php

namespace App\Providers;

use App\Services\Inventory\Participants\ApplyLotRestrictionResolutionParticipant;
use App\Services\Inventory\Participants\ComputeNetShortageSnapshotParticipant;
use App\Services\Inventory\Participants\CustomerReleaseInventoryParticipant;
use App\Services\Inventory\Participants\DatabaseOpenProcurementSupplyProvider;
use App\Services\Inventory\Participants\LotRestrictionResolutionParticipant;
use App\Services\Inventory\Participants\NetShortageSnapshotParticipant;
use App\Services\Inventory\Participants\OpenProcurementSupplyProvider;
use App\Services\Inventory\Participants\PrepareCustomerReleaseInventoryParticipant;
use App\Services\Inventory\Participants\PrepareReceivingInventoryParticipant;
use App\Services\Inventory\Participants\ReceivingInventoryParticipant;
use App\Services\Sales\Participants\CheckAndConsumeReleaseCoverageParticipant;
use App\Services\Sales\Participants\CheckAndConsumeReleaseCoverageParticipantInterface;
use App\Services\Sales\Participants\ConsumeSoReservationParticipant;
use App\Services\Sales\Participants\ConsumeSoReservationParticipantInterface;
use App\Services\Sales\Participants\ProcessDueSoDeadlinesParticipantInterface;
use App\Services\Sales\Participants\ReserveSoStockParticipant;
use App\Services\Sales\Participants\ReserveSoStockParticipantInterface;
use App\Services\Sales\Participants\VerifySoProcurementFundingGateParticipant;
use App\Services\Sales\Participants\VerifySoProcurementFundingGateParticipantInterface;
use App\Services\Sales\ProcessDueSoDeadlinesService;
use App\Services\Stage4\BoothReconciliationDataSourceInterface;
use App\Services\Stage4\DatabaseBoothReconciliationDataSource;
use App\Services\Stage4\DatabaseStage4HistoryDataSource;
use App\Services\Stage4\Stage4HistoryDataSourceInterface;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(OpenProcurementSupplyProvider::class, DatabaseOpenProcurementSupplyProvider::class);
        $this->app->bind(NetShortageSnapshotParticipant::class, ComputeNetShortageSnapshotParticipant::class);
        $this->app->bind(ReceivingInventoryParticipant::class, PrepareReceivingInventoryParticipant::class);
        $this->app->bind(CustomerReleaseInventoryParticipant::class, PrepareCustomerReleaseInventoryParticipant::class);
        $this->app->bind(LotRestrictionResolutionParticipant::class, ApplyLotRestrictionResolutionParticipant::class);
        $this->app->bind(ReserveSoStockParticipantInterface::class, ReserveSoStockParticipant::class);
        $this->app->bind(ConsumeSoReservationParticipantInterface::class, ConsumeSoReservationParticipant::class);
        $this->app->bind(ProcessDueSoDeadlinesParticipantInterface::class, ProcessDueSoDeadlinesService::class);
        $this->app->bind(VerifySoProcurementFundingGateParticipantInterface::class, VerifySoProcurementFundingGateParticipant::class);
        $this->app->bind(CheckAndConsumeReleaseCoverageParticipantInterface::class, CheckAndConsumeReleaseCoverageParticipant::class);
        $this->app->bind(BoothReconciliationDataSourceInterface::class, DatabaseBoothReconciliationDataSource::class);
        $this->app->bind(Stage4HistoryDataSourceInterface::class, DatabaseStage4HistoryDataSource::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
