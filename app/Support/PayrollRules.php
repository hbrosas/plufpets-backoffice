<?php

namespace App\Support;

use App\Enums\HolidayPayType;
use App\Enums\PayrollFilingStatus;
use App\Enums\PayrollFilingType;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\PayrollFiling;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PayrollRules
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function prepare(array $input): array
    {
        $ids = $input['worked_holiday_ids'] ?? [];

        if (! is_array($ids)) {
            $ids = ($ids === '' || $ids === null) ? [] : [$ids];
        }

        $input['worked_holiday_ids'] = array_values($ids);
        $input['deduct_government'] = filter_var($input['deduct_government'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $input['overnight_nights'] = ($input['overnight_nights'] ?? '') === '' ? '0' : $input['overnight_nights'];
        $input['adjustments'] = self::adjustments($input['adjustments'] ?? []);

        if (array_key_exists('holiday_pays', $input)) {
            $input['holiday_pays'] = self::holidayPays($input['holiday_pays']);
        }

        return $input;
    }

    /**
     * @return list<array{id: int, pay_type: string, percent: mixed}>
     */
    public static function holidayPays(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $prepared = [];

        foreach ($rows as $key => $row) {
            if (! is_array($row)) {
                $prepared[] = [
                    'id' => is_numeric($key) ? (int) $key : 0,
                    'pay_type' => is_string($row) || is_numeric($row) ? (string) $row : '',
                    'percent' => null,
                ];

                continue;
            }

            $percent = $row['percent'] ?? null;
            $percent = ($percent === '' || $percent === null) ? null : $percent;

            $prepared[] = [
                'id' => (int) ($row['id'] ?? (is_numeric($key) ? $key : 0)),
                'pay_type' => (string) ($row['pay_type'] ?? ''),
                'percent' => $percent,
            ];
        }

        return $prepared;
    }

    /**
     * @return list<array{name: string, side: string, amount: mixed}>
     */
    private static function adjustments(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $prepared = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                $prepared[] = ['name' => '', 'side' => 'earning', 'amount' => null];

                continue;
            }

            $name = trim((string) ($row['name'] ?? ''));
            $amount = $row['amount'] ?? null;
            $amount = ($amount === '' || $amount === null) ? null : $amount;

            if ($name === '' && $amount === null) {
                continue;
            }

            $prepared[] = [
                'name' => $name,
                'side' => (string) ($row['side'] ?? ''),
                'amount' => $amount,
            ];
        }

        return $prepared;
    }

    /**
     * @return array<string, mixed>
     */
    public static function for(): array
    {
        return [
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'days_worked' => ['required', 'numeric', 'min:0', 'max:31', 'decimal:0,2'],
            'late_hours' => ['required', 'numeric', 'min:0', 'max:744', 'decimal:0,2'],
            'overtime_hours' => ['required', 'numeric', 'min:0', 'max:744', 'decimal:0,2'],
            'overnight_nights' => ['required', 'integer', 'min:0', 'max:31'],
            'deduct_government' => ['required', 'boolean'],
            'worked_holiday_ids' => ['present', 'array'],
            'worked_holiday_ids.*' => ['integer', 'distinct', 'exists:holidays,id'],
            'holiday_pays' => ['sometimes', 'array'],
            'holiday_pays.*.id' => ['required', 'integer', 'distinct', 'exists:holidays,id'],
            'holiday_pays.*.pay_type' => ['required', Rule::enum(HolidayPayType::class)],
            'holiday_pays.*.percent' => ['nullable', 'required_if:holiday_pays.*.pay_type,'.HolidayPayType::Custom->value, 'numeric', 'min:0', 'max:1000', 'decimal:0,2'],
            'adjustments' => ['present', 'array', 'max:20'],
            'adjustments.*.name' => ['required', 'string', 'max:255'],
            'adjustments.*.side' => ['required', Rule::in(['earning', 'deduction'])],
            'adjustments.*.amount' => ['required', 'numeric', 'min:0.01', 'decimal:0,2', 'max:9999999.99'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'period_start.required' => 'Enter the payroll start date.',
            'period_start.date' => 'Enter the payroll start date.',
            'period_end.required' => 'Enter the payroll end date.',
            'period_end.date' => 'Enter the payroll end date.',
            'period_end.after_or_equal' => 'The end date must be on or after the start date.',
            'days_worked.required' => 'Enter the number of days worked.',
            'days_worked.numeric' => 'Enter the number of days worked.',
            'days_worked.min' => 'Days worked cannot be negative.',
            'days_worked.max' => 'Days worked cannot be more than 31.',
            'days_worked.decimal' => 'Days worked can have at most 2 decimal places.',
            'late_hours.required' => 'Enter late hours.',
            'late_hours.numeric' => 'Enter late hours.',
            'late_hours.min' => 'Late hours cannot be negative.',
            'late_hours.max' => 'Late hours cannot be more than 744.',
            'late_hours.decimal' => 'Late hours can have at most 2 decimal places.',
            'overtime_hours.required' => 'Enter overtime hours.',
            'overtime_hours.numeric' => 'Enter overtime hours.',
            'overtime_hours.min' => 'Overtime hours cannot be negative.',
            'overtime_hours.max' => 'Overtime hours cannot be more than 744.',
            'overtime_hours.decimal' => 'Overtime hours can have at most 2 decimal places.',
            'overnight_nights.required' => 'Enter overnight nights.',
            'overnight_nights.integer' => 'Enter overnight nights as a whole number.',
            'overnight_nights.min' => 'Overnight nights cannot be negative.',
            'overnight_nights.max' => 'Overnight nights cannot be more than 31.',
            'worked_holiday_ids.*.exists' => 'Choose a holiday on the calendar.',
            'worked_holiday_ids.*.distinct' => 'Each holiday can only be marked once.',
            'holiday_pays.*.id.required' => 'Choose a holiday on the calendar.',
            'holiday_pays.*.id.exists' => 'Choose a holiday on the calendar.',
            'holiday_pays.*.id.distinct' => 'Each holiday can only have one pay type.',
            'holiday_pays.*.pay_type.required' => 'Choose a holiday pay type.',
            'holiday_pays.*.pay_type.enum' => 'Choose a holiday pay type.',
            'holiday_pays.*.percent.required_if' => 'Enter the custom holiday pay percent.',
            'holiday_pays.*.percent.numeric' => 'Enter the custom holiday pay percent.',
            'holiday_pays.*.percent.min' => 'Holiday pay cannot be negative.',
            'holiday_pays.*.percent.max' => 'Holiday pay cannot be more than 1000%.',
            'holiday_pays.*.percent.decimal' => 'Holiday pay can have at most 2 decimal places.',
            'adjustments.max' => 'A payroll can have at most 20 one-time items.',
            'adjustments.*.name.required' => 'Enter a name for the one-time item.',
            'adjustments.*.side.required' => 'Choose earning or deduction.',
            'adjustments.*.side.in' => 'Choose earning or deduction.',
            'adjustments.*.amount.required' => 'Enter an amount for the one-time item.',
            'adjustments.*.amount.numeric' => 'Enter an amount for the one-time item.',
            'adjustments.*.amount.min' => 'Enter an amount greater than zero.',
            'adjustments.*.amount.decimal' => 'A one-time amount can have at most 2 decimal places.',
        ];
    }

    public static function after(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['period_start', 'period_end', 'days_worked', 'overnight_nights', 'worked_holiday_ids', 'holiday_pays'])) {
            return;
        }

        $data = $validator->getData();
        $start = Carbon::parse($data['period_start'])->startOfDay();
        $end = Carbon::parse($data['period_end'])->startOfDay();
        $span = (int) $start->diffInDays($end) + 1;

        if ($span > 31) {
            $validator->errors()->add('period_end', 'A payroll period cannot be longer than 31 days.');

            return;
        }

        if ((float) $data['days_worked'] > $span) {
            $validator->errors()->add('days_worked', 'Days worked cannot be more than the days in this payroll period.');
        }

        if ((int) $data['overnight_nights'] > $span) {
            $validator->errors()->add('overnight_nights', 'Overnight nights cannot be more than the days in this payroll period.');
        }

        $ids = array_map(intval(...), $data['worked_holiday_ids'] ?? []);

        if ($ids !== []) {
            $outside = Holiday::query()
                ->whereIn('id', $ids)
                ->where(function ($query) use ($start, $end): void {
                    $query->whereDate('date', '<', $start->toDateString())
                        ->orWhereDate('date', '>', $end->toDateString());
                })
                ->exists();

            if ($outside) {
                $validator->errors()->add('worked_holiday_ids', 'Choose a holiday inside this payroll period.');
            }
        }

        foreach ($data['holiday_pays'] ?? [] as $index => $pay) {
            if (is_array($pay)
                && ($pay['pay_type'] ?? '') === HolidayPayType::Custom->value
                && ($pay['percent'] === null || $pay['percent'] === '')) {
                $validator->errors()->add("holiday_pays.$index.percent", 'Enter the custom holiday pay percent.');
            }
        }

        self::assertHolidayPaysInPeriod($validator, $data['holiday_pays'] ?? null, $start, $end, 'holiday_pays');
    }

    private static function assertHolidayPaysInPeriod(Validator $validator, mixed $rows, Carbon $start, Carbon $end, string $key): void
    {
        if (! is_array($rows) || $rows === []) {
            return;
        }

        $ids = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $ids[] = (int) ($row['id'] ?? 0);
            }
        }

        $ids = array_values(array_filter($ids));

        if ($ids === []) {
            return;
        }

        $outside = Holiday::query()
            ->whereIn('id', $ids)
            ->where(function ($query) use ($start, $end): void {
                $query->whereDate('date', '<', $start->toDateString())
                    ->orWhereDate('date', '>', $end->toDateString());
            })
            ->exists();

        if ($outside) {
            $validator->errors()->add($key, 'Choose a holiday inside this payroll period.');
        }
    }

    public static function afterSelection(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['period_start', 'period_end', 'employee_ids'])) {
            return;
        }

        $data = $validator->getData();
        $start = Carbon::parse($data['period_start'])->startOfDay();
        $end = Carbon::parse($data['period_end'])->startOfDay();

        if ((int) $start->diffInDays($end) + 1 > 31) {
            $validator->errors()->add('period_end', 'A payroll period cannot be longer than 31 days.');

            return;
        }

        $ids = array_map(intval(...), $data['employee_ids'] ?? []);
        $eligible = self::eligibleIds($ids);

        if (count($eligible) !== count($ids)) {
            $validator->errors()->add('employee_ids', 'Choose active employees with a pay record.');
        }
    }

    public static function afterRun(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['period_start', 'period_end', 'employees'])) {
            return;
        }

        $data = $validator->getData();
        $start = Carbon::parse($data['period_start'])->startOfDay();
        $end = Carbon::parse($data['period_end'])->startOfDay();
        $span = (int) $start->diffInDays($end) + 1;

        if ($span > 31) {
            $validator->errors()->add('period_end', 'A payroll period cannot be longer than 31 days.');

            return;
        }

        $rows = is_array($data['employees'] ?? null) ? $data['employees'] : [];
        $ids = [];
        $holidayIds = [];
        $cashAdvanceIds = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $ids[] = (int) ($row['id'] ?? 0);

            foreach ($row['worked_holiday_ids'] ?? [] as $id) {
                $holidayIds[] = (int) $id;
            }

            foreach ($row['cash_advance_ids'] ?? [] as $id) {
                $cashAdvanceIds[] = (int) $id;
            }
        }

        $eligible = self::eligibleIds($ids);
        $outside = $holidayIds === []
            ? []
            : Holiday::query()
                ->whereIn('id', array_values(array_unique($holidayIds)))
                ->where(function ($query) use ($start, $end): void {
                    $query->whereDate('date', '<', $start->toDateString())
                        ->orWhereDate('date', '>', $end->toDateString());
                })
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
        $openCashAdvances = $cashAdvanceIds === []
            ? collect()
            : PayrollFiling::query()
                ->whereKey(array_values(array_unique($cashAdvanceIds)))
                ->where('type', PayrollFilingType::CashAdvance)
                ->where('status', PayrollFilingStatus::Approved)
                ->whereNull('deducted_payroll_id')
                ->get()
                ->keyBy('id');

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            if (! in_array((int) ($row['id'] ?? 0), $eligible, true)) {
                $validator->errors()->add("employees.$index.id", 'Choose an active employee with a pay record.');

                continue;
            }

            if (! $validator->errors()->has("employees.$index.days_worked") && (float) ($row['days_worked'] ?? 0) > $span) {
                $validator->errors()->add("employees.$index.days_worked", 'Days worked cannot be more than the days in this payroll period.');
            }

            if (! $validator->errors()->has("employees.$index.overnight_nights") && (int) ($row['overnight_nights'] ?? 0) > $span) {
                $validator->errors()->add("employees.$index.overnight_nights", 'Overnight nights cannot be more than the days in this payroll period.');
            }

            $chosen = array_map(intval(...), $row['worked_holiday_ids'] ?? []);

            if (count($chosen) !== count(array_unique($chosen))) {
                $validator->errors()->add("employees.$index.worked_holiday_ids", 'Each holiday can only be marked once.');
            }

            $workedDates = $row['worked_dates'] ?? null;

            if (is_array($workedDates) && ! $validator->errors()->has("employees.$index.worked_dates") && count($workedDates) !== count(array_unique($workedDates))) {
                $validator->errors()->add("employees.$index.worked_dates", 'Choose each day once.');
            }

            $halfDayDates = $row['half_day_dates'] ?? null;

            if (is_array($halfDayDates) && ! $validator->errors()->has("employees.$index.half_day_dates")) {
                if (count($halfDayDates) !== count(array_unique($halfDayDates))) {
                    $validator->errors()->add("employees.$index.half_day_dates", 'Choose each half day once.');
                } elseif (is_array($workedDates)) {
                    $worked = array_fill_keys($workedDates, true);

                    foreach ($halfDayDates as $date) {
                        if (! isset($worked[$date])) {
                            $validator->errors()->add("employees.$index.half_day_dates", 'Mark a half day as a worked day.');

                            break;
                        }
                    }
                }
            }

            if (array_intersect($chosen, $outside) !== []) {
                $validator->errors()->add("employees.$index.worked_holiday_ids", 'Choose a holiday inside this payroll period.');
            }

            if (array_key_exists('holiday_pays', $row) && ! $validator->errors()->has("employees.$index.holiday_pays")) {
                $payIds = [];

                foreach ($row['holiday_pays'] as $payIndex => $pay) {
                    if (! is_array($pay)) {
                        continue;
                    }

                    $payIds[] = (int) ($pay['id'] ?? 0);

                    if (($pay['pay_type'] ?? '') === HolidayPayType::Custom->value
                        && ($pay['percent'] === null || $pay['percent'] === '')) {
                        $validator->errors()->add(
                            "employees.$index.holiday_pays.$payIndex.percent",
                            'Enter the custom holiday pay percent.',
                        );
                    }
                }

                if (count($payIds) !== count(array_unique($payIds))) {
                    $validator->errors()->add("employees.$index.holiday_pays", 'Each holiday can only have one pay type.');
                } else {
                    self::assertHolidayPaysInPeriod(
                        $validator,
                        $row['holiday_pays'],
                        $start,
                        $end,
                        "employees.$index.holiday_pays",
                    );
                }
            }

            if (! array_key_exists('cash_advance_ids', $row) || $validator->errors()->has("employees.$index.cash_advance_ids")) {
                continue;
            }

            $chosenAdvances = array_map(intval(...), $row['cash_advance_ids']);

            if (count($chosenAdvances) !== count(array_unique($chosenAdvances))) {
                $validator->errors()->add("employees.$index.cash_advance_ids", 'Each cash advance can only be selected once.');

                continue;
            }

            foreach ($chosenAdvances as $advanceId) {
                $advance = $openCashAdvances->get($advanceId);

                if (! $advance instanceof PayrollFiling
                    || (int) $advance->employee_id !== (int) ($row['id'] ?? 0)
                    || $advance->starts_on->toDateString() > $end->toDateString()) {
                    $validator->errors()->add("employees.$index.cash_advance_ids", 'Choose an open cash advance for this employee.');

                    break;
                }
            }
        }
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function eligibleIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Employee::query()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->whereHas('profile')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
