<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Attribute types produced by the casts below.
 *
 * @property-read CarbonImmutable|null $released_at
 * @property-read CarbonImmutable|null $deduct_starting
 */
class CashAdvance extends Model
{
    protected $fillable = [
        'employee_id',
        'amount',
        'balance',
        'deduction_per_payroll',
        'deduct_starting',
        'released_at',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'balance' => 'decimal:2',
            'deduction_per_payroll' => 'decimal:2',
            'deduct_starting' => 'immutable_date',
            'released_at' => 'date',
        ];
    }

    /**
     * How much to take off this advance each payroll run.
     *
     * Falls back to the payroll-settings default when this advance has no
     * instalment of its own: either the whole remaining balance in one cutoff,
     * or the monthly cap with half of it landing on each kinsena run.
     */
    public function instalmentPerPayroll(): float
    {
        if ($this->deduction_per_payroll !== null) {
            return (float) $this->deduction_per_payroll;
        }

        if (PayrollSetting::cashAdvanceDeductsInFull()) {
            return (float) $this->balance;
        }

        return round(PayrollSetting::float('cash_advance_max_deduction') / 2, 2);
    }

    /**
     * First day of the kinsena cutoff that contains this date: the 1st for
     * days 1–15, the 16th for the rest of the month.
     */
    public static function cutoffStart(DateTimeInterface|string $date): CarbonImmutable
    {
        $date = CarbonImmutable::parse($date)->startOfDay();

        return $date->day <= 15 ? $date->startOfMonth() : $date->setDay(16);
    }

    /**
     * Readable name of the cutoff a start date points at, e.g.
     * "December 2026 · 2nd Kinsena (16–31)".
     */
    public static function cutoffLabel(CarbonInterface $start): string
    {
        $month = $start->format('F Y');

        return $start->day === 1
            ? "{$month} · 1st Kinsena (1–15)"
            : "{$month} · 2nd Kinsena (16–{$start->daysInMonth})";
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active')->where('balance', '>', 0);
    }

    /**
     * Advances whose "start deducting" cutoff has arrived by this payroll
     * period. An advance with no start cutoff is collected by the next payroll.
     */
    public function scopeDueIn(Builder $query, PayrollPeriod $period): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('deduct_starting')
            ->orWhereDate('deduct_starting', '<=', $period->end_date->toDateString())
        );
    }
}
