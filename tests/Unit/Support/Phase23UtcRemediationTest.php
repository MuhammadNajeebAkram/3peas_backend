<?php

namespace Tests\Unit\Support;

use App\Http\Services\TeacherClassAssignmentService;
use App\Http\Services\TeacherClassCalendarService;
use App\Support\DateTimeBoundary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

class Phase23UtcRemediationTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_karachi_offset_input_persists_as_utc_instant(): void
    {
        config(['app.timezone' => 'UTC']);

        $persisted = DateTimeBoundary::toAppPersistenceImmutable('2026-12-06T19:00:00+05:00', 'Asia/Karachi');
        $this->assertNotNull($persisted);
        $this->assertSame('UTC', $persisted->getTimezone()->getName());
        $this->assertSame('2026-12-06T14:00:00+00:00', $persisted->toIso8601String());
        $this->assertSame('2026-12-06 14:00:00', $persisted->format('Y-m-d H:i:s'));
    }

    public function test_assignment_service_parses_naive_and_offset_datetimes_into_utc_without_shift(): void
    {
        config(['app.timezone' => 'UTC']);
        $service = app(TeacherClassAssignmentService::class);
        $parseMethod = new ReflectionMethod(TeacherClassAssignmentService::class, 'parseNullableKarachiDateTime');
        $parseMethod->setAccessible(true);

        // Naive Karachi input 19:00 -> 14:00:00 UTC
        /** @var CarbonImmutable $parsedNaive */
        $parsedNaive = $parseMethod->invoke($service, '2026-12-06 19:00:00', 'due_at');
        $this->assertSame('UTC', $parsedNaive->getTimezone()->getName());
        $this->assertSame('2026-12-06 14:00:00', $parsedNaive->format('Y-m-d H:i:s'));

        // Simulate edit/resave: re-parsing formatted Karachi local time or ISO UTC preserves exact instant
        $resavedFromIso = $parseMethod->invoke($service, $parsedNaive->toIso8601String(), 'due_at');
        $this->assertTrue($parsedNaive->equalTo($resavedFromIso));

        $resavedFromKarachi = $parseMethod->invoke($service, $parsedNaive->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'), 'due_at');
        $this->assertTrue($parsedNaive->equalTo($resavedFromKarachi));
    }

    public function test_calendar_service_parses_datetimes_into_utc_and_preserves_edit_resave_instant(): void
    {
        config(['app.timezone' => 'UTC']);
        $service = app(TeacherClassCalendarService::class);
        $parseMethod = new ReflectionMethod(TeacherClassCalendarService::class, 'parseRequiredKarachiDateTime');
        $parseMethod->setAccessible(true);

        /** @var CarbonImmutable $startsAt */
        $startsAt = $parseMethod->invoke($service, '2026-12-06T19:00:00+05:00', 'starts_at');
        $this->assertSame('UTC', $startsAt->getTimezone()->getName());
        $this->assertSame('2026-12-06 14:00:00', $startsAt->format('Y-m-d H:i:s'));

        // Re-saving from Karachi form input must not shift by 5 hours
        $resaved = $parseMethod->invoke($service, $startsAt->setTimezone('Asia/Karachi')->format('Y-m-d\TH:i'), 'starts_at');
        $this->assertTrue($startsAt->equalTo($resaved));
    }

    public function test_app_now_returns_utc_under_utc_configuration(): void
    {
        config(['app.timezone' => 'UTC']);
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 14, 0, 0, 'UTC'));

        $now = DateTimeBoundary::appNow();
        $this->assertSame('UTC', $now->getTimezone()->getName());
        $this->assertSame('2026-12-06 14:00:00', $now->format('Y-m-d H:i:s'));
    }

    public function test_date_only_values_remain_unchanged_across_utc_configuration(): void
    {
        config(['app.timezone' => 'UTC']);
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 20, 30, 0, 'UTC')); // 01:30 PKT on Dec 7

        $this->assertSame('2026-12-07', DateTimeBoundary::businessToday());

        $query = DB::table('teacher_settlements')->where('paid_at', '>=', '2026-12-07');
        $this->assertSame(['2026-12-07'], $query->getBindings());
    }
}
