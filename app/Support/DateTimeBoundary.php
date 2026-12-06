<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class DateTimeBoundary
{
    public const BUSINESS_TIMEZONE = 'Asia/Karachi';

    /**
     * Explicit current UTC instant.
     */
    public static function utcNow(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    /**
     * Explicit current instant in configured Laravel application timezone.
     * Ensures Eloquent fromDateTime() writes consistently with APP_TIMEZONE.
     */
    public static function appNow(): CarbonImmutable
    {
        return CarbonImmutable::now(self::appTimezone());
    }

    /**
     * Current calendar date (YYYY-MM-DD) in TST business timezone (Asia/Karachi).
     */
    public static function businessToday(?string $businessTz = null): string
    {
        return CarbonImmutable::now($businessTz ?: self::BUSINESS_TIMEZONE)->toDateString();
    }

    /**
     * Normalize an incoming instant (Carbon or string) into config('app.timezone')
     * before Eloquent persistence so Model::fromDateTime() and Model::asDateTime()
     * round-trip without timezone drift under both Asia/Karachi and UTC.
     */
    public static function toAppPersistence(CarbonInterface|string|null $value, ?string $naiveTz = null): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        $appTz = self::appTimezone();

        if ($value instanceof CarbonInterface) {
            return Carbon::instance($value)->setTimezone($appTz);
        }

        $trimmed = trim($value);
        $hasExplicitTz = (bool) preg_match('/(Z|[+-]\d{2}(?::?\d{2})?)$/i', $trimmed);
        $parsed = $hasExplicitTz
            ? Carbon::parse($trimmed)
            : Carbon::parse($trimmed, $naiveTz ?: $appTz);

        return $parsed->setTimezone($appTz);
    }

    /**
     * Immutable variant of toAppPersistence() for services typed with CarbonImmutable.
     */
    public static function toAppPersistenceImmutable(CarbonInterface|string|null $value, ?string $naiveTz = null): ?CarbonImmutable
    {
        $converted = self::toAppPersistence($value, $naiveTz);
        return $converted ? $converted->toImmutable() : null;
    }

    /**
     * Serialize a timestamp or date-time string as an explicit ISO-8601 UTC string (...Z).
     */
    public static function toIso8601Utc(CarbonInterface|string|null $value, ?string $naiveTz = null): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            return $value->copy()->setTimezone('UTC')->toIso8601String();
        }

        $trimmed = trim($value);
        $hasExplicitTz = (bool) preg_match('/(Z|[+-]\d{2}(?::?\d{2})?)$/i', $trimmed);
        $parsed = $hasExplicitTz
            ? CarbonImmutable::parse($trimmed)
            : CarbonImmutable::parse($trimmed, $naiveTz ?: self::appTimezone());

        return $parsed->setTimezone('UTC')->toIso8601String();
    }

    /**
     * Convert a YYYY-MM-DD business date into half-open [start, endExclusive) bounds
     * in the target storage timezone (defaults to config('app.timezone')).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function businessDayBounds(string $dateYmd, ?string $businessTz = null, ?string $targetTz = null): array
    {
        $tz = $businessTz ?: self::BUSINESS_TIMEZONE;
        $storageTz = $targetTz ?: self::appTimezone();

        $start = CarbonImmutable::createFromFormat('Y-m-d', $dateYmd, $tz)->startOfDay();
        $endExclusive = $start->addDay();

        return [$start->setTimezone($storageTz), $endExclusive->setTimezone($storageTz)];
    }

    /**
     * Apply a half-open [start, endExclusive) business-calendar date filter
     * on a TIMESTAMP/DATETIME column stored in config('app.timezone').
     */
    public static function applyBusinessDateRange(
        EloquentBuilder|QueryBuilder $query,
        string $column,
        ?string $dateFrom,
        ?string $dateTo,
        ?string $businessTz = null
    ): EloquentBuilder|QueryBuilder {
        if ($dateFrom !== null && $dateFrom !== '') {
            [$start] = self::businessDayBounds($dateFrom, $businessTz);
            $query->where($column, '>=', $start->format('Y-m-d H:i:s'));
        }

        if ($dateTo !== null && $dateTo !== '') {
            [, $endExclusive] = self::businessDayBounds($dateTo, $businessTz);
            $query->where($column, '<', $endExclusive->format('Y-m-d H:i:s'));
        }

        return $query;
    }

    /**
     * Apply a half-open [start, endExclusive) business-calendar date filter
     * on a TIMESTAMP/DATETIME column that is ALWAYS stored in UTC (e.g. freemium_campaigns).
     */
    public static function applyUtcColumnBusinessDateRange(
        EloquentBuilder|QueryBuilder $query,
        string $column,
        ?string $dateFrom,
        ?string $dateTo,
        ?string $businessTz = null
    ): EloquentBuilder|QueryBuilder {
        if ($dateFrom !== null && $dateFrom !== '') {
            [$start] = self::businessDayBounds($dateFrom, $businessTz, 'UTC');
            $query->where($column, '>=', $start->format('Y-m-d H:i:s'));
        }

        if ($dateTo !== null && $dateTo !== '') {
            [, $endExclusive] = self::businessDayBounds($dateTo, $businessTz, 'UTC');
            $query->where($column, '<', $endExclusive->format('Y-m-d H:i:s'));
        }

        return $query;
    }

    private static function appTimezone(): string
    {
        return config('app.timezone', 'UTC') ?: 'UTC';
    }
}
