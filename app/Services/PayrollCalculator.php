<?php

namespace App\Services;

use App\Exceptions\PayrollAlreadyProcessed;
use App\Models\AttendanceRecord;
use App\Models\CashAdvance;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollSetting;
use App\Models\Payslip;
use App\Models\SystemNotification;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PayrollCalculator
{
    /** Special half value for the standalone 13th-month period (not a kinsena cutoff). */
    public const THIRTEENTH_MONTH_HALF = 3;

    public function __construct(
        protected AttendanceResolver $attendanceResolver
    ) {}

    /**
     * @param  string|null  $site  Run only employees at this work location.
     *                             Null runs every site at once.
     */
    public function run(PayrollPeriod $period, bool $syncAttendance = true, ?string $site = null): PayrollRun
    {
        $site = $site !== null && trim($site) !== '' ? trim($site) : null;

        $this->guardAgainstReprocessing($period, $site);

        return DB::transaction(function () use ($period, $syncAttendance, $site) {
            if ($this->isThirteenthMonthPeriod($period)) {
                return $this->runThirteenthMonthPeriod($period, null, $site);
            }

            if ($syncAttendance) {
                $this->attendanceResolver->syncPeriod(
                    $period->start_date,
                    $period->end_date
                );
            }

            $run = PayrollRun::query()->create([
                'payroll_period_id' => $period->id,
                'site' => $site,
                'status' => 'in_progress',
            ]);

            $employees = $this->employeesFor($period, $site);
            $totalPayroll = 0.0;
            $totalDeductions = 0.0;

            foreach ($employees as $employee) {
                $payslip = $this->buildRegularPayslip($run, $employee, $period);
                $totalPayroll += (float) $payslip->total_earnings;
                $totalDeductions += (float) $payslip->total_deductions;
            }

            $run->update([
                'total_employees' => $employees->count(),
                'total_payroll' => round($totalPayroll, 2),
                'total_deductions' => round($totalDeductions, 2),
                'net_payroll' => round($totalPayroll - $totalDeductions, 2),
                'status' => 'completed',
                'processed_at' => now(),
            ]);

            $this->refreshPeriodStatus($period);

            $scope = $site !== null ? " at {$site}" : '';

            SystemNotification::query()->create([
                'title' => 'Payroll processed',
                'message' => "{$period->name} payroll completed for {$employees->count()} employees{$scope}.",
                'type' => 'success',
            ]);

            // December (or Dec 2nd kinsena) creates a separate 13th-month payslip run.
            if (
                PayrollSetting::bool('auto_13th_month')
                && $this->isThirteenthMonthCutoff($period)
            ) {
                $this->ensureThirteenthMonthRun($period, $employees, $site);
            }

            return $run->fresh(['payslips.employee', 'period']);
        });
    }

    /**
     * A cutoff may only be processed once. Re-running would issue a second set
     * of payslips and collect another cash advance instalment.
     *
     * @throws PayrollAlreadyProcessed
     */
    protected function guardAgainstReprocessing(PayrollPeriod $period, ?string $site = null): void
    {
        // A site run clashes with an earlier run of the same site or an
        // all-sites run. An all-sites run clashes with any earlier run,
        // since it would pay those employees again.
        $existing = $period->runs()
            ->where('status', 'completed')
            ->when($site !== null, fn ($query) => $query->where(
                fn ($q) => $q->where('site', $site)->orWhereNull('site')
            ))
            ->latest('id')
            ->first();

        if ($existing) {
            throw new PayrollAlreadyProcessed($period, $existing);
        }
    }

    /**
     * @return Collection<int, Employee>
     */
    protected function employeesFor(PayrollPeriod $period, ?string $site): Collection
    {
        return Employee::query()
            ->forPayrollPeriod($period->start_date)
            ->when($site !== null, fn ($query) => $query->where('work_location', $site))
            ->get();
    }

    /**
     * Sites that have active employees in this cutoff. A cutoff is complete
     * once each of them has been paid (or one all-sites run covered them).
     *
     * @return list<string>
     */
    public function sitesWithEmployees(PayrollPeriod $period): array
    {
        return Employee::query()
            ->forPayrollPeriod($period->start_date)
            ->whereNotNull('work_location')
            ->where('work_location', '!=', '')
            ->distinct()
            ->pluck('work_location')
            ->map(fn ($site) => (string) $site)
            ->values()
            ->all();
    }

    /**
     * completed: every site paid · partial: some sites paid · open: none.
     */
    protected function refreshPeriodStatus(PayrollPeriod $period): void
    {
        $runs = $period->completedRuns()->get(['id', 'site']);

        if ($runs->isEmpty()) {
            return;
        }

        if ($runs->contains(fn (PayrollRun $run) => $run->site === null)) {
            $period->update(['status' => 'completed']);

            return;
        }

        $paidSites = $runs->pluck('site')->all();
        $remaining = array_diff($this->sitesWithEmployees($period), $paidSites);

        $period->update(['status' => $remaining === [] ? 'completed' : 'partial']);
    }

    /**
     * 13th month is split in two: after the June and December 2nd kinsena
     * (16–end). Each release is its own payslip — never combined with salary.
     */
    protected function isThirteenthMonthCutoff(PayrollPeriod $period): bool
    {
        if ($this->isThirteenthMonthPeriod($period)) {
            return false;
        }

        if ((int) ($period->half ?? 1) !== 2) {
            return false;
        }

        return in_array((int) $period->month, [6, 12], true);
    }

    public function isThirteenthMonthPeriod(PayrollPeriod $period): bool
    {
        return (int) ($period->half ?? 1) === self::THIRTEENTH_MONTH_HALF;
    }

    /**
     * @param  Collection<int, Employee>  $employees
     */
    protected function ensureThirteenthMonthRun(
        PayrollPeriod $sourcePeriod,
        Collection $employees,
        ?string $site = null
    ): PayrollRun {
        $thirteenthPeriod = $this->resolveThirteenthMonthPeriod($sourcePeriod);

        return $this->runThirteenthMonthPeriod($thirteenthPeriod, $employees, $site);
    }

    protected function resolveThirteenthMonthPeriod(PayrollPeriod $sourcePeriod): PayrollPeriod
    {
        $year = (int) $sourcePeriod->year;
        $month = (int) $sourcePeriod->month;
        $end = $sourcePeriod->end_date?->toDateString() ?? "{$year}-12-31";
        $label = match ($month) {
            6 => '13th Month Pay (1st half · June)',
            12 => '13th Month Pay (2nd half · December)',
            default => '13th Month Pay',
        };

        return PayrollPeriod::query()->updateOrCreate(
            [
                'year' => $year,
                'month' => $month,
                'half' => self::THIRTEENTH_MONTH_HALF,
            ],
            [
                'name' => "{$year} {$label}",
                'start_date' => $end,
                'end_date' => $end,
                'cutoff_date' => $end,
                'process_start' => $end,
                'process_end' => $end,
                'payslip_release' => $end,
                'payday' => $end,
            ]
        );
    }

    /**
     * @param  Collection<int, Employee>|null  $employees
     */
    protected function runThirteenthMonthPeriod(
        PayrollPeriod $period,
        ?Collection $employees = null,
        ?string $site = null
    ): PayrollRun {
        $employees ??= $this->employeesFor($period, $site);

        $run = PayrollRun::query()->create([
            'payroll_period_id' => $period->id,
            'site' => $site,
            'status' => 'in_progress',
        ]);

        $totalPayroll = 0.0;
        $totalDeductions = 0.0;

        foreach ($employees as $employee) {
            $payslip = $this->buildThirteenthMonthPayslip($run, $employee, (int) $period->year);
            $totalPayroll += (float) $payslip->total_earnings;
            $totalDeductions += (float) $payslip->total_deductions;
        }

        $run->update([
            'total_employees' => $employees->count(),
            'total_payroll' => round($totalPayroll, 2),
            'total_deductions' => round($totalDeductions, 2),
            'net_payroll' => round($totalPayroll - $totalDeductions, 2),
            'status' => 'completed',
            'processed_at' => now(),
        ]);

        $this->refreshPeriodStatus($period);

        SystemNotification::query()->create([
            'title' => '13th month processed',
            'message' => "{$period->name} issued as a separate payslip for {$employees->count()} employees.",
            'type' => 'success',
        ]);

        return $run->fresh(['payslips.employee', 'period']);
    }

    protected function buildRegularPayslip(
        PayrollRun $run,
        Employee $employee,
        PayrollPeriod $period
    ): Payslip {
        $attendance = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('work_date', [$period->start_date, $period->end_date])
            ->get();

        $holidayPay = (float) $attendance->sum('holiday_pay');
        $sundayRoute = (float) $attendance->sum('sunday_pay');
        $overtimePay = (float) $attendance->sum('ot_pay');
        $nightDiffPay = (float) $attendance->sum('night_diff_pay');
        $lateDeduction = (float) $attendance->sum('late_deduction');
        $undertimeDeduction = (float) $attendance->sum('undertime_deduction');

        if ($this->isDailyPaid($employee)) {
            // Paid per day: a day not worked is simply not paid, so there is
            // no separate absence deduction.
            $daily = $this->dailyBasicPay($employee, $period, $attendance);
            $basicPay = $daily['amount'];
            $absence = ['days' => $daily['absent'], 'amount' => 0.0, 'unpaid_leave' => $daily['unpaid_leave']];
        } else {
            $basicPay = $this->periodBasicPay($employee, $period);
            $absence = $this->absenceDeduction($employee, $period, $basicPay, $attendance);
        }

        // Time-based deductions can never take more than the basic left after
        // absences — you cannot lose more time than you were paid for.
        $timeBudget = max(0.0, round($basicPay - $absence['amount'], 2));
        $timeDeductions = round($lateDeduction + $undertimeDeduction, 2);

        if ($timeDeductions > $timeBudget) {
            // Trim the later line first so the printed lines still add up.
            $undertimeDeduction = max(0.0, round($timeBudget - $lateDeduction, 2));
            $lateDeduction = min($lateDeduction, $timeBudget);
            $timeDeductions = round($lateDeduction + $undertimeDeduction, 2);
        }

        // Contributions are based on the full monthly basic — a single absent
        // day does not change an employee's contribution bracket.
        $gov = $this->governmentBenefits($employee, $period);

        $totalEarnings = round(
            $basicPay + $holidayPay + $sundayRoute + $overtimePay + $nightDiffPay,
            2
        );

        // ...but nothing can be withheld from pay that was never earned, so
        // trim the contributions to whatever the payslip can actually bear.
        $gov = $this->capContributions(
            $gov,
            max(0.0, round($totalEarnings - $timeDeductions - $absence['amount'], 2))
        );

        // Mandatory deductions come first; the cash advance may only take what
        // is left, so a payslip can never go negative. Anything it cannot
        // collect this run stays on the balance for the next one.
        $mandatory = round(
            $timeDeductions
            + $absence['amount']
            + $gov['sss']
            + $gov['philhealth']
            + $gov['pagibig'],
            2
        );

        $collectible = max(0.0, round($totalEarnings - $mandatory, 2));
        $cashAdvanceDeduction = $this->deductCashAdvance($employee, $period, $collectible);

        $totalDeductions = round($mandatory + $cashAdvanceDeduction, 2);

        return Payslip::query()->create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'basic_pay' => $basicPay,
            'absent_days' => $absence['days'],
            'unpaid_leave_days' => $absence['unpaid_leave'],
            'holiday_pay' => $holidayPay,
            'sunday_route' => $sundayRoute,
            'overtime_pay' => $overtimePay,
            'night_diff_pay' => $nightDiffPay,
            'thirteenth_month' => 0,
            'late_deduction' => $lateDeduction,
            'undertime_deduction' => $undertimeDeduction,
            'absence_deduction' => $absence['amount'],
            'cash_advance_deduction' => $cashAdvanceDeduction,
            'sss' => $gov['sss'],
            'philhealth' => $gov['philhealth'],
            'pagibig' => $gov['pagibig'],
            'total_earnings' => $totalEarnings,
            'total_deductions' => $totalDeductions,
            'net_pay' => round($totalEarnings - $totalDeductions, 2),
        ]);
    }

    protected function buildThirteenthMonthPayslip(
        PayrollRun $run,
        Employee $employee,
        int $year
    ): Payslip {
        $thirteenthMonth = $this->computeThirteenthMonth($employee, $year);

        return Payslip::query()->create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'basic_pay' => 0,
            'absent_days' => 0,
            'holiday_pay' => 0,
            'sunday_route' => 0,
            'overtime_pay' => 0,
            'thirteenth_month' => $thirteenthMonth,
            'late_deduction' => 0,
            'undertime_deduction' => 0,
            'absence_deduction' => 0,
            'cash_advance_deduction' => 0,
            'sss' => 0,
            'philhealth' => 0,
            'pagibig' => 0,
            'total_earnings' => $thirteenthMonth,
            'total_deductions' => 0,
            'net_pay' => $thirteenthMonth,
        ]);
    }

    /**
     * Kinsenas: half of monthly basic per cutoff (1–15 and 16–end).
     */
    /**
     * Half-month basic pay, prorated when the employee left mid-period.
     *
     * Someone who worked 10 days of a 15-day period earns 10/15 of the basic.
     */
    /**
     * Daily- and hourly-rated staff are paid per day, like the site payroll
     * sheets: day rate (hourly rate × 8 for hourly staff) × days paid.
     */
    protected function isDailyPaid(Employee $employee): bool
    {
        return $employee->isPaidPerDay();
    }

    /**
     * Basic pay of a daily-rated employee for a cutoff: daily rate × (days
     * worked, any day of the week + paid leave days + regular holidays not
     * worked, which the law pays at 100%). Special holidays not worked are
     * unpaid ("no work, no pay"). A worked holiday is one day here plus its
     * premium on the holiday pay line.
     *
     * @param  Collection<int, AttendanceRecord>  $attendance
     * @return array{amount: float, days: int, absent: int, unpaid_leave: int}
     */
    protected function dailyBasicPay(Employee $employee, PayrollPeriod $period, Collection $attendance): array
    {
        $summary = AttendancePeriodSummary::build($employee, $period->start_date, $period->end_date, $attendance);

        $workedDates = $attendance
            ->where('is_incomplete', false)
            ->map(fn (AttendanceRecord $record) => $record->work_date->toDateString())
            ->unique();

        $unworkedRegularHolidays = Holiday::mapForPeriod($period->start_date, $period->end_date, $employee->work_location)
            ->filter(fn (Holiday $holiday, string $date) => $holiday->type === 'regular'
                && ! $workedDates->contains($date)
                && ! Carbon::parse($date)->isSunday()
                && ($employee->last_working_day === null || Carbon::parse($date)->lte($employee->last_working_day)))
            ->count();

        $days = $workedDates->count() + $summary['leave'] + $unworkedRegularHolidays;

        return [
            'amount' => round($employee->dailyRate() * $days, 2),
            'days' => $days,
            'absent' => $summary['absent'],
            'unpaid_leave' => $summary['unpaidLeave'],
        ];
    }

    protected function periodBasicPay(Employee $employee, PayrollPeriod $period): float
    {
        // Half a month per cutoff (a weekly salary is converted to its monthly equivalent).
        $basic = $employee->monthlyRate() / 2;

        if (! $employee->leftDuring($period->end_date)) {
            return round($basic, 2);
        }

        $totalDays = $period->start_date->diffInDays($period->end_date) + 1;
        $workedDays = $period->start_date->diffInDays($employee->last_working_day) + 1;
        $workedDays = max(0, min($workedDays, $totalDays));

        return round($basic * $workedDays / $totalDays, 2);
    }

    /**
     * Deduct a day's pay for every scheduled working day the employee did not
     * work. Basic pay is a flat half-month figure, so a day is worth
     * basicPay / scheduled working days in the cutoff.
     *
     * Scheduled days are Mon–Sat excluding Sundays and holidays. A day counts
     * as worked only when it has a usable attendance record — a day flagged
     * incomplete (a missing punch) is not proof of work until HR corrects it.
     *
     * A day the employee's `schedules` entry marks as a rest day, leave, or
     * business trip is likewise not a scheduled working day, even outside
     * Sundays/holidays.
     *
     * @param  Collection<int, AttendanceRecord>  $attendance
     * @return array{days: int, amount: float, unpaid_leave: int}
     */
    protected function absenceDeduction(
        Employee $employee,
        PayrollPeriod $period,
        float $basicPay,
        Collection $attendance
    ): array {
        if ($basicPay <= 0) {
            return ['days' => 0, 'amount' => 0.0, 'unpaid_leave' => 0];
        }

        $summary = AttendancePeriodSummary::build(
            $employee,
            $period->start_date,
            $period->end_date,
            $attendance
        );
        $scheduled = $summary['scheduled'];
        $absent = $summary['absent'];

        if ($scheduled === 0 || $absent === 0) {
            return ['days' => 0, 'amount' => 0.0, 'unpaid_leave' => $summary['unpaidLeave']];
        }

        // Never deduct more than the basic pay itself. Leave taken past the
        // yearly paid-leave limit is already counted among the absent days.
        $amount = min($basicPay, round($basicPay / $scheduled * $absent, 2));

        return ['days' => $absent, 'amount' => $amount, 'unpaid_leave' => $summary['unpaidLeave']];
    }

    /**
     * PH 13th month = (total basic salary earned in the calendar year) / 12.
     * Sums regular payslips only (excludes the 13th-month slip itself).
     */
    protected function computeThirteenthMonth(Employee $employee, int $year): float
    {
        $divisor = max(1, PayrollSetting::int('thirteenth_month_divisor'));

        $totalBasic = (float) Payslip::query()
            ->where('employee_id', $employee->id)
            ->whereHas('payrollRun', fn ($query) => $query->where('status', 'completed'))
            ->whereHas('payrollRun.period', function ($query) use ($year) {
                $query->where('year', $year)
                    ->where('half', '!=', self::THIRTEENTH_MONTH_HALF);
            })
            ->sum('basic_pay');

        $entitlement = round($totalBasic / $divisor, 2);

        // The 13th month may be released in instalments (commonly half at
        // mid-year, the rest in December). Each payout settles whatever is
        // still owed, so the year always totals the full entitlement.
        $alreadyPaid = (float) Payslip::query()
            ->where('employee_id', $employee->id)
            ->whereHas('payrollRun', fn ($query) => $query->where('status', 'completed'))
            ->whereHas('payrollRun.period', function ($query) use ($year) {
                $query->where('year', $year)
                    ->where('half', self::THIRTEENTH_MONTH_HALF);
            })
            ->sum('thirteenth_month');

        return max(0.0, round($entitlement - $alreadyPaid, 2));
    }

    /**
     * Only an advance whose "start deducting" cutoff has arrived is collected,
     * so HR can release an advance today and choose which payroll takes it.
     *
     * @param  float  $collectible  Pay left after mandatory deductions. The
     *                              advance may not take more than this.
     */
    protected function deductCashAdvance(Employee $employee, PayrollPeriod $period, float $collectible): float
    {
        if (! PayrollSetting::bool('cash_advance_auto_deduct') || $collectible <= 0) {
            return 0.0;
        }

        $advance = CashAdvance::query()
            ->where('employee_id', $employee->id)
            ->active()
            ->dueIn($period)
            ->orderBy('released_at')
            ->first();

        if (! $advance) {
            return 0.0;
        }

        // Per-advance instalment if one was set, otherwise the settings default,
        // capped by the balance and by what this payslip can actually afford.
        $deduction = min(
            (float) $advance->balance,
            $advance->instalmentPerPayroll(),
            $collectible
        );
        $newBalance = round((float) $advance->balance - $deduction, 2);

        $advance->update([
            'balance' => $newBalance,
            'status' => $newBalance <= 0 ? 'paid' : 'active',
        ]);

        return $deduction;
    }

    /**
     * Reduce contributions so their total fits the pay available, trimming the
     * flat Pag-IBIG first and SSS last. Without this a period with no earnings
     * would still withhold and drive the payslip negative.
     *
     * @param  array{sss: float, philhealth: float, pagibig: float}  $gov
     * @return array{sss: float, philhealth: float, pagibig: float}
     */
    protected function capContributions(array $gov, float $available): array
    {
        $total = round($gov['sss'] + $gov['philhealth'] + $gov['pagibig'], 2);

        if ($total <= $available) {
            return $gov;
        }

        foreach (['pagibig', 'philhealth', 'sss'] as $key) {
            $excess = round($total - $available, 2);

            if ($excess <= 0) {
                break;
            }

            $trim = min($gov[$key], $excess);
            $gov[$key] = round($gov[$key] - $trim, 2);
            $total = round($total - $trim, 2);
        }

        return $gov;
    }

    /**
     * Statutory contributions are computed on the employee's full monthly
     * basic salary (brackets are defined per month, not per cutoff). Payroll
     * Settings decide which kinsena collects each one: split evenly across
     * both, or the whole month on the 1st (1–15) or the 2nd (16–end) cutoff.
     *
     * @return array{sss: float, philhealth: float, pagibig: float}
     */
    protected function governmentBenefits(Employee $employee, PayrollPeriod $period): array
    {
        // Monthly equivalent for any salary type (daily rate × 26 working
        // days for daily staff — the usual factor for a six-day work week).
        $monthlyBasic = $employee->monthlyRate();
        $half = (int) ($period->half ?? 1);

        return [
            'sss' => $this->shareForCutoff($this->sssEmployeeShare($monthlyBasic), 'sss_deduct_on', $half),
            'philhealth' => $this->shareForCutoff($this->philhealthEmployeeShare($monthlyBasic), 'philhealth_deduct_on', $half),
            'pagibig' => $this->shareForCutoff($this->pagibigEmployeeShare($monthlyBasic), 'pagibig_deduct_on', $half),
        ];
    }

    /**
     * How much of a monthly contribution this kinsena withholds.
     *
     * @param  string  $settingKey  One of the *_deduct_on settings:
     *                              split | first | second.
     */
    protected function shareForCutoff(float $monthly, string $settingKey, int $half): float
    {
        return match (PayrollSetting::contributionSchedule($settingKey)) {
            'first' => $half === 1 ? round($monthly, 2) : 0.0,
            'second' => $half === 2 ? round($monthly, 2) : 0.0,
            default => round($monthly / 2, 2),
        };
    }

    /**
     * SSS employee share (RA 11199 / SSS Circular 2025-006, effective Jan 2025):
     * sss_employee_rate% (default 5%) of the Monthly Salary Credit (MSC).
     *
     * The MSC is the monthly compensation rounded to the nearest ₱500,
     * floored at ₱5,000 and capped at ₱35,000 — e.g. ₱15,000 comp → MSC
     * ₱15,000; ₱4,000 comp → MSC ₱5,000 (floor); ₱40,000 comp → MSC ₱35,000
     * (cap). Amounts above MSC ₱20,000 are credited to WISP (the mandatory
     * provident fund) but are still withheld at the same 5% employee rate,
     * so the total employee deduction formula does not change.
     */
    protected function sssEmployeeShare(float $monthlyCompensation): float
    {
        $msc = min(35000.0, max(5000.0, round($monthlyCompensation / 500) * 500));

        return round($msc * PayrollSetting::float('sss_employee_rate') / 100, 2);
    }

    /**
     * PhilHealth employee share (Universal Health Care Act, premium rate
     * frozen at 5% total since 2024): philhealth_employee_rate% (default 2.5%) of monthly basic salary, using a
     * salary floor of ₱10,000 and a ceiling of ₱100,000.
     */
    protected function philhealthEmployeeShare(float $monthlyCompensation): float
    {
        $base = min(100000.0, max(10000.0, $monthlyCompensation));

        return round($base * PayrollSetting::float('philhealth_employee_rate') / 100, 2);
    }

    /**
     * Pag-IBIG (HDMF Circular 460) employee share: pagibig_low_income_rate% (default 1%) of monthly compensation
     * up to ₱1,500, otherwise pagibig_employee_rate% (default 2%). The compensation used in the computation is
     * itself capped at ₱10,000, so the maximum employee share is ₱200/month
     * for anyone earning ₱10,000/month or more.
     */
    protected function pagibigEmployeeShare(float $monthlyCompensation): float
    {
        $base = min($monthlyCompensation, 10000.0);
        $rate = PayrollSetting::float(
            $monthlyCompensation <= 1500.0 ? 'pagibig_low_income_rate' : 'pagibig_employee_rate',
        ) / 100;

        return round($base * $rate, 2);
    }
}
