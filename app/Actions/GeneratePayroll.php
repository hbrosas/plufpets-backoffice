<?php

namespace App\Actions;

use App\Enums\HolidayPayType;
use App\Enums\HolidayType;
use App\Enums\PayBasis;
use App\Enums\PayLineKind;
use App\Enums\PayrollFilingStatus;
use App\Enums\PayrollFilingType;
use App\Models\Employee;
use App\Models\EmployeeProfile;
use App\Models\Holiday;
use App\Models\PayrollFiling;
use App\Models\PosSaleItemCommission;
use App\Support\PayrollCalendar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class GeneratePayroll
{
    private const MONTHLY_WORK_DAYS = 26;

    private const HOURS_PER_DAY = 8;

    private const OVERTIME_MULTIPLIER = 1.25;

    /**
     * @return array{
     *     monthly_work_days: int,
     *     hours_per_day: int,
     *     overtime_multiplier: string,
     *     regular_holiday_worked: string,
     *     regular_holiday_unworked: string,
     *     special_holiday_worked: string,
     *     special_holiday_unworked: string,
     *     holiday_pay_types: list<array{value: string, label: string}>
     * }
     */
    public static function assumptions(): array
    {
        return [
            'monthly_work_days' => self::MONTHLY_WORK_DAYS,
            'hours_per_day' => self::HOURS_PER_DAY,
            'overtime_multiplier' => number_format(self::OVERTIME_MULTIPLIER, 2, '.', ''),
            'regular_holiday_worked' => HolidayType::Regular->workedLabel(),
            'regular_holiday_unworked' => HolidayType::Regular->unworkedLabel(),
            'special_holiday_worked' => HolidayType::Special->workedLabel(),
            'special_holiday_unworked' => HolidayType::Special->unworkedLabel(),
            'holiday_pay_types' => HolidayPayType::options(),
        ];
    }

    /**
     * Ordinary days are paid from days worked. Holidays in the period are paid separately.
     * Each holiday uses the pay type chosen for that employee, such as 130% or 200%.
     * When no pay type is chosen, regular holidays pay 100% of the daily rate whether
     * worked or not, and special non-working days pay 130% if worked and nothing if not.
     * Overtime on an ordinary day is 125% of the hourly basic rate. Late is a proportionate
     * deduction. Commissions come from unrefunded sales in the Philippine payroll period.
     *
     * @param  array{
     *     period_start: string,
     *     period_end: string,
     *     days_worked: string,
     *     late_hours: string,
     *     overtime_hours: string,
     *     deduct_government: bool|int|string,
     *     worked_holiday_ids?: list<int|string>,
     *     half_day_dates?: list<string>,
     *     holiday_pays?: list<array{id: int|string, pay_type: string, percent?: mixed}>,
     *     cash_advance_ids?: list<int|string>
     * }  $input
     * @return array<string, mixed>
     */
    public function handle(Employee $employee, EmployeeProfile $profile, array $input): array
    {
        $profile->loadMissing('payLines');

        $days = (float) $input['days_worked'];
        $late = (float) $input['late_hours'];
        $overtime = (float) $input['overtime_hours'];
        $deductGovernment = filter_var($input['deduct_government'], FILTER_VALIDATE_BOOLEAN);
        $workedIds = array_map(intval(...), $input['worked_holiday_ids'] ?? []);
        $halfDayDates = array_fill_keys($input['half_day_dates'] ?? [], true);
        $selectedPays = array_key_exists('holiday_pays', $input) ? $input['holiday_pays'] : null;
        $basis = $profile->pay_basis;
        $compensationDaily = 0.0;
        $compensation = [];
        $benefits = [];
        $basicIndex = null;
        $grossCents = 0;

        foreach ($profile->payLines as $line) {
            if ($line->kind !== PayLineKind::Compensation && $line->kind !== PayLineKind::Benefit) {
                continue;
            }

            $daily = $this->dailyRate((float) ($line->amount ?? 0), $basis);
            $earnedCents = $this->cents($daily * $days);
            $isBasic = $line->kind === PayLineKind::Compensation && strcasecmp(trim($line->name), 'Basic salary') === 0;
            $row = $this->earning(
                $line->name,
                'days',
                $this->money($daily),
                $this->unit($days),
                $this->fromCents($earnedCents),
                $isBasic ? 'Basic salary' : null,
                $isBasic ? 'Regular' : null,
            );

            if ($line->kind === PayLineKind::Compensation) {
                $compensationDaily += $daily;

                if ($isBasic && $basicIndex === null) {
                    $basicIndex = count($compensation);
                }

                $compensation[] = $row;
            } else {
                $benefits[] = $row;
            }

            $grossCents += $earnedCents;
        }

        $basicDaily = $compensationDaily;
        $holidays = Holiday::query()
            ->whereDate('date', '>=', $input['period_start'])
            ->whereDate('date', '<=', $input['period_end'])
            ->orderBy('date')
            ->orderBy('id')
            ->get();
        $holiday = $this->holidayEarning($holidays, $workedIds, $basicDaily, $selectedPays, $halfDayDates);

        if ($holiday !== null) {
            $insertAt = $basicIndex === null ? count($compensation) : $basicIndex + 1;
            array_splice($compensation, $insertAt, 0, [$holiday['line']]);
            $grossCents += $holiday['cents'];
        }

        $earnings = [...$compensation, ...$benefits];

        $nights = (int) ($input['overnight_nights'] ?? 0);
        $overnightRate = (float) ($profile->overnight_allowance ?? 0);

        if ($nights > 0 || $overnightRate > 0) {
            $overnightCents = $this->cents($overnightRate * $nights);
            $earnings[] = $this->earning(
                'Overnight allowance',
                'nights',
                $this->money($overnightRate),
                $this->unit($nights),
                $this->fromCents($overnightCents),
            );
            $grossCents += $overnightCents;
        }

        $hourly = round($basicDaily / self::HOURS_PER_DAY, 2);
        $overtimeRate = $hourly * self::OVERTIME_MULTIPLIER;
        $overtimeCents = $this->cents($overtimeRate * $overtime);
        $lateCents = $this->cents($hourly * $late);

        $earnings[] = $this->earning(
            'Overtime',
            'overtime',
            $this->money($overtimeRate),
            $this->unit($overtime),
            $this->fromCents($overtimeCents),
        );
        $grossCents += $overtimeCents;

        foreach ($this->commissionLines($employee, $input['period_start'], $input['period_end']) as $line) {
            $earnings[] = $line;
            $grossCents += $this->cents((float) $line['amount']);
        }

        $deductions = [
            $this->earning('Late', 'hours', $this->money($hourly), $this->unit($late), $this->fromCents($lateCents)),
        ];
        $deductionCents = $lateCents;
        $employerShares = [];
        $adjustments = [];
        $temporaryEarnings = [];
        $temporaryDeductions = [];

        foreach ($input['adjustments'] ?? [] as $adjustment) {
            $amountCents = $this->cents((float) $adjustment['amount']);
            $normalized = [
                'name' => $adjustment['name'],
                'side' => $adjustment['side'],
                'amount' => $this->fromCents($amountCents),
            ];
            $adjustments[] = $normalized;

            if ($adjustment['side'] === 'deduction') {
                $temporaryDeductions[] = [$normalized, $amountCents];

                continue;
            }

            $temporaryEarnings[] = $this->earning(
                $adjustment['name'],
                'adjustment',
                $normalized['amount'],
                '1.00',
                $normalized['amount'],
            );
            $grossCents += $amountCents;
        }

        foreach ($profile->payLines as $line) {
            if ($line->kind !== PayLineKind::Government) {
                continue;
            }

            $contribution = $this->money((float) ($line->employer_contribution ?? 0));
            $employerShares[] = $this->earning($line->name, 'government', $contribution, '1.00', $contribution);

            if (! $deductGovernment) {
                continue;
            }

            $employeeCents = $this->cents((float) ($line->employee_contribution ?? 0));
            $employeeAmount = $this->fromCents($employeeCents);
            $deductions[] = $this->earning($line->name, 'government', $employeeAmount, '1.00', $employeeAmount);
            $deductionCents += $employeeCents;
        }

        foreach ($temporaryEarnings as $line) {
            $earnings[] = $line;
        }

        foreach ($temporaryDeductions as [$adjustment, $amountCents]) {
            $deductions[] = $this->earning(
                $adjustment['name'],
                'adjustment',
                $adjustment['amount'],
                '1.00',
                $adjustment['amount'],
            );
            $deductionCents += $amountCents;
        }

        $cashAdvanceIds = [];
        $cashAdvanceCents = 0;
        $selectedCashAdvances = array_key_exists('cash_advance_ids', $input)
            ? array_map(intval(...), $input['cash_advance_ids'])
            : null;

        foreach ($this->cashAdvances($employee, $input['period_end']) as $filing) {
            if ($selectedCashAdvances !== null && ! in_array($filing->id, $selectedCashAdvances, true)) {
                continue;
            }

            $cashAdvanceCents += $this->cents((float) $filing->amount);
            $cashAdvanceIds[] = $filing->id;
        }

        if ($cashAdvanceCents > 0) {
            $amount = $this->fromCents($cashAdvanceCents);
            $deductions[] = $this->earning('Cash advance', 'cash_advance', $amount, '1.00', $amount);
            $deductionCents += $cashAdvanceCents;
        }

        return [
            'period_start' => $input['period_start'],
            'period_end' => $input['period_end'],
            'days_worked' => (string) $input['days_worked'],
            'days_worked_with_holidays' => $this->daysWorkedWithHolidays($days, $this->holidayDayCount($holidays, $workedIds, $halfDayDates)),
            'half_day_dates' => array_keys($halfDayDates),
            'late_hours' => (string) $input['late_hours'],
            'overtime_hours' => (string) $input['overtime_hours'],
            'overnight_nights' => (string) $nights,
            'deduct_government' => $deductGovernment,
            'worked_holiday_ids' => $workedIds,
            'holiday_pays' => is_array($holiday) ? $holiday['pays'] : [],
            'adjustments' => $adjustments,
            'cash_advance_ids' => $cashAdvanceIds,
            'pay_basis' => $basis->value,
            'monthly_work_days' => $basis === PayBasis::Month ? self::MONTHLY_WORK_DAYS : null,
            'hours_per_day' => self::HOURS_PER_DAY,
            'overtime_multiplier' => number_format(self::OVERTIME_MULTIPLIER, 2, '.', ''),
            'hourly_rate' => $this->money($hourly),
            'earnings' => $earnings,
            'deductions' => $deductions,
            'employer_shares' => $employerShares,
            'gross' => $this->fromCents($grossCents),
            'total_deductions' => $this->fromCents($deductionCents),
            'net' => $this->fromCents($grossCents - $deductionCents),
        ];
    }

    /**
     * Attendance defaults and computed additions for a payroll run.
     * Overnight nights come from approved overnight filings whose start falls in the period.
     * Cash advances are the open approved filings. A run deducts only the ones it checks.
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array{
     *     overnight_nights: int,
     *     commissions: list<array{name: string, amount: string}>,
     *     cash_advances: list<array{id: int, date: string, amount: string}>
     * }>
     */
    public function periodItems(Collection $employees, string $periodStart, string $periodEnd): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $nights = [];

        foreach (PayrollFiling::query()
            ->whereIn('employee_id', $employees->modelKeys())
            ->where('type', PayrollFilingType::Overnight)
            ->where('status', PayrollFilingStatus::Approved)
            ->whereDate('starts_on', '>=', $periodStart)
            ->whereDate('starts_on', '<=', $periodEnd)
            ->get() as $filing) {
            $nights[(int) $filing->employee_id] = ($nights[(int) $filing->employee_id] ?? 0) + (int) $filing->nights;
        }

        $items = [];

        foreach ($employees as $employee) {
            $items[$employee->id] = [
                'overnight_nights' => $nights[$employee->id] ?? 0,
                'commissions' => array_map(
                    fn (array $line): array => [
                        'name' => $line['name'],
                        'amount' => $line['amount'],
                    ],
                    $this->commissionLines($employee, $periodStart, $periodEnd),
                ),
                'cash_advances' => array_map(
                    fn (PayrollFiling $filing): array => [
                        'id' => $filing->id,
                        'date' => $filing->starts_on?->format('M j, Y') ?? '',
                        'amount' => $this->money((float) $filing->amount),
                    ],
                    $this->cashAdvances($employee, $periodEnd),
                ),
            ];
        }

        return $items;
    }

    /**
     * @return list<PayrollFiling>
     */
    private function cashAdvances(Employee $employee, string $periodEnd): array
    {
        return PayrollFiling::query()
            ->where('employee_id', $employee->id)
            ->where('type', PayrollFilingType::CashAdvance)
            ->where('status', PayrollFilingStatus::Approved)
            ->whereNull('deducted_payroll_id')
            ->whereDate('starts_on', '<=', $periodEnd)
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * @param  Collection<int, Holiday>  $holidays
     * @param  list<int>  $workedIds
     * @param  list<array{id: int|string, pay_type: string, percent?: mixed}>|null  $selectedPays
     * @param  array<string, true>  $halfDayDates
     * @return array{line: array<string, mixed>, cents: int, pays: list<array{id: int, name: string, date: string, worked: bool, half_day: bool, pay_type: string, percent: string}>}|null
     */
    private function holidayEarning(Collection $holidays, array $workedIds, float $basicDaily, ?array $selectedPays, array $halfDayDates = []): ?array
    {
        if ($holidays->isEmpty()) {
            return null;
        }

        $chosen = [];

        foreach ($selectedPays ?? [] as $row) {
            $chosen[(int) $row['id']] = $row;
        }

        $multiplier = 0.0;
        $cents = 0;
        $pays = [];

        foreach ($holidays as $holiday) {
            $worked = in_array($holiday->id, $workedIds, true);
            $halfDay = $worked && isset($halfDayDates[$holiday->date->toDateString()]);
            $resolved = $this->resolveHolidayPay($holiday, $worked, $chosen[$holiday->id] ?? null, $selectedPays !== null);
            $share = $halfDay ? $resolved['multiplier'] / 2 : $resolved['multiplier'];
            $multiplier += $share;
            $cents += $this->cents($basicDaily * $share);
            $pays[] = [
                'id' => $holiday->id,
                'name' => $holiday->name,
                'date' => $holiday->date->toDateString(),
                'worked' => $worked,
                'half_day' => $halfDay,
                'pay_type' => $resolved['pay_type'],
                'percent' => $resolved['percent'],
            ];
        }

        return [
            'line' => $this->earning(
                'Holiday',
                'holiday',
                $this->money($basicDaily),
                $this->unit($multiplier),
                $this->fromCents($cents),
                'Basic salary',
                'Holiday',
            ),
            'cents' => $cents,
            'pays' => $pays,
        ];
    }

    /**
     * @param  array{id?: int|string, pay_type?: string, percent?: mixed}|null  $selected
     * @return array{pay_type: string, percent: string, multiplier: float}
     */
    private function resolveHolidayPay(Holiday $holiday, bool $worked, ?array $selected, bool $hasSelection): array
    {
        $type = HolidayPayType::defaultFor($holiday->type, $worked);

        if ($hasSelection && is_array($selected) && filled($selected['pay_type'] ?? null)) {
            $type = HolidayPayType::from((string) $selected['pay_type']);
        }

        $custom = $type === HolidayPayType::Custom ? (float) ($selected['percent'] ?? 0) : null;

        return [
            'pay_type' => $type->value,
            'percent' => $type->percent($custom),
            'multiplier' => $type->multiplier($custom),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function commissionLines(Employee $employee, string $periodStart, string $periodEnd): array
    {
        $from = Carbon::parse($periodStart, 'Asia/Manila')->startOfDay()->utc();
        $to = Carbon::parse($periodEnd, 'Asia/Manila')->endOfDay()->utc();

        $lines = PosSaleItemCommission::query()
            ->payable()
            ->where('employee_id', $employee->id)
            ->whereHas('saleItem.sale', function ($query) use ($from, $to): void {
                $query->whereNull('refunded_at')
                    ->whereBetween('sold_at', [$from, $to]);
            })
            ->with('saleItem.sale.branch')
            ->get()
            ->groupBy(fn (PosSaleItemCommission $commission): int => (int) $commission->saleItem->sale->branch_id)
            ->map(function ($group): array {
                $branchName = $group->first()->saleItem->sale->branch?->name;
                $total = $group->sum(fn (PosSaleItemCommission $commission): float => (float) $commission->amount);

                return [
                    'name' => filled($branchName) ? 'Commissions — '.$branchName : 'Commissions',
                    'branch_name' => $branchName ?? '',
                    'amount' => $this->money($total),
                ];
            })
            ->sortBy(fn (array $line): string => mb_strtolower($line['branch_name']))
            ->values();

        if ($lines->isEmpty()) {
            return [$this->commissionLine('Commissions', '0.00')];
        }

        return $lines
            ->map(fn (array $line): array => $this->commissionLine(
                $line['name'],
                $line['amount'],
                $line['branch_name'] !== '' ? $line['branch_name'] : null,
            ))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function commissionLine(string $name, string $amount, ?string $label = null): array
    {
        return $this->earning(
            $name,
            'commission',
            $amount,
            $label === null && $amount === '0.00' ? '0.00' : '1.00',
            $amount,
            $label === null ? null : 'Commissions',
            $label,
        );
    }

    /**
     * @return array{
     *     group: string|null,
     *     label: string|null,
     *     name: string,
     *     basis: string,
     *     rate: string,
     *     unit: string,
     *     daily_rate: string|null,
     *     amount: string
     * }
     */
    private function earning(
        string $name,
        string $basis,
        string $rate,
        string $unit,
        string $amount,
        ?string $group = null,
        ?string $label = null,
    ): array {
        return [
            'group' => $group,
            'label' => $label,
            'name' => $name,
            'basis' => $basis,
            'rate' => $rate,
            'unit' => $unit,
            'daily_rate' => $basis === 'days' ? $rate : null,
            'amount' => $amount,
        ];
    }

    /**
     * @param  Collection<int, Holiday>  $holidays
     * @param  list<int>  $workedIds
     * @param  array<string, true>  $halfDayDates
     */
    private function holidayDayCount(Collection $holidays, array $workedIds, array $halfDayDates): float
    {
        $days = 0.0;

        foreach ($holidays as $holiday) {
            if (! in_array($holiday->id, $workedIds, true)) {
                continue;
            }

            $days += isset($halfDayDates[$holiday->date->toDateString()]) ? 0.5 : 1.0;
        }

        return $days;
    }

    private function daysWorkedWithHolidays(float $days, float $holidayDays): string
    {
        return PayrollCalendar::formatDayCount($days + $holidayDays);
    }

    private function unit(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    private function dailyRate(float $amount, PayBasis $basis): float
    {
        if ($basis === PayBasis::Month) {
            return $amount / self::MONTHLY_WORK_DAYS;
        }

        return $amount;
    }

    private function cents(float $amount): int
    {
        return (int) round(round($amount, 2) * 100);
    }

    private function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function money(float $amount): string
    {
        return $this->fromCents($this->cents($amount));
    }
}
