<?php

namespace App\Http\Controllers;

use App\Exceptions\PayrollAlreadyProcessed;
use App\Models\Employee;
use App\Models\OptionList;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Services\PayrollCalculator;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PayrollController extends Controller
{
    public function index(Request $request): Response
    {
        $requestedYear = $request->integer('year');
        $yearToEnsure = $requestedYear > 0 ? $requestedYear : (int) now()->year;
        $this->ensureKinsenaPeriods($yearToEnsure);

        $years = PayrollPeriod::query()
            ->select('year')
            ->distinct()
            ->orderByDesc('year')
            ->pluck('year')
            ->map(fn ($year) => (int) $year)
            ->values()
            ->all();

        $defaultYear = $years[0] ?? (int) now()->year;
        $year = (int) $request->integer('year', $defaultYear);

        if ($years !== [] && ! in_array($year, $years, true)) {
            $year = $defaultYear;
        }

        $site = $this->site($request);

        $periodModels = PayrollPeriod::query()
            ->with('completedRuns')
            ->where('year', $year)
            ->orderByDesc('month')
            ->orderByDesc('half')
            ->get();

        $siteTotals = $site !== null
            ? $this->siteTotalsForAllSiteRuns($periodModels, $site)
            : collect();

        $periods = $periodModels->map(
            fn (PayrollPeriod $period) => $this->periodRow($period, $site, $siteTotals)
        );

        // Totals count every cutoff with money paid out, including ones where
        // only some sites have been run so far.
        $paid = $periods->filter(fn (array $period) => $period['latest_run'] !== null);
        $completed = $periods->where('status', 'completed');
        $totalNet = $paid->sum(fn (array $period) => (float) $period['latest_run']['net_payroll']);
        $totalGross = $paid->sum(fn (array $period) => (float) $period['latest_run']['total_payroll']);

        return Inertia::render('payroll/index', [
            'filters' => [
                'year' => $year,
                'site' => $site ?? 'all',
            ],
            'sites' => $this->siteOptions(),
            'years' => $years,
            'summary' => [
                'cutoffs' => $periods->count(),
                'completed' => $completed->count(),
                'pending' => $periods->count() - $completed->count(),
                'total_payroll' => round($totalGross, 2),
                'net_payroll' => round($totalNet, 2),
            ],
            'periods' => $periods->values(),
        ]);
    }

    public function run(Request $request, PayrollCalculator $calculator): RedirectResponse
    {
        $request->validate([
            'payroll_period_id' => ['required', 'integer'],
            'site' => ['nullable', 'string', Rule::in(['all', ...OptionList::values('work_location')])],
        ]);

        $period = PayrollPeriod::query()->findOrFail($request->integer('payroll_period_id'));
        $requestedSite = $request->string('site')->toString();
        $site = $requestedSite === '' || $requestedSite === 'all' ? null : $requestedSite;

        try {
            $run = $calculator->run($period, true, $site);
        } catch (PayrollAlreadyProcessed $exception) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $exception->getMessage().' Showing the existing payslips instead.',
            ]);

            return redirect()->route('payroll.show', $exception->run);
        }

        $scope = $site !== null ? " · {$site}" : ' · all sites';

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Payroll processed for {$period->name}{$scope}.",
        ]);

        return redirect()->route('payroll.show', $run);
    }

    public function show(Request $request, PayrollRun $payroll): Response
    {
        // An all-sites run opened from one site shows only that site's slips.
        $requestedSite = $request->string('site')->toString();
        $siteFilter = $payroll->site === null
            && $requestedSite !== ''
            && $requestedSite !== 'all'
            && in_array($requestedSite, OptionList::values('work_location'), true)
                ? $requestedSite
                : null;

        $payroll->load([
            'period',
            'payslips' => fn ($query) => $query->when(
                $siteFilter !== null,
                fn ($q) => $q->whereIn('employee_id', $this->siteEmployeeIds($siteFilter))
            ),
            'payslips.employee',
        ]);

        $slips = $payroll->payslips;
        $totalEarnings = $siteFilter !== null ? (float) $slips->sum('total_earnings') : (float) $payroll->total_payroll;
        $totalDeductions = $siteFilter !== null ? (float) $slips->sum('total_deductions') : (float) $payroll->total_deductions;

        return Inertia::render('payroll/show', [
            'run' => [
                'id' => $payroll->id,
                'period' => $payroll->period?->name,
                'site' => $payroll->site ?? $siteFilter,
                'total_employees' => $siteFilter !== null ? $slips->count() : $payroll->total_employees,
                'total_payroll' => round($totalEarnings, 2),
                'total_deductions' => round($totalDeductions, 2),
                'net_payroll' => $siteFilter !== null
                    ? round($totalEarnings - $totalDeductions, 2)
                    : (float) $payroll->net_payroll,
                'status' => $payroll->status,
                'processed_at' => $payroll->processed_at?->toDateTimeString(),
            ],
            'payslips' => $payroll->payslips->map(fn (Payslip $payslip) => [
                'id' => $payslip->id,
                'employee_name' => $payslip->employee?->full_name,
                'employee_code' => $payslip->employee?->employee_code,
                'position' => $payslip->employee?->position,
                'department' => $payslip->employee?->department,
                'basic_pay' => (float) $payslip->basic_pay,
                'holiday_pay' => (float) $payslip->holiday_pay,
                'sunday_route' => (float) $payslip->sunday_route,
                'overtime_pay' => (float) $payslip->overtime_pay,
                'night_diff_pay' => (float) $payslip->night_diff_pay,
                'unpaid_leave_days' => (int) $payslip->unpaid_leave_days,
                'thirteenth_month' => (float) $payslip->thirteenth_month,
                'late_deduction' => (float) $payslip->late_deduction,
                'undertime_deduction' => (float) $payslip->undertime_deduction,
                'absence_deduction' => (float) $payslip->absence_deduction,
                'absent_days' => (int) $payslip->absent_days,
                'cash_advance_deduction' => (float) $payslip->cash_advance_deduction,
                'sss' => (float) $payslip->sss,
                'philhealth' => (float) $payslip->philhealth,
                'pagibig' => (float) $payslip->pagibig,
                'total_earnings' => (float) $payslip->total_earnings,
                'total_deductions' => (float) $payslip->total_deductions,
                'reimbursement' => (float) $payslip->reimbursement,
                'allowance' => (float) $payslip->allowance,
                'total_adjustments' => (float) $payslip->total_adjustments,
                'net_pay' => (float) $payslip->net_pay,
                'forklift_diesel' => (float) $payslip->forklift_diesel,
                'disbursement_batangas' => (float) $payslip->disbursement_batangas,
                'disbursement_dasma' => (float) $payslip->disbursement_dasma,
                'disbursement_san_pablo' => (float) $payslip->disbursement_san_pablo,
                'disbursement_tayabas' => (float) $payslip->disbursement_tayabas,
                'disbursement_taguig' => (float) $payslip->disbursement_taguig,
                'warehouse_subsidy' => (float) $payslip->warehouse_subsidy,
            ]),
        ]);
    }

    /**
     * One cutoff as seen from the selected site (or from all sites).
     *
     * @return array<string, mixed>
     */
    protected function periodRow(PayrollPeriod $period, ?string $site, ?Collection $siteTotals = null): array
    {
        $allRuns = $period->completedRuns->sortBy('id')->values();

        if ($site !== null) {
            // This site's own run, or an all-sites run that already paid it.
            $runs = $allRuns->filter(fn (PayrollRun $run) => $run->site === $site || $run->site === null)
                ->take(1)
                ->values();
            $status = $runs->isNotEmpty() ? 'completed' : 'open';
            $canRun = $runs->isEmpty();
        } else {
            $runs = $allRuns;
            $status = $runs->isEmpty() ? 'open' : ($period->status === 'completed' ? 'completed' : 'partial');
            // Running "All sites" would pay again anyone already paid by a site run.
            $canRun = $runs->isEmpty();
        }

        return [
            'id' => $period->id,
            'name' => $period->name,
            'year' => (int) $period->year,
            'month' => (int) $period->month,
            'status' => $status,
            'can_run' => $canRun,
            'start_date' => $period->start_date?->toDateString(),
            'end_date' => $period->end_date?->toDateString(),
            'cutoff_date' => $period->cutoff_date?->toDateString(),
            'payday' => $period->payday?->toDateString(),
            'is_thirteenth_month' => (int) ($period->half ?? 1) === PayrollCalculator::THIRTEENTH_MONTH_HALF,
            'thirteenth_installment' => $this->thirteenthInstallment($period),
            'half' => (int) ($period->half ?? 1),
            'type' => $this->periodType($period),
            'runs' => $runs->map(fn (PayrollRun $run) => [
                'id' => $run->id,
                'site' => $run->site,
            ])->all(),
            'latest_run' => $runs->isEmpty() ? null : (
                // An all-sites run viewed from one site: count only that site's slips.
                $site !== null && $runs->first()->site === null
                    ? $this->siteSlice($runs->first(), $siteTotals?->get($runs->first()->id))
                    : $this->runTotals($runs)
            ),
        ];
    }

    /**
     * @param  Collection<int, PayrollRun>  $runs
     * @return array<string, mixed>
     */
    protected function runTotals(Collection $runs): array
    {
        return [
            'id' => $runs->count() === 1 ? $runs->first()->id : null,
            'total_employees' => (int) $runs->sum('total_employees'),
            'total_payroll' => round((float) $runs->sum('total_payroll'), 2),
            'total_deductions' => round((float) $runs->sum('total_deductions'), 2),
            'net_payroll' => round((float) $runs->sum('net_payroll'), 2),
            'status' => 'completed',
            'processed_at' => $runs->max('processed_at')?->toDateTimeString(),
        ];
    }

    /**
     * One site's share of an all-sites run.
     *
     * @param  object{employees: int, earnings: float, deductions: float}|null  $totals
     * @return array<string, mixed>
     */
    protected function siteSlice(PayrollRun $run, ?object $totals): array
    {
        $earnings = (float) ($totals->earnings ?? 0);
        $deductions = (float) ($totals->deductions ?? 0);

        return [
            'id' => $run->id,
            'total_employees' => (int) ($totals->employees ?? 0),
            'total_payroll' => round($earnings, 2),
            'total_deductions' => round($deductions, 2),
            'net_payroll' => round($earnings - $deductions, 2),
            'status' => 'completed',
            'processed_at' => $run->processed_at?->toDateTimeString(),
        ];
    }

    /**
     * Per-run payslip totals for one site's employees, for runs that covered
     * every site at once (made before sites were run separately).
     *
     * @param  Collection<int, PayrollPeriod>  $periods
     * @return Collection<int, object>
     */
    protected function siteTotalsForAllSiteRuns(Collection $periods, string $site): Collection
    {
        $runIds = $periods
            ->flatMap(fn (PayrollPeriod $period) => $period->completedRuns)
            ->filter(fn (PayrollRun $run) => $run->site === null)
            ->pluck('id');

        if ($runIds->isEmpty()) {
            return collect();
        }

        return Payslip::query()
            ->whereIn('payroll_run_id', $runIds)
            ->whereIn('employee_id', $this->siteEmployeeIds($site))
            ->groupBy('payroll_run_id')
            ->selectRaw('payroll_run_id, count(*) as employees, sum(total_earnings) as earnings, sum(total_deductions) as deductions')
            ->get()
            ->keyBy('payroll_run_id')
            ->map(fn (Payslip $row) => (object) [
                'employees' => (int) $row->getAttribute('employees'),
                'earnings' => (float) $row->getAttribute('earnings'),
                'deductions' => (float) $row->getAttribute('deductions'),
            ]);
    }

    protected function siteEmployeeIds(string $site): Builder
    {
        return Employee::query()->withTrashed()->where('work_location', $site)->select('id');
    }

    /**
     * The selected site's value, or null for all sites. Defaults to the
     * first site, like the Manning page.
     */
    protected function site(Request $request): ?string
    {
        $sites = OptionList::values('work_location');
        $requested = $request->string('site')->toString();

        if ($requested === 'all') {
            return null;
        }

        return in_array($requested, $sites, true) ? $requested : ($sites[0] ?? null);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    protected function siteOptions(): array
    {
        return OptionList::query()
            ->category('work_location')
            ->orderBy('sort_order')
            ->get()
            ->map(fn (OptionList $option) => ['value' => $option->value, 'label' => $option->label])
            ->all();
    }

    protected function periodType(PayrollPeriod $period): string
    {
        $half = (int) ($period->half ?? 1);

        if ($half === PayrollCalculator::THIRTEENTH_MONTH_HALF) {
            return (int) $period->month === 6 ? '13th_month_1st' : '13th_month_2nd';
        }

        return $half === 2 ? '2nd_kinsena' : '1st_kinsena';
    }

    protected function thirteenthInstallment(PayrollPeriod $period): ?int
    {
        if ((int) ($period->half ?? 1) !== PayrollCalculator::THIRTEENTH_MONTH_HALF) {
            return null;
        }

        return (int) $period->month === 6 ? 1 : 2;
    }

    protected function ensureKinsenaPeriods(int $year): void
    {
        for ($month = 1; $month <= 12; $month++) {
            foreach ([1, 2] as $half) {
                $monthStart = Carbon::create($year, $month, 1)->startOfDay();
                $monthEnd = $monthStart->copy()->endOfMonth()->startOfDay();

                if ($half === 1) {
                    $start = $monthStart->copy();
                    $end = $monthStart->copy()->day(15);
                    $name = "{$monthStart->format('F Y')} · 1st Kinsena (1–15)";
                } else {
                    $start = $monthStart->copy()->day(16);
                    $end = $monthEnd;
                    $name = "{$monthStart->format('F Y')} · 2nd Kinsena (16–end)";
                }

                PayrollPeriod::query()->updateOrCreate(
                    [
                        'year' => $year,
                        'month' => $month,
                        'half' => $half,
                    ],
                    [
                        'name' => $name,
                        'start_date' => $start->toDateString(),
                        'end_date' => $end->toDateString(),
                        'cutoff_date' => $end->toDateString(),
                        'process_start' => $end->copy()->addDay()->toDateString(),
                        'process_end' => $end->copy()->addDays(3)->toDateString(),
                        'payslip_release' => $end->copy()->addDays(4)->toDateString(),
                        'payday' => $end->copy()->addDays(5)->toDateString(),
                    ]
                );
            }
        }
    }
}
