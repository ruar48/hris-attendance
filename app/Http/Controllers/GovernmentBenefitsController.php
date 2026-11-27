<?php

namespace App\Http\Controllers;

use App\Models\PayrollPeriod;
use App\Models\PayrollSetting;
use App\Services\PayrollCalculator;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class GovernmentBenefitsController extends Controller
{
    public function index(Request $request): Response
    {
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

        $periods = PayrollPeriod::query()
            ->with(['completedRuns.payslips'])
            ->where('year', $year)
            ->where('half', '!=', PayrollCalculator::THIRTEENTH_MONTH_HALF)
            ->orderByDesc('month')
            ->orderByDesc('half')
            ->get()
            ->map(function (PayrollPeriod $period) {
                // Sites may be run separately, so a cutoff can have several runs.
                $payslips = $period->completedRuns->flatMap->payslips;

                $sss = (float) $payslips->sum('sss');
                $philhealth = (float) $payslips->sum('philhealth');
                $pagibig = (float) $payslips->sum('pagibig');

                return [
                    'id' => $period->id,
                    'name' => $period->name,
                    'month' => (int) $period->month,
                    'half' => (int) ($period->half ?? 1),
                    'type' => $this->periodType($period),
                    'start_date' => $period->start_date?->toDateString(),
                    'end_date' => $period->end_date?->toDateString(),
                    'employees' => $payslips->count(),
                    'sss' => round($sss, 2),
                    'philhealth' => round($philhealth, 2),
                    'pagibig' => round($pagibig, 2),
                    'total' => round($sss + $philhealth + $pagibig, 2),
                    'status' => $period->status,
                ];
            });

        $totalSss = round($periods->sum('sss'), 2);
        $totalPhilhealth = round($periods->sum('philhealth'), 2);
        $totalPagibig = round($periods->sum('pagibig'), 2);

        return Inertia::render('government-benefits/index', [
            'filters' => [
                'year' => $year,
            ],
            'years' => $years,
            // Rates come from Payroll Settings; see PayrollCalculator@sssEmployeeShare
            // and friends for the bracket logic these summarize.
            'formulas' => $this->formulas(),
            'summary' => [
                'sss' => $totalSss,
                'philhealth' => $totalPhilhealth,
                'pagibig' => $totalPagibig,
                'total' => round($totalSss + $totalPhilhealth + $totalPagibig, 2),
                'cutoffs' => $periods->count(),
            ],
            'periods' => $periods->values(),
        ]);
    }

    /**
     * @return array{sss: string, philhealth: string, pagibig: string}
     */
    protected function formulas(): array
    {
        $pct = fn (string $key): string => rtrim(rtrim(number_format(PayrollSetting::float($key), 2, '.', ''), '0'), '.').'%';
        $pagibigMax = number_format(10000 * PayrollSetting::float('pagibig_employee_rate') / 100, 2);

        return [
            'sss' => $pct('sss_employee_rate').' of Monthly Salary Credit (comp rounded to nearest ₱500, floor ₱5,000, cap ₱35,000)',
            'philhealth' => $pct('philhealth_employee_rate').' of monthly basic salary (floor ₱10,000, cap ₱100,000)',
            'pagibig' => $pct('pagibig_employee_rate').' of monthly comp up to ₱10,000 cap ('.$pct('pagibig_low_income_rate').' if comp ≤ ₱1,500) — max ₱'.$pagibigMax.'/month',
        ];
    }

    protected function periodType(PayrollPeriod $period): string
    {
        $half = (int) ($period->half ?? 1);

        return $half === 2 ? '2nd_kinsena' : '1st_kinsena';
    }
}
