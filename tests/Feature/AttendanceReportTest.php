<?php

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function makeReportEmployee(int $n): Employee
{
    return Employee::query()->create([
        'employee_code' => sprintf('EMP-%04d', $n),
        'first_name' => "First{$n}",
        'last_name' => "Last{$n}",
        'basic_salary' => 15000,
        'daily_rate' => 600,
        'hourly_rate' => 75,
        'sunday_route_rate' => 0,
        'status' => 'active',
    ]);
}

test('the attendance report pages employees instead of loading everyone at once', function () {
    foreach (range(1, 25) as $n) {
        makeReportEmployee($n);
    }

    $this->actingAs(User::factory()->create())
        ->get('/attendance-summary/report?start_date=2026-11-01&end_date=2026-11-20&page=3')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('attendance-summary/report')
            ->where('employees.total', 25)
            ->where('employees.current_page', 3)
            ->has('employees.data', 5)
            ->where('employees.data.0.employee_code', 'EMP-0021')
            ->has('employees.data.0.days', 20));
});

test('an overly long or reversed range is trimmed to the maximum', function () {
    makeReportEmployee(1);

    $this->actingAs(User::factory()->create())
        ->get('/attendance-summary/report?start_date=2026-12-31&end_date=2026-01-01')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('end_date', '2026-12-31')
            ->where('start_date', '2026-10-31')
            ->has('employees.data.0.days', 62));
});

test('the attendance report PDF still exports', function () {
    makeReportEmployee(1);

    $this->actingAs(User::factory()->create())
        ->get('/attendance-summary/report/pdf?start_date=2026-11-01&end_date=2026-11-05')
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});
