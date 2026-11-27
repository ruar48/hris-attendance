<?php

use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create());

    foreach (PayrollSetting::defaults() as $key => $value) {
        PayrollSetting::setValue($key, $value);
    }

    foreach ([['EMP-0001', 'Pepsi SO Dasma'], ['EMP-0002', 'Pepsi SO Dasma'], ['EMP-0003', 'Pepsi SO Taguig']] as [$code, $site]) {
        Employee::query()->create([
            'employee_code' => $code,
            'first_name' => 'Test',
            'last_name' => $code,
            'basic_salary' => 15000,
            'daily_rate' => 600,
            'hourly_rate' => 75,
            'status' => 'active',
            'work_location' => $site,
        ]);
    }

    $this->period = PayrollPeriod::query()->create([
        'name' => 'January 1-15',
        'year' => 2026,
        'month' => 1,
        'half' => 1,
        'start_date' => '2026-01-01',
        'end_date' => '2026-01-15',
        'payday' => '2026-01-20',
        'status' => 'open',
    ]);
});

test('a site run only pays employees at that site', function () {
    $this->post(route('payroll.run'), [
        'payroll_period_id' => $this->period->id,
        'site' => 'Pepsi SO Dasma',
    ]);

    $run = PayrollRun::query()->sole();

    expect($run->site)->toBe('Pepsi SO Dasma')
        ->and($run->total_employees)->toBe(2)
        ->and($run->payslips()->count())->toBe(2)
        ->and($this->period->fresh()->status)->toBe('partial');
});

test('each site can be run once and the cutoff completes when every site is paid', function () {
    $this->post(route('payroll.run'), ['payroll_period_id' => $this->period->id, 'site' => 'Pepsi SO Dasma']);
    $this->post(route('payroll.run'), ['payroll_period_id' => $this->period->id, 'site' => 'Pepsi SO Dasma']);

    expect(PayrollRun::query()->count())->toBe(1);

    $this->post(route('payroll.run'), ['payroll_period_id' => $this->period->id, 'site' => 'Pepsi SO Taguig']);

    expect(PayrollRun::query()->count())->toBe(2)
        ->and($this->period->fresh()->status)->toBe('completed');
});

test('an all-sites run is blocked once any site has been paid', function () {
    $this->post(route('payroll.run'), ['payroll_period_id' => $this->period->id, 'site' => 'Pepsi SO Dasma']);
    $this->post(route('payroll.run'), ['payroll_period_id' => $this->period->id, 'site' => 'all']);

    expect(PayrollRun::query()->count())->toBe(1);
});

test('a site cannot be run after an all-sites run', function () {
    $this->post(route('payroll.run'), ['payroll_period_id' => $this->period->id]);
    $this->post(route('payroll.run'), ['payroll_period_id' => $this->period->id, 'site' => 'Pepsi SO Taguig']);

    $run = PayrollRun::query()->sole();

    expect($run->site)->toBeNull()
        ->and($run->total_employees)->toBe(3)
        ->and($this->period->fresh()->status)->toBe('completed');
});

test('the payroll page filters cutoffs by site', function () {
    $this->post(route('payroll.run'), ['payroll_period_id' => $this->period->id, 'site' => 'Pepsi SO Dasma']);

    $row = fn (Assert $page) => collect($page->toArray()['props']['periods'])
        ->firstWhere('id', $this->period->id);

    $this->get(route('payroll.index', ['year' => 2026, 'site' => 'Pepsi SO Dasma']))
        ->assertInertia(function (Assert $page) use ($row) {
            $period = $row($page);
            expect($period['status'])->toBe('completed')
                ->and($period['can_run'])->toBeFalse()
                ->and($period['latest_run']['total_employees'])->toBe(2);
        });

    $this->get(route('payroll.index', ['year' => 2026, 'site' => 'Pepsi SO Taguig']))
        ->assertInertia(function (Assert $page) use ($row) {
            $period = $row($page);
            expect($period['status'])->toBe('open')
                ->and($period['can_run'])->toBeTrue()
                ->and($period['latest_run'])->toBeNull();
        });

    $this->get(route('payroll.index', ['year' => 2026, 'site' => 'all']))
        ->assertInertia(function (Assert $page) use ($row) {
            $period = $row($page);
            expect($period['status'])->toBe('partial')
                ->and($period['can_run'])->toBeFalse()
                ->and($period['runs'])->toHaveCount(1);
        });
});

test('an all-sites run viewed from one site shows only that site\'s payslips', function () {
    $this->post(route('payroll.run'), ['payroll_period_id' => $this->period->id]);

    $run = PayrollRun::query()->sole();
    $row = fn (Assert $page) => collect($page->toArray()['props']['periods'])
        ->firstWhere('id', $this->period->id);

    $this->get(route('payroll.index', ['year' => 2026, 'site' => 'Pepsi SO Taguig']))
        ->assertInertia(function (Assert $page) use ($row) {
            expect($row($page)['latest_run']['total_employees'])->toBe(1);
        });

    $this->get(route('payroll.index', ['year' => 2026, 'site' => 'all']))
        ->assertInertia(function (Assert $page) use ($row) {
            expect($row($page)['latest_run']['total_employees'])->toBe(3);
        });

    $this->get(route('payroll.show', ['payroll' => $run, 'site' => 'Pepsi SO Dasma']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('run.site', 'Pepsi SO Dasma')
            ->where('run.total_employees', 2)
            ->has('payslips', 2));

    $this->get(route('payroll.show', $run))
        ->assertInertia(fn (Assert $page) => $page
            ->where('run.site', null)
            ->has('payslips', 3));
});
