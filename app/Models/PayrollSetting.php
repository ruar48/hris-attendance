<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class PayrollSetting extends Model
{
    protected $fillable = [
        'key',
        'value',
    ];

    /**
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        return [
            // Schedule
            'shift_start' => '08:00',
            'shift_end' => '17:00',
            'late_grace_minutes' => '5',

            // Undertime: leaving before shift_end
            'undertime_grace_minutes' => '5',
            'undertime_deduction_unit' => 'exact', // exact | 30_minutes | hour

            // Overtime: work beyond shift_end counts as OT only after minimum minutes
            'ot_minimum_minutes' => '60',
            'ot_rate_multiplier' => '1.25',
            'ot_use_employee_hourly' => '1',
            'ot_fixed_hourly_rate' => '0',

            // Sunday route pay (used when employee sunday_route_rate is empty/0)
            'sunday_route_default_amount' => '800',
            'sunday_route_use_employee_rate' => '1',

            // Holiday
            'holiday_pay_multiplier' => '2.00',

            // Night differential: extra pay for each hour worked between
            // 10 PM and 6 AM, as a fraction of the hourly rate (Labor Code: 10%).
            'night_diff_rate' => '0.10',

            // Paid leave days per employee per calendar year (Service
            // Incentive Leave: 5). Leave beyond this is unpaid and counted as
            // an absence.
            'paid_leave_days_per_year' => '5',

            // Cash advance deduction per payroll run
            'cash_advance_max_deduction' => '1000',
            'cash_advance_auto_deduct' => '1',
            // instalments = cash_advance_max_deduction ÷ 2 per kinsena;
            // full = the whole remaining balance on the first cutoff it is due.
            // Advances with their own per-payroll amount ignore this.
            'cash_advance_deduct_mode' => 'instalments',

            // Government benefits — employee share, stored as percentages.
            // The salary bases (SSS MSC brackets, PhilHealth floor/ceiling,
            // Pag-IBIG ₱10,000 cap) stay fixed in PayrollCalculator.
            'sss_employee_rate' => '5',
            'philhealth_employee_rate' => '2.5',
            'pagibig_employee_rate' => '2',
            'pagibig_low_income_rate' => '1', // when monthly comp ≤ ₱1,500

            // Which kinsena withholds each monthly contribution:
            // split = half on each cutoff, first = all on 1–15,
            // second = all on 16–end of month.
            'sss_deduct_on' => 'split',
            'philhealth_deduct_on' => 'split',
            'pagibig_deduct_on' => 'split',

            // Pay schedule: kinsenas (semi-monthly / quincena) only
            'payroll_frequency' => 'kinsenas',

            // 13th month — always split in two (June + December 2nd kinsena)
            'auto_13th_month' => '1',
            'thirteenth_month_divisor' => '12', // total basic earned in the year ÷ this
        ];
    }

    /** Allowed values for the *_deduct_on contribution settings. */
    public const CONTRIBUTION_SCHEDULES = ['split', 'first', 'second'];

    /**
     * Which kinsena collects a contribution, falling back to an even split
     * for anything unexpected in the database.
     */
    public static function contributionSchedule(string $key): string
    {
        $value = (string) static::getValue($key);

        return in_array($value, self::CONTRIBUTION_SCHEDULES, true) ? $value : 'split';
    }

    /** Whether advances without their own amount are deducted in one cutoff. */
    public static function cashAdvanceDeductsInFull(): bool
    {
        return (string) static::getValue('cash_advance_deduct_mode') === 'full';
    }

    public static function isKinsenas(): bool
    {
        return true;
    }

    public static function getValue(string $key, mixed $default = null): mixed
    {
        $fallback = $default ?? (static::defaults()[$key] ?? null);

        return Cache::remember("payroll_setting_{$key}", 3600, function () use ($key, $fallback) {
            $setting = static::query()->where('key', $key)->first();

            return $setting?->value ?? $fallback;
        });
    }

    public static function setValue(string $key, mixed $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => (string) $value]);
        Cache::forget("payroll_setting_{$key}");
    }

    /**
     * @return array<string, string>
     */
    public static function allValues(): array
    {
        $stored = static::query()->pluck('value', 'key')->all();

        return array_merge(static::defaults(), $stored);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function syncMany(array $values): void
    {
        foreach ($values as $key => $value) {
            if (! array_key_exists($key, static::defaults())) {
                continue;
            }

            static::setValue($key, $value);
        }
    }

    public static function float(string $key): float
    {
        return (float) static::getValue($key);
    }

    public static function int(string $key): int
    {
        return (int) static::getValue($key);
    }

    public static function bool(string $key): bool
    {
        return in_array((string) static::getValue($key), ['1', 'true', 'yes', 'on'], true);
    }
}
