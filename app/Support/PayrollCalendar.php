<?php

namespace App\Support;

use App\Models\Holiday;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class PayrollCalendar
{
    /**
     * Ordinary days skip Sunday, the weekly day off, and any holiday.
     * A holiday that falls on Sunday is already a day off.
     *
     * @param  list<string>  $holidayDates
     */
    public static function ordinaryDays(string $periodStart, string $periodEnd, array $holidayDates): int
    {
        return count(self::ordinaryDates($periodStart, $periodEnd, $holidayDates));
    }

    /**
     * @param  list<string>  $holidayDates
     * @return list<string>
     */
    public static function ordinaryDates(string $periodStart, string $periodEnd, array $holidayDates): array
    {
        $holidays = array_fill_keys($holidayDates, true);
        $cursor = Carbon::parse($periodStart)->startOfDay();
        $end = Carbon::parse($periodEnd)->startOfDay();
        $dates = [];

        while ($cursor->lte($end)) {
            $date = $cursor->toDateString();

            if (! $cursor->isSunday() && ! isset($holidays[$date])) {
                $dates[] = $date;
            }

            $cursor->addDay();
        }

        return $dates;
    }

    /**
     * Ordinary days are selected dates that are not holidays. A half day counts as half an ordinary day.
     * Holiday days are the selected holiday dates, including a holiday marked as a half day.
     *
     * @param  list<mixed>  $dates
     * @param  iterable<int, Holiday>  $holidays
     * @param  list<mixed>  $halfDayDates
     * @return array{days_worked: string, worked_holiday_ids: list<int>, worked_dates: list<string>, half_day_dates: list<string>}
     */
    public static function attendanceFromDates(string $periodStart, string $periodEnd, array $dates, iterable $holidays, array $halfDayDates = []): array
    {
        $start = Carbon::parse($periodStart)->toDateString();
        $end = Carbon::parse($periodEnd)->toDateString();
        $byDate = Collection::make($holidays)->mapWithKeys(
            fn (Holiday $holiday): array => [$holiday->date->toDateString() => $holiday->id],
        );
        $worked = [];
        $counted = [];
        $ordinary = 0.0;
        $holidayIds = [];

        foreach ($dates as $date) {
            $normalized = self::normalizeDate($date);

            if ($normalized === null) {
                if (is_string($date) && trim($date) !== '') {
                    $worked[] = $date;
                }

                continue;
            }

            $worked[] = $normalized;

            if (isset($counted[$normalized]) || $normalized < $start || $normalized > $end) {
                continue;
            }

            $counted[$normalized] = true;
            $holidayId = $byDate->get($normalized);

            if ($holidayId !== null) {
                $holidayIds[] = (int) $holidayId;
            } else {
                $ordinary += 1;
            }
        }

        $halfDays = [];

        foreach ($halfDayDates as $date) {
            $normalized = self::normalizeDate($date);

            if ($normalized === null) {
                if (is_string($date) && trim($date) !== '') {
                    $halfDays[] = $date;
                }

                continue;
            }

            $halfDays[] = $normalized;

            if (($counted[$normalized] ?? null) === true && $byDate->get($normalized) === null) {
                $ordinary -= 0.5;
                $counted[$normalized] = 'half';
            }
        }

        return [
            'days_worked' => self::formatDayCount($ordinary),
            'worked_holiday_ids' => $holidayIds,
            'worked_dates' => $worked,
            'half_day_dates' => $halfDays,
        ];
    }

    public static function formatDayCount(float $days): string
    {
        $rounded = round($days, 2);

        if (abs($rounded - round($rounded)) < 0.001) {
            return (string) (int) round($rounded);
        }

        return rtrim(rtrim(number_format($rounded, 2, '.', ''), '0'), '.');
    }

    private static function normalizeDate(mixed $date): ?string
    {
        if (! is_string($date) || trim($date) === '') {
            return null;
        }

        try {
            return Carbon::parse($date)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  iterable<int, Holiday>  $holidays
     * @return list<array{
     *     date: string,
     *     day: int,
     *     weekday: int,
     *     weekday_label: string,
     *     is_day_off: bool,
     *     holiday: array{id: int, name: string, type_label: string}|null
     * }>
     */
    public static function days(string $periodStart, string $periodEnd, iterable $holidays): array
    {
        $byDate = [];

        foreach ($holidays as $holiday) {
            $byDate[$holiday->date->toDateString()] = [
                'id' => $holiday->id,
                'name' => $holiday->name,
                'type_label' => $holiday->type->label(),
            ];
        }

        $cursor = Carbon::parse($periodStart)->startOfDay();
        $end = Carbon::parse($periodEnd)->startOfDay();
        $days = [];

        while ($cursor->lte($end)) {
            $date = $cursor->toDateString();
            $days[] = [
                'date' => $date,
                'day' => $cursor->day,
                'weekday' => $cursor->dayOfWeek,
                'weekday_label' => $cursor->format('D'),
                'is_day_off' => $cursor->isSunday(),
                'holiday' => $byDate[$date] ?? null,
            ];
            $cursor->addDay();
        }

        return $days;
    }
}
