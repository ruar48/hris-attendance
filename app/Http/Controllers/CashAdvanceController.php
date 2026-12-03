<?php

namespace App\Http\Controllers;

use App\Models\CashAdvance;
use App\Models\Employee;
use App\Models\PayrollSetting;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CashAdvanceController extends Controller
{
    public function index(): Response
    {
        $advances = CashAdvance::query()
            ->with('employee')
            ->latest('released_at')
            ->limit(100)
            ->get()
            ->map(fn (CashAdvance $advance) => [
                'id' => $advance->id,
                'employee_id' => $advance->employee_id,
                'employee_name' => $advance->employee?->full_name,
                'employee_code' => $advance->employee?->employee_code,
                'amount' => (float) $advance->amount,
                'balance' => (float) $advance->balance,
                'deduction_per_payroll' => $advance->deduction_per_payroll !== null
                    ? (float) $advance->deduction_per_payroll
                    : null,
                'effective_deduction' => $advance->instalmentPerPayroll(),
                // The amount stays fixable until payroll collects against it.
                'amount_locked' => round((float) $advance->amount - (float) $advance->balance, 2) > 0,
                'deduct_starting' => $advance->deduct_starting?->toDateString(),
                'deduct_starting_label' => $advance->deduct_starting
                    ? CashAdvance::cutoffLabel($advance->deduct_starting)
                    : null,
                'released_at' => $advance->released_at?->toDateString(),
                'status' => $advance->status,
                'notes' => $advance->notes,
            ]);

        return Inertia::render('cash-advances/index', [
            'advances' => $advances,
            'employees' => Employee::query()
                ->active()
                ->orderBy('employee_code')
                ->get(['id', 'employee_code', 'first_name', 'last_name']),
            'defaultDeduction' => round(PayrollSetting::float('cash_advance_max_deduction') / 2, 2),
            'autoDeduct' => PayrollSetting::bool('cash_advance_auto_deduct'),
            'defaultMode' => PayrollSetting::cashAdvanceDeductsInFull() ? 'full' : 'instalments',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'amount' => ['required', 'numeric', 'min:1'],
            'deduction_per_payroll' => ['nullable', 'numeric', 'min:1', 'lte:amount'],
            'deduct_starting' => ['nullable', 'date'],
            'released_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $startsOn = $this->startCutoff($data['deduct_starting'] ?? null, $data['released_at']);

        $advance = CashAdvance::query()->create([
            'employee_id' => $data['employee_id'],
            'amount' => $data['amount'],
            'balance' => $data['amount'],
            'deduction_per_payroll' => $data['deduction_per_payroll'] ?? null,
            'deduct_starting' => $startsOn->toDateString(),
            'released_at' => $data['released_at'],
            'status' => 'active',
            'notes' => $data['notes'] ?? null,
        ]);

        $instalment = $advance->instalmentPerPayroll();
        $perPayroll = number_format($instalment, 2);
        $runs = (int) ceil((float) $advance->amount / max($instalment, 0.01));
        $cutoff = CashAdvance::cutoffLabel($startsOn);

        $message = $runs <= 1
            ? "Cash advance recorded. The full ₱{$perPayroll} will be deducted from the {$cutoff} payroll."
            : "Cash advance recorded. ₱{$perPayroll} will be deducted every payroll starting {$cutoff} (about {$runs} runs to clear).";

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * The instalment and the start cutoff are always editable — moving the
     * start cutoff later is how HR postpones collection. The amount is
     * editable only while payroll has collected nothing yet — that window is
     * when a typo is still a typo. Once a peso has been deducted, changing the
     * amount would rewrite history, so it locks. The borrower never changes.
     */
    public function update(Request $request, CashAdvance $cashAdvance): RedirectResponse
    {
        $amount = (float) $cashAdvance->amount;
        $collected = round($amount - (float) $cashAdvance->balance, 2);
        $amountIsLocked = $collected > 0;

        $rules = [
            'deduction_per_payroll' => ['nullable', 'numeric', 'min:1'],
            'deduct_starting' => ['nullable', 'date'],
        ];

        if ($amountIsLocked) {
            $rules['deduction_per_payroll'][] = "max:{$amount}";
        } else {
            $rules['amount'] = ['required', 'numeric', 'min:1'];
            $rules['deduction_per_payroll'][] = 'lte:amount';
        }

        $data = $request->validate($rules, [
            'deduction_per_payroll.max' => 'The per-payroll deduction cannot be more than the ₱'
                .number_format($amount, 2).' advance.',
            'deduction_per_payroll.lte' => 'The per-payroll deduction cannot be more than the advance.',
        ]);

        $updates = ['deduction_per_payroll' => $data['deduction_per_payroll'] ?? null];

        // Only touch the start cutoff when the form sent one, so older
        // clients that know nothing about it cannot wipe it out.
        if ($request->filled('deduct_starting')) {
            $updates['deduct_starting'] = $this->startCutoff(
                $data['deduct_starting'],
                $cashAdvance->released_at
            )->toDateString();
        }

        if (! $amountIsLocked) {
            // Nothing collected yet, so the balance simply follows the amount.
            $updates['amount'] = $data['amount'];
            $updates['balance'] = $data['amount'];
            $updates['status'] = 'active';
        }

        $cashAdvance->update($updates);

        $perPayroll = number_format($cashAdvance->instalmentPerPayroll(), 2);
        $remaining = number_format((float) $cashAdvance->balance, 2);
        $starting = $cashAdvance->deduct_starting
            ? ' starting '.CashAdvance::cutoffLabel($cashAdvance->deduct_starting)
            : '';

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Deduction updated. ₱{$perPayroll} per payroll{$starting} until the ₱{$remaining} balance clears.",
        ]);

        return back();
    }

    /**
     * Snap the chosen date to the start of its kinsena cutoff. Without a
     * choice, collection starts with the cutoff the advance was released in —
     * i.e. the next payday. A cutoff before the release is refused: payroll
     * cannot collect money that had not been lent yet.
     */
    protected function startCutoff(?string $chosen, DateTimeInterface|string|null $releasedAt): CarbonImmutable
    {
        $earliest = CashAdvance::cutoffStart($releasedAt ?? now());

        if ($chosen === null || trim($chosen) === '') {
            return $earliest;
        }

        $start = CashAdvance::cutoffStart($chosen);

        if ($start->lt($earliest)) {
            throw ValidationException::withMessages([
                'deduct_starting' => 'Deduction cannot start before the cutoff the advance was released in ('
                    .CashAdvance::cutoffLabel($earliest).').',
            ]);
        }

        return $start;
    }
}
