<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (
            DB::getDriverName() === 'mysql'
            && config('cache.stores.database.connection') === 'mysql::write'
            && Schema::hasTable('cache')
        ) {
            Cache::store('database')->flush();
        }
    }
}
