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
        $this->app->bind(LotRestrictionResolutionParticipant::class, ApplyLotRestrictionResolutionParticipant::class);
        $this->app->bind(CustomerReleaseInventoryParticipant::class, PrepareCustomerReleaseInventoryParticipant::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
