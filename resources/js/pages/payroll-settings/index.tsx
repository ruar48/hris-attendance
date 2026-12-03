import { Head, Link, useForm } from '@inertiajs/react';
import { Clock3, Gift, MapPin, PiggyBank, Save, Wallet } from 'lucide-react';

type Settings = Record<string, string>;

type Props = {
    settings: Settings;
};

function toBool(value: string | boolean | undefined): boolean {
    return value === true || value === '1' || value === 'true';
}

/** Which kinsena withholds a monthly government contribution. */
type Schedule = 'split' | 'first' | 'second';

const SCHEDULES: { value: Schedule; label: string; hint: string }[] = [
    { value: 'split', label: 'Split', hint: 'Half on each cutoff' },
    { value: 'first', label: '1st Kinsena', hint: 'All on 1–15' },
    { value: 'second', label: 'End of month', hint: 'All on 16–end' },
];

function toSchedule(value: string | undefined): Schedule {
    return value === 'first' || value === 'second' ? value : 'split';
}

function ScheduleField({
    label,
    value,
    onChange,
    error,
}: {
    label: string;
    value: Schedule;
    onChange: (value: Schedule) => void;
    error?: string;
}) {
    return (
        <div className="text-sm">
            <span className="mb-1.5 block font-medium text-slate-700">{label}</span>
            <div className="grid grid-cols-3 gap-1 rounded-xl border border-slate-200 bg-slate-50 p-1">
                {SCHEDULES.map((option) => (
                    <button
                        key={option.value}
                        type="button"
                        onClick={() => onChange(option.value)}
                        aria-pressed={value === option.value}
                        className={
                            value === option.value
                                ? 'rounded-lg bg-white px-2 py-1.5 text-center shadow-sm'
                                : 'rounded-lg px-2 py-1.5 text-center hover:bg-white/60'
                        }
                    >
                        <span
                            className={
                                value === option.value
                                    ? 'block font-medium text-indigo-700'
                                    : 'block text-slate-600'
                            }
                        >
                            {option.label}
                        </span>
                        <span className="block text-xs text-slate-400">{option.hint}</span>
                    </button>
                ))}
            </div>
            {error && <span className="mt-1 block text-xs text-rose-600">{error}</span>}
        </div>
    );
}

export default function PayrollSettingsPage({ settings }: Props) {
    const form = useForm({
        shift_start: settings.shift_start?.slice(0, 5) ?? '08:00',
        shift_end: settings.shift_end?.slice(0, 5) ?? '17:00',
        late_grace_minutes: Number(settings.late_grace_minutes ?? 5),
        undertime_grace_minutes: Number(settings.undertime_grace_minutes ?? 5),
        undertime_deduction_unit: (settings.undertime_deduction_unit ?? 'exact') as
            | 'exact'
            | '30_minutes'
            | 'hour',

        ot_minimum_minutes: Number(settings.ot_minimum_minutes ?? 60),
        ot_rate_multiplier: Number(settings.ot_rate_multiplier ?? 1.25),
        ot_use_employee_hourly: toBool(settings.ot_use_employee_hourly),
        ot_fixed_hourly_rate: Number(settings.ot_fixed_hourly_rate ?? 0),

        sunday_route_default_amount: Number(settings.sunday_route_default_amount ?? 800),
        sunday_route_use_employee_rate: toBool(settings.sunday_route_use_employee_rate),

        holiday_pay_multiplier: Number(settings.holiday_pay_multiplier ?? 2),
        night_diff_rate: Number(settings.night_diff_rate ?? 0.1),
        paid_leave_days_per_year: Number(settings.paid_leave_days_per_year ?? 5),

        cash_advance_max_deduction: Number(settings.cash_advance_max_deduction ?? 1000),
        cash_advance_auto_deduct: toBool(settings.cash_advance_auto_deduct),
        cash_advance_deduct_mode: (settings.cash_advance_deduct_mode === 'full'
            ? 'full'
            : 'instalments') as 'full' | 'instalments',

        sss_employee_rate: Number(settings.sss_employee_rate ?? 5),
        philhealth_employee_rate: Number(settings.philhealth_employee_rate ?? 2.5),
        pagibig_employee_rate: Number(settings.pagibig_employee_rate ?? 2),
        pagibig_low_income_rate: Number(settings.pagibig_low_income_rate ?? 1),

        sss_deduct_on: toSchedule(settings.sss_deduct_on),
        philhealth_deduct_on: toSchedule(settings.philhealth_deduct_on),
        pagibig_deduct_on: toSchedule(settings.pagibig_deduct_on),

        auto_13th_month: toBool(settings.auto_13th_month),
        thirteenth_month_divisor: Number(settings.thirteenth_month_divisor ?? 12),
    });

    return (
        <>
            <Head title="Payroll Settings" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-col gap-3 md:flex-row md:items-end md:justify-between">
                    <div>
                        <h1 className="text-2xl font-bold text-slate-900">Payroll Settings</h1>
                        <p className="mt-1 text-sm text-slate-500">
                            Set rates and rules for OT, Sunday route, late, undertime, cash advance,
                            holiday, government benefits, and 13th month.
                        </p>
                    </div>
                    <button
                        type="button"
                        disabled={form.processing}
                        onClick={() => form.put('/payroll-settings')}
                        className="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-60"
                    >
                        <Save className="size-4" />
                        Save Settings
                    </button>
                </div>

                <div className="grid gap-5 xl:grid-cols-2">
                    <Section
                        icon={Clock3}
                        title="Work Schedule, Late & Undertime"
                        tone="blue"
                        description="Used when encoded time sheet entries are resolved into attendance."
                    >
                        <Field label="Shift Start" hint="Official time-in">
                            <input
                                type="time"
                                className={inputClass}
                                value={form.data.shift_start}
                                onChange={(e) => form.setData('shift_start', e.target.value)}
                            />
                        </Field>
                        <Field label="Shift End" hint="Official time-out. Leaving earlier may count as undertime.">
                            <input
                                type="time"
                                className={inputClass}
                                value={form.data.shift_end}
                                onChange={(e) => form.setData('shift_end', e.target.value)}
                            />
                        </Field>
                        <Field
                            label="Late Grace (minutes)"
                            hint="Late arrivals within this grace are not deducted"
                        >
                            <input
                                type="number"
                                min={0}
                                className={inputClass}
                                value={form.data.late_grace_minutes}
                                onChange={(e) =>
                                    form.setData('late_grace_minutes', Number(e.target.value))
                                }
                            />
                        </Field>
                        <Field
                            label="Undertime Grace (minutes)"
                            hint="Early departures within this grace are not deducted"
                        >
                            <input
                                type="number"
                                min={0}
                                className={inputClass}
                                value={form.data.undertime_grace_minutes}
                                onChange={(e) =>
                                    form.setData(
                                        'undertime_grace_minutes',
                                        Number(e.target.value),
                                    )
                                }
                            />
                        </Field>
                        <label className="text-sm">
                            <span className="mb-1.5 block font-medium text-slate-700">
                                Undertime deduction rule
                            </span>
                            <select
                                className={inputClass}
                                value={form.data.undertime_deduction_unit}
                                onChange={(e) =>
                                    form.setData(
                                        'undertime_deduction_unit',
                                        e.target.value as 'exact' | '30_minutes' | 'hour',
                                    )
                                }
                            >
                                <option value="exact">Exact minutes (pro-rated)</option>
                                <option value="30_minutes">
                                    Per 30 minutes (round up to 30-min blocks)
                                </option>
                                <option value="hour">Per hour (round up to full hours)</option>
                            </select>
                        </label>
                        <HelpBox>
                            <strong>Example:</strong> left 55 minutes early after grace.
                            <br />
                            <strong>Exact:</strong> deduct 55 minutes.
                            <br />
                            <strong>30 minutes:</strong> deduct 60 minutes (2 × 30-min blocks).
                            <br />
                            <strong>Per hour:</strong> deduct 60 minutes (1 full hour).
                        </HelpBox>
                    </Section>

                    <Section
                        icon={Clock3}
                        title="Overtime (OT)"
                        tone="cyan"
                        description="How the system decides OT and the price of OT hours."
                    >
                        <Field
                            label="Minimum minutes after shift end to count as OT"
                            hint="Example: 60 = must work at least 1 hour past shift end before OT pay starts. OT minutes below this become 0."
                        >
                            <input
                                type="number"
                                min={0}
                                className={inputClass}
                                value={form.data.ot_minimum_minutes}
                                onChange={(e) =>
                                    form.setData('ot_minimum_minutes', Number(e.target.value))
                                }
                            />
                        </Field>
                        <Field
                            label="OT rate multiplier"
                            hint="Example: 1.25 = OT hourly = employee hourly × 1.25"
                        >
                            <input
                                type="number"
                                step="0.01"
                                min={1}
                                className={inputClass}
                                value={form.data.ot_rate_multiplier}
                                onChange={(e) =>
                                    form.setData('ot_rate_multiplier', Number(e.target.value))
                                }
                            />
                        </Field>
                        <label className="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-3 py-3 text-sm">
                            <input
                                type="checkbox"
                                className="mt-1"
                                checked={form.data.ot_use_employee_hourly}
                                onChange={(e) =>
                                    form.setData('ot_use_employee_hourly', e.target.checked)
                                }
                            />
                            <span>
                                <span className="font-semibold text-slate-800">
                                    Use employee hourly rate
                                </span>
                                <span className="mt-0.5 block text-xs text-slate-500">
                                    If off, use the fixed OT hourly rate below for everyone.
                                </span>
                            </span>
                        </label>
                        <Field
                            label="Fixed OT hourly rate (₱)"
                            hint="Only used when “Use employee hourly rate” is off"
                        >
                            <input
                                type="number"
                                step="0.01"
                                min={0}
                                className={inputClass}
                                value={form.data.ot_fixed_hourly_rate}
                                onChange={(e) =>
                                    form.setData('ot_fixed_hourly_rate', Number(e.target.value))
                                }
                            />
                        </Field>
                        <HelpBox>
                            Formula: <code>OT pay = OT hours × hourly rate × multiplier</code>. OT
                            hours come from the encoded time-out after shift end, only if they meet
                            the minimum minutes.
                        </HelpBox>
                    </Section>

                    <Section
                        icon={MapPin}
                        title="Sunday Route"
                        tone="orange"
                        description="Extra wage when the employee works a Sunday route."
                    >
                        <Field
                            label="Default Sunday route amount (₱)"
                            hint="Company default amount added on Sundays"
                        >
                            <input
                                type="number"
                                step="0.01"
                                min={0}
                                className={inputClass}
                                value={form.data.sunday_route_default_amount}
                                onChange={(e) =>
                                    form.setData(
                                        'sunday_route_default_amount',
                                        Number(e.target.value),
                                    )
                                }
                            />
                        </Field>
                        <label className="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-3 py-3 text-sm">
                            <input
                                type="checkbox"
                                className="mt-1"
                                checked={form.data.sunday_route_use_employee_rate}
                                onChange={(e) =>
                                    form.setData('sunday_route_use_employee_rate', e.target.checked)
                                }
                            />
                            <span>
                                <span className="font-semibold text-slate-800">
                                    Prefer employee Sunday route rate
                                </span>
                                <span className="mt-0.5 block text-xs text-slate-500">
                                    If the employee profile has a Sunday route rate, use that. Otherwise
                                    use the default amount above.
                                </span>
                            </span>
                        </label>
                    </Section>

                    <Section
                        icon={Wallet}
                        title="Cash Advance"
                        tone="violet"
                        description="System only deducts advances you recorded under Cash Advances."
                    >
                        <label className="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-3 py-3 text-sm">
                            <input
                                type="checkbox"
                                className="mt-1"
                                checked={form.data.cash_advance_auto_deduct}
                                onChange={(e) =>
                                    form.setData('cash_advance_auto_deduct', e.target.checked)
                                }
                            />
                            <span>
                                <span className="font-semibold text-slate-800">
                                    Auto-deduct active cash advances on payroll
                                </span>
                                <span className="mt-0.5 block text-xs text-slate-500">
                                    Oldest unpaid advance is deducted first, then balance is reduced.
                                </span>
                            </span>
                        </label>
                        <div className="text-sm">
                            <span className="mb-1.5 block font-medium text-slate-700">
                                Default deduction
                            </span>
                            <div className="grid grid-cols-2 gap-1 rounded-xl border border-slate-200 bg-slate-50 p-1">
                                {(
                                    [
                                        ['full', 'Deduct all in one cutoff', 'Whole balance on the next payroll'],
                                        ['instalments', 'Instalments', 'A fixed amount every payroll'],
                                    ] as const
                                ).map(([value, label, hint]) => (
                                    <button
                                        key={value}
                                        type="button"
                                        onClick={() => form.setData('cash_advance_deduct_mode', value)}
                                        aria-pressed={form.data.cash_advance_deduct_mode === value}
                                        className={
                                            form.data.cash_advance_deduct_mode === value
                                                ? 'rounded-lg bg-white px-2 py-1.5 text-center shadow-sm'
                                                : 'rounded-lg px-2 py-1.5 text-center hover:bg-white/60'
                                        }
                                    >
                                        <span
                                            className={
                                                form.data.cash_advance_deduct_mode === value
                                                    ? 'block font-medium text-violet-700'
                                                    : 'block text-slate-600'
                                            }
                                        >
                                            {label}
                                        </span>
                                        <span className="block text-xs text-slate-400">{hint}</span>
                                    </button>
                                ))}
                            </div>
                            <span className="mt-1 block text-xs text-slate-500">
                                {form.data.cash_advance_deduct_mode === 'full'
                                    ? 'Example: a ₱5,000 advance comes off the next cutoff in full. If that payslip cannot cover it all, the rest carries to the following payroll.'
                                    : 'Each advance is paid off a little every payroll.'}{' '}
                                An advance with its own amount set on the Cash Advances page ignores this.
                            </span>
                            {form.errors.cash_advance_deduct_mode && (
                                <span className="mt-1 block text-xs text-rose-600">
                                    {form.errors.cash_advance_deduct_mode}
                                </span>
                            )}
                        </div>
                        {form.data.cash_advance_deduct_mode === 'instalments' && (
                            <Field
                                label="Max deduction per month (₱)"
                                hint="Example: 1000 = deduct up to ₱500 per kinsena cutoff (½ of monthly max)"
                            >
                                <input
                                    type="number"
                                    step="0.01"
                                    min={0}
                                    className={inputClass}
                                    value={form.data.cash_advance_max_deduction}
                                    onChange={(e) =>
                                        form.setData(
                                            'cash_advance_max_deduction',
                                            Number(e.target.value),
                                        )
                                    }
                                />
                            </Field>
                        )}
                        <HelpBox>
                            Record cash advances in <strong>Cash Advances</strong>. Payroll will not
                            invent advances — it only deducts what HR encoded.
                        </HelpBox>
                    </Section>

                    <Section
                        icon={Gift}
                        title="Holiday & 13th Month"
                        tone="rose"
                        description="Automatic earnings when holiday/December rules apply."
                    >
                        <Field
                            label="Holiday pay multiplier"
                            hint="Example: 2.00 = holiday day pay = daily rate × 2 (extra = daily × 1)"
                        >
                            <input
                                type="number"
                                step="0.01"
                                min={1}
                                className={inputClass}
                                value={form.data.holiday_pay_multiplier}
                                onChange={(e) =>
                                    form.setData('holiday_pay_multiplier', Number(e.target.value))
                                }
                            />
                        </Field>
                        <Field
                            label="Night differential rate"
                            hint="Extra pay per hour worked between 10 PM and 6 AM, as a share of the hourly rate. 0.10 = 10% (Labor Code)."
                        >
                            <input
                                type="number"
                                step="0.01"
                                min={0}
                                max={1}
                                className={inputClass}
                                value={form.data.night_diff_rate}
                                onChange={(e) => form.setData('night_diff_rate', Number(e.target.value))}
                            />
                        </Field>
                        <Field
                            label="Paid leave days per year"
                            hint="Sick, vacation and emergency leave share this limit (Service Incentive Leave: 5). Leave beyond it is unpaid and counted as an absence."
                        >
                            <input
                                type="number"
                                step="1"
                                min={0}
                                className={inputClass}
                                value={form.data.paid_leave_days_per_year}
                                onChange={(e) => form.setData('paid_leave_days_per_year', Number(e.target.value))}
                            />
                        </Field>
                        <label className="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-3 py-3 text-sm">
                            <input
                                type="checkbox"
                                className="mt-1"
                                checked={form.data.auto_13th_month}
                                onChange={(e) => form.setData('auto_13th_month', e.target.checked)}
                            />
                            <span>
                                <span className="font-semibold text-slate-800">
                                    Auto-issue 13th month as separate payslips
                                </span>
                                <span className="mt-0.5 block text-slate-500">
                                    Split in two every 6 months: 1st half after June 2nd kinsena,
                                    2nd half after December 2nd kinsena. No deductions on 13th
                                    month payslips.
                                </span>
                            </span>
                        </label>
                        <Field
                            label="13th month divisor"
                            hint="PH rule: (total basic salary earned in the year) ÷ divisor. Usually 12. Full-year employee at ₱15,000/mo → ₱180,000 ÷ 12 = ₱15,000."
                        >
                            <input
                                type="number"
                                min={1}
                                className={inputClass}
                                value={form.data.thirteenth_month_divisor}
                                onChange={(e) =>
                                    form.setData(
                                        'thirteenth_month_divisor',
                                        Number(e.target.value),
                                    )
                                }
                            />
                        </Field>
                    </Section>

                    <Section
                        icon={PiggyBank}
                        title="Government Benefits"
                        tone="indigo"
                        description="Employee share as a percent of the monthly salary base. Defaults follow the current official rates."
                    >
                        <PercentField
                            label="SSS rate"
                            hint="Of the Monthly Salary Credit (monthly comp rounded to the nearest ₱500, floor ₱5,000, cap ₱35,000). Official: 5%."
                            value={form.data.sss_employee_rate}
                            onChange={(v) => form.setData('sss_employee_rate', v)}
                            error={form.errors.sss_employee_rate}
                        />
                        <PercentField
                            label="PhilHealth rate"
                            hint="Of monthly basic salary (floor ₱10,000, cap ₱100,000). Official: 2.5%."
                            value={form.data.philhealth_employee_rate}
                            onChange={(v) => form.setData('philhealth_employee_rate', v)}
                            error={form.errors.philhealth_employee_rate}
                        />
                        <div className="grid gap-3 sm:grid-cols-2">
                            <PercentField
                                label="Pag-IBIG rate"
                                hint={`Of monthly comp, capped at a ₱10,000 base — max ₱${(
                                    (10000 * form.data.pagibig_employee_rate) /
                                    100
                                ).toLocaleString()}/month. Official: 2%.`}
                                value={form.data.pagibig_employee_rate}
                                onChange={(v) => form.setData('pagibig_employee_rate', v)}
                                error={form.errors.pagibig_employee_rate}
                            />
                            <PercentField
                                label="Pag-IBIG rate (comp ≤ ₱1,500)"
                                hint="Used instead for low earners. Official: 1%."
                                value={form.data.pagibig_low_income_rate}
                                onChange={(v) => form.setData('pagibig_low_income_rate', v)}
                                error={form.errors.pagibig_low_income_rate}
                            />
                        </div>
                        <div className="space-y-3 border-t border-slate-100 pt-4">
                            <div>
                                <h3 className="text-sm font-semibold text-slate-800">
                                    Which payroll deducts each contribution
                                </h3>
                                <p className="text-xs text-slate-400">
                                    Split takes half of the monthly amount on each kinsena. Pick a
                                    single cutoff to take the whole month there instead.
                                </p>
                            </div>
                            <ScheduleField
                                label="SSS"
                                value={form.data.sss_deduct_on}
                                onChange={(v) => form.setData('sss_deduct_on', v)}
                                error={form.errors.sss_deduct_on}
                            />
                            <ScheduleField
                                label="PhilHealth"
                                value={form.data.philhealth_deduct_on}
                                onChange={(v) => form.setData('philhealth_deduct_on', v)}
                                error={form.errors.philhealth_deduct_on}
                            />
                            <ScheduleField
                                label="Pag-IBIG"
                                value={form.data.pagibig_deduct_on}
                                onChange={(v) => form.setData('pagibig_deduct_on', v)}
                                error={form.errors.pagibig_deduct_on}
                            />
                            <p className="text-xs text-slate-400">
                                See{' '}
                                <Link href="/government-benefits" className="underline">
                                    Government Benefits
                                </Link>{' '}
                                for monthly totals.
                            </p>
                        </div>
                    </Section>
                </div>
            </div>
        </>
    );
}

PayrollSettingsPage.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: '/dashboard' },
        { title: 'Payroll Settings', href: '/payroll-settings' },
    ],
};

const inputClass =
    'w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-blue-400';

function Section({
    icon: Icon,
    title,
    description,
    tone,
    children,
}: {
    icon: typeof Clock3;
    title: string;
    description: string;
    tone: string;
    children: React.ReactNode;
}) {
    const tones: Record<string, string> = {
        blue: 'bg-blue-100 text-blue-600',
        cyan: 'bg-cyan-100 text-cyan-600',
        orange: 'bg-orange-100 text-orange-600',
        violet: 'bg-violet-100 text-violet-600',
        rose: 'bg-rose-100 text-rose-600',
        indigo: 'bg-indigo-100 text-indigo-600',
        emerald: 'bg-emerald-100 text-emerald-600',
    };

    return (
        <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div className="mb-4 flex items-start gap-3">
                <div className={`rounded-xl p-2.5 ${tones[tone]}`}>
                    <Icon className="size-5" />
                </div>
                <div>
                    <h2 className="text-lg font-bold text-slate-900">{title}</h2>
                    <p className="text-sm text-slate-500">{description}</p>
                </div>
            </div>
            <div className="grid gap-3">{children}</div>
        </section>
    );
}

function Field({
    label,
    hint,
    children,
}: {
    label: string;
    hint?: string;
    children: React.ReactNode;
}) {
    return (
        <label className="block text-sm">
            <span className="mb-1.5 block font-medium text-slate-700">{label}</span>
            {children}
            {hint && <span className="mt-1 block text-xs text-slate-500">{hint}</span>}
        </label>
    );
}

function PercentField({
    label,
    hint,
    value,
    onChange,
    error,
}: {
    label: string;
    hint?: string;
    value: number;
    onChange: (value: number) => void;
    error?: string;
}) {
    return (
        <Field label={label} hint={hint}>
            <div className="relative">
                <input
                    type="number"
                    step="0.01"
                    min={0}
                    max={100}
                    className={`${inputClass} pr-9`}
                    value={value}
                    onChange={(e) => onChange(Number(e.target.value))}
                />
                <span className="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-slate-400">
                    %
                </span>
            </div>
            {error && <span className="mt-1 block text-xs text-red-600">{error}</span>}
        </Field>
    );
}

function HelpBox({ children }: { children: React.ReactNode }) {
    return (
        <div className="rounded-xl border border-dashed border-slate-200 bg-slate-50 px-3 py-2.5 text-xs leading-relaxed text-slate-600">
            {children}
        </div>
    );
}
