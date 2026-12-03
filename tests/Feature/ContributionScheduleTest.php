<?php

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayrollSetting;
use App\Models\Payslip;
use App\Models\User;
use App\Services\PayrollCalculator;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create());

    foreach (PayrollSetting::defaults() as $key => $value) {
        PayrollSetting::setValue($key, $value);
    }

    // ₱15,000/month: SSS ₱750, PhilHealth ₱375, Pag-IBIG ₱200 per month.
    $this->employee = Employee::query()->create([
        'employee_code' => 'EMP-0001',
        'first_name' => 'Jomar',
        'last_name' => 'Reyes',
        'basic_salary' => 15000,
        'daily_rate' => 600,
        'hourly_rate' => 75,
        'status' => 'active',
    ]);
});

function contributionPayslip(int $half): Payslip
{
    $end = $half === 1 ? 15 : 31;

    $period = PayrollPeriod::query()->create([
        'name' => "March 2026 half {$half}",
        'year' => 2026,
        'month' => 3,
        'half' => $half,
        'start_date' => sprintf('2026-03-%02d', $half === 1 ? 1 : 16),
        'end_date' => sprintf('2026-03-%02d', $end),
        'status' => 'pending',
    ]);

    foreach (CarbonPeriod::create($period->start_date, $period->end_date) as $day) {
        if ($day->isSunday()) {
            continue;
        }

        AttendanceRecord::query()->create([
            'employee_id' => test()->employee->id,
            'work_date' => $day->toDateString(),
            'source' => 'dtr',
            'is_incomplete' => false,
            'worked_minutes' => 540,
        ]);
    }

    return app(PayrollCalculator::class)
        ->run($period, syncAttendance: false)
        ->payslips()
        ->firstOrFail();
}

test('by default every contribution is split across both kinsenas', function () {
    foreach ([1, 2] as $half) {
        $payslip = contributionPayslip($half);

        expect((float) $payslip->sss)->toBe(375.0)
            ->and((float) $payslip->philhealth)->toBe(187.5)
            ->and((float) $payslip->pagibig)->toBe(100.0);
    }
});

test('philhealth and pag-ibig on the 1st kinsena, sss at the end of the month', function () {
    PayrollSetting::setValue('philhealth_deduct_on', 'first');
    PayrollSetting::setValue('pagibig_deduct_on', 'first');
    PayrollSetting::setValue('sss_deduct_on', 'second');

    $first = contributionPayslip(1);

    expect((float) $first->philhealth)->toBe(375.0)
        ->and((float) $first->pagibig)->toBe(200.0)
        ->and((float) $first->sss)->toBe(0.0);

    $second = contributionPayslip(2);

    expect((float) $second->philhealth)->toBe(0.0)
        ->and((float) $second->pagibig)->toBe(0.0)
        ->and((float) $second->sss)->toBe(750.0);
});

test('the schedule can be saved from payroll settings', function () {
    $payload = PayrollSetting::allValues();
    $payload['shift_start'] = substr($payload['shift_start'], 0, 5);
    $payload['shift_end'] = substr($payload['shift_end'], 0, 5);
    $payload['sss_deduct_on'] = 'second';
    $payload['philhealth_deduct_on'] = 'first';
    $payload['pagibig_deduct_on'] = 'split';

    $this->put('/payroll-settings', $payload)->assertSessionHasNoErrors();

    expect(PayrollSetting::contributionSchedule('sss_deduct_on'))->toBe('second')
        ->and(PayrollSetting::contributionSchedule('philhealth_deduct_on'))->toBe('first')
        ->and(PayrollSetting::contributionSchedule('pagibig_deduct_on'))->toBe('split');
});

test('an unknown schedule is rejected', function () {
    $payload = PayrollSetting::allValues();
    $payload['sss_deduct_on'] = 'weekly';

    $this->put('/payroll-settings', $payload)->assertSessionHasErrors('sss_deduct_on');
});
