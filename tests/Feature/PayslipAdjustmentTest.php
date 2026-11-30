<?php

use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayrollSetting;
use App\Models\User;
use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create());

    foreach (PayrollSetting::defaults() as $key => $value) {
        PayrollSetting::setValue($key, $value);
    }

    Employee::query()->create([
        'employee_code' => 'EMP-0001',
        'first_name' => 'Jomar',
        'last_name' => 'Reyes',
        'basic_salary' => 15000,
        'daily_rate' => 600,
        'hourly_rate' => 75,
        'status' => 'active',
    ]);

    $period = PayrollPeriod::query()->create([
        'name' => 'January 1-15',
        'year' => 2026,
        'month' => 1,
        'half' => 1,
        'start_date' => '2026-01-01',
        'end_date' => '2026-01-15',
        'payday' => '2026-01-20',
        'status' => 'pending',
    ]);

    $this->run = app(PayrollCalculator::class)->run($period);
    $this->payslip = $this->run->payslips->first();
});

test('a new payslip starts with no adjustments or warehouse subsidy', function () {
    expect((float) $this->payslip->total_adjustments)->toBe(0.0)
        ->and((float) $this->payslip->warehouse_subsidy)->toBe(0.0)
        ->and((float) $this->payslip->net_pay)
        ->toBe(round((float) $this->payslip->total_earnings - (float) $this->payslip->total_deductions, 2));
});

test('adjustments are added to net pay and warehouse subsidy is kept separate', function () {
    $baseNet = (float) $this->payslip->net_pay;

    $this->patch(route('payroll.payslips.adjustments.update', [$this->run, $this->payslip]), [
        'reimbursement' => 1200.50,
        'allowance' => 800,
        'forklift_diesel' => 2500,
        'disbursement_batangas' => 1000,
        'disbursement_dasma' => 0,
        'disbursement_san_pablo' => 300,
        'disbursement_tayabas' => 0,
        'disbursement_taguig' => 450.25,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $payslip = $this->payslip->fresh();

    expect((float) $payslip->total_adjustments)->toBe(2000.50)
        ->and((float) $payslip->net_pay)->toBe(round($baseNet + 2000.50, 2))
        ->and((float) $payslip->warehouse_subsidy)->toBe(4250.25)
        ->and((float) $this->run->fresh()->net_payroll)->toBe((float) $payslip->net_pay);
});

test('editing adjustments again replaces the previous amounts', function () {
    $baseNet = (float) $this->payslip->net_pay;
    $url = route('payroll.payslips.adjustments.update', [$this->run, $this->payslip]);

    $this->patch($url, ['reimbursement' => 500, 'allowance' => 500]);
    $this->patch($url, ['reimbursement' => 100, 'allowance' => 0]);

    expect((float) $this->payslip->fresh()->net_pay)->toBe(round($baseNet + 100, 2));
});

test('negative amounts are rejected', function () {
    $this->patch(route('payroll.payslips.adjustments.update', [$this->run, $this->payslip]), [
        'reimbursement' => -50,
    ])->assertSessionHasErrors('reimbursement');

    expect((float) $this->payslip->fresh()->reimbursement)->toBe(0.0);
});

test('the payslip pdf renders with adjustments and warehouse subsidy', function () {
    $this->patch(route('payroll.payslips.adjustments.update', [$this->run, $this->payslip]), [
        'reimbursement' => 100,
        'forklift_diesel' => 200,
    ]);

    $this->get(route('payroll.payslips.pdf.one', [$this->run, $this->payslip]))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

function payableSlip($payslip): void
{
    $payslip->update([
        'late_deduction' => 50, 'undertime_deduction' => 0, 'absence_deduction' => 0, 'cash_advance_deduction' => 0,
        'sss' => 375, 'philhealth' => 187.50, 'pagibig' => 100,
        'total_earnings' => 7500, 'total_deductions' => 712.50, 'net_pay' => 6787.50,
    ]);
}

test('typed government deductions replace the computed ones and update every total', function () {
    payableSlip($this->payslip);

    $this->patch(route('payroll.payslips.adjustments.update', [$this->run, $this->payslip]), [
        'sss' => 500, 'philhealth' => 250.25, 'pagibig' => 0, 'allowance' => 100,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $payslip = $this->payslip->fresh();

    // 50 late + 500 + 250.25 + 0
    expect((float) $payslip->sss)->toBe(500.0)
        ->and((float) $payslip->pagibig)->toBe(0.0)
        ->and((float) $payslip->total_deductions)->toBe(800.25)
        ->and((float) $payslip->net_pay)->toBe(6799.75)
        ->and((float) $this->run->fresh()->total_deductions)->toBe(800.25)
        ->and((float) $this->run->fresh()->net_payroll)->toBe(6799.75);
});

test('editing only adjustments leaves the government deductions alone', function () {
    payableSlip($this->payslip);

    $this->patch(route('payroll.payslips.adjustments.update', [$this->run, $this->payslip]), ['allowance' => 100]);

    expect((float) $this->payslip->fresh()->sss)->toBe(375.0)
        ->and((float) $this->payslip->fresh()->total_deductions)->toBe(712.5);
});

test('typed deductions cannot be negative or exceed earnings', function () {
    payableSlip($this->payslip);
    $url = route('payroll.payslips.adjustments.update', [$this->run, $this->payslip]);

    $this->patch($url, ['sss' => -1])->assertSessionHasErrors('sss');
    $this->patch($url, ['sss' => 9000])->assertSessionHasErrors('sss');

    expect((float) $this->payslip->fresh()->sss)->toBe(375.0)
        ->and((float) $this->payslip->fresh()->net_pay)->toBe(6787.5);
});

test('a 13th-month payslip takes no government deductions', function () {
    $this->run->period->update(['half' => PayrollCalculator::THIRTEENTH_MONTH_HALF]);
    payableSlip($this->payslip);

    $this->patch(route('payroll.payslips.adjustments.update', [$this->run, $this->payslip]), ['sss' => 500]);

    expect((float) $this->payslip->fresh()->sss)->toBe(375.0);
});

test('a typed late deduction replaces the computed one and can be cleared', function () {
    payableSlip($this->payslip);
    $url = route('payroll.payslips.adjustments.update', [$this->run, $this->payslip]);

    $this->patch($url, ['late_deduction' => 120.75])->assertSessionHasNoErrors();

    // 712.50 − 50 + 120.75
    expect((float) $this->payslip->fresh()->late_deduction)->toBe(120.75)
        ->and((float) $this->payslip->fresh()->total_deductions)->toBe(783.25)
        ->and((float) $this->payslip->fresh()->net_pay)->toBe(6716.75);

    $this->patch($url, ['late_deduction' => 0])->assertSessionHasNoErrors();

    expect((float) $this->payslip->fresh()->total_deductions)->toBe(662.5)
        ->and((float) $this->payslip->fresh()->net_pay)->toBe(6837.5)
        ->and((float) $this->run->fresh()->total_deductions)->toBe(662.5);
});
