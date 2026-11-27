<?php

use App\Models\Employee;
use App\Services\AttendanceResolver;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('attendance:refresh {--employee= : Only this employee ID}', function (AttendanceResolver $resolver) {
    $employees = Employee::query()
        ->when($this->option('employee'), fn ($query, $id) => $query->whereKey($id))
        ->whereHas('dtrLogs')
        ->get();

    $this->withProgressBar($employees, fn (Employee $employee) => $resolver->refreshEncodedDays($employee));
    $this->newLine();
    $this->info("Recomputed encoded days for {$employees->count()} employee(s).");
})->purpose('Recompute lates, undertime and overtime for every encoded time sheet day');
