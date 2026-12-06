<?php

namespace Tests\Unit\Support;

use App\Support\DateTimeBoundary;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DateTimeBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_business_today_respects_asia_karachi_during_pkt_early_morning(): void
    {
        // 2026-12-05 19:30:00 UTC == 2026-12-06 00:30:00 Asia/Karachi
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 5, 19, 30, 0, 'UTC'));

        $this->assertSame('2026-12-06', DateTimeBoundary::businessToday());
        $this->assertSame('2026-12-05', DateTimeBoundary::utcNow()->toDateString());
    }

    public function test_to_app_persistence_and_to_iso8601_utc_round_trip_under_karachi_and_utc(): void
    {
        $isoUtc = '2026-12-05T16:25:00Z';

        config(['app.timezone' => 'Asia/Karachi']);
        $karachiPersisted = DateTimeBoundary::toAppPersistence($isoUtc);
        $this->assertSame('Asia/Karachi', $karachiPersisted->getTimezone()->getName());
        $this->assertSame('2026-12-05 21:25:00', $karachiPersisted->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05T16:25:00+00:00', DateTimeBoundary::toIso8601Utc($karachiPersisted));

        config(['app.timezone' => 'UTC']);
        $utcPersisted = DateTimeBoundary::toAppPersistence($isoUtc);
        $this->assertSame('UTC', $utcPersisted->getTimezone()->getName());
        $this->assertSame('2026-12-05 16:25:00', $utcPersisted->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05T16:25:00+00:00', DateTimeBoundary::toIso8601Utc($utcPersisted));
    }

    public function test_business_day_bounds_cover_pkt_midnight_to_next_day_half_open(): void
    {
        config(['app.timezone' => 'UTC']);
        [$startUtc, $endUtc] = DateTimeBoundary::businessDayBounds('2026-12-06');

        $this->assertSame('2026-12-05 19:00:00', $startUtc->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-06 19:00:00', $endUtc->format('Y-m-d H:i:s'));

        $query = DB::table('financial_transactions');
        DateTimeBoundary::applyUtcColumnBusinessDateRange($query, 'transaction_date', '2026-12-06', '2026-12-06');

        $sql = $query->toSql();
        $bindings = $query->getBindings();
        $this->assertStringContainsString('>= ?', $sql);
        $this->assertStringContainsString('< ?', $sql);
        $this->assertSame(['2026-12-05 19:00:00', '2026-12-06 19:00:00'], $bindings);
    }
}
