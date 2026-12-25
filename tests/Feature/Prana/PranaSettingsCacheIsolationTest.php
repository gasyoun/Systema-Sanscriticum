<?php

declare(strict_types=1);

namespace Tests\Feature\Prana;

use App\Models\MarketingSetting;
use App\Services\Prana\PranaSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * YMC: PranaSettings хранит процессный статик со строкой MarketingSetting.
 * RefreshDatabase откатывает строку между тестами, но статик в том же процессе
 * PHPUnit живёт дальше — следующий тест наследует чужую награду (50 вместо 10).
 * Отдельный savepoint воспроизводит откат в одном тесте независимо от порядка.
 */
class PranaSettingsCacheIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        // Загружаем строку после RefreshDatabase, до штатного сброса кэша в Tests\TestCase.
        $this->afterApplicationCreated(function (): void {
            DB::beginTransaction();
            try {
                MarketingSetting::create(['prana_reward_payment_success' => 50]);
                PranaSettings::flush();
                $this->assertSame(50, PranaSettings::reward('payment_success'));
            } finally {
                DB::rollBack();
            }
        });

        parent::setUp();
    }

    public function test_setup_does_not_keep_settings_from_a_rolled_back_fixture(): void
    {
        // После отката источником значения становится конфиг.
        $this->assertNull(MarketingSetting::query()->first());
        config(['prana.rewards.payment_success' => 10]);

        $this->assertSame(10, PranaSettings::reward('payment_success'));
    }
}
