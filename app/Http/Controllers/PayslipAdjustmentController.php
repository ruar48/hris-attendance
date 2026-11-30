<?php

namespace App\Http\Controllers;

use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Services\PayrollCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PayslipAdjustmentController extends Controller
{
    /**
     * Save a payslip's late and government deductions, adjustments (added to net pay)
     * and warehouse subsidy (listed under net pay), then refresh the run's totals.
     */
    public function update(Request $request, PayrollRun $payroll, Payslip $payslip): RedirectResponse
    {
        abort_unless($payslip->payroll_run_id === $payroll->id, 404);

        // A 13th-month payslip carries no deductions.
        $deductions = (int) ($payroll->period?->half ?? 1) === PayrollCalculator::THIRTEENTH_MONTH_HALF
            ? []
            : Payslip::DEDUCTION_FIELDS;

        $fields = [
            ...array_keys($deductions),
            ...array_keys(Payslip::ADJUSTMENT_FIELDS),
            ...array_keys(Payslip::WAREHOUSE_SUBSIDY_FIELDS),
        ];

        $validated = $request->validate(
            collect($fields)
                ->mapWithKeys(fn (string $field) => [$field => ['nullable', 'numeric', 'min:0', 'max:99999999']])
                ->all(),
            [],
            [...$deductions, ...Payslip::ADJUSTMENT_FIELDS, ...Payslip::WAREHOUSE_SUBSIDY_FIELDS],
        );

        DB::transaction(function () use ($payroll, $payslip, $validated, $deductions) {
            $payslip->applyAdjustments($validated);

            // Deductions may never take more than was earned.
            if (array_intersect_key($validated, $deductions) !== []
                && (float) $payslip->total_deductions > (float) $payslip->total_earnings) {
                throw ValidationException::withMessages([
                    'sss' => 'Total deductions cannot be more than total earnings.',
                ]);
            }

            $payslip->save();

            $payroll->update([
                'total_deductions' => round((float) $payroll->payslips()->sum('total_deductions'), 2),
                'net_payroll' => round((float) $payroll->payslips()->sum('net_pay'), 2),
            ]);
        });

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Payslip amounts saved for '.($payslip->employee?->full_name ?? 'employee').'.',
        ]);

        return back();
    }
}
