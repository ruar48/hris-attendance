import { Head, useForm } from '@inertiajs/react';
import { Banknote, Pencil, X } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { EmployeeCombobox  } from '@/components/employee-combobox';
import type {EmployeeOption} from '@/components/employee-combobox';
import { formatPeso } from '@/lib/money';

type Advance = {
    id: number;
    employee_id: number;
    employee_name: string | null;
    employee_code: string | null;
    amount: number;
    balance: number;
    deduction_per_payroll: number | null;
    effective_deduction: number;
    amount_locked: boolean;
    deduct_starting: string | null;
    deduct_starting_label: string | null;
    released_at: string | null;
    status: string;
    notes: string | null;
};

type Plan = 'instalments' | 'full';

const MONTHS = [
    'January',
    'February',
    'March',
    'April',
    'May',
    'June',
    'July',
    'August',
    'September',
    'October',
    'November',
    'December',
];

const pad = (n: number) => String(n).padStart(2, '0');

/** Start of the kinsena cutoff that holds this date: the 1st or the 16th. */
function cutoffStart(date: string): string {
    const [y, m, d] = date.split('-').map(Number);

    if (!y || !m || !d) {
        return '';
    }

    return `${y}-${pad(m)}-${d <= 15 ? '01' : '16'}`;
}

function cutoffLabel(start: string): string {
    const [y, m, d] = start.split('-').map(Number);
    const lastDay = new Date(y, m, 0).getDate();
    const month = `${MONTHS[m - 1]} ${y}`;

    return d === 1 ? `${month} · 1st Kinsena (1–15)` : `${month} · 2nd Kinsena (16–${lastDay})`;
}

/** The kinsena cutoffs payroll could start collecting from, oldest first. */
function cutoffOptions(from: string, count = 12, include?: string | null): string[] {
    const first = cutoffStart(from);

    if (!first) {
        return include ? [include] : [];
    }

    let [y, m, d] = first.split('-').map(Number);
    const options: string[] = [];

    for (let i = 0; i < count; i++) {
        options.push(`${y}-${pad(m)}-${pad(d)}`);

        if (d === 1) {
            d = 16;
        } else {
            d = 1;
            m += 1;

            if (m > 12) {
                m = 1;
                y += 1;
            }
        }
    }

    // Keep a saved cutoff selectable even when it sits outside the window.
    if (include && !options.includes(include)) {
        options.push(include);
        options.sort();
    }

    return options;
}

const today = () => new Date().toISOString().slice(0, 10);

type Props = {
    advances: Advance[];
    employees: EmployeeOption[];
    defaultDeduction: number;
    autoDeduct: boolean;
    /** Payroll Settings → Cash Advance → Default deduction. */
    defaultMode: Plan;
};

export default function CashAdvancesIndex({
    advances,
    employees,
    defaultDeduction,
    autoDeduct,
    defaultMode,
}: Props) {
    const [editing, setEditing] = useState<Advance | null>(null);
    const [plan, setPlan] = useState<Plan>(defaultMode);

    const blankForm = {
        employee_id: employees[0]?.id?.toString() ?? '',
        amount: '1000',
        deduction_per_payroll: '',
        deduct_starting: cutoffStart(today()),
        released_at: today(),
        notes: '',
    };

    const form = useForm({ ...blankForm });

    // Preview how the advance will actually be paid off. Once payroll has
    // collected some of it, what's left to clear is the balance, not the amount.
    const owed =
        editing && editing.amount_locked ? editing.balance : Number(form.data.amount) || 0;
    // A blank instalment falls back to the settings default, which may itself
    // be "the whole balance in one cutoff".
    const fallbackInstalment = defaultMode === 'full' ? owed : defaultDeduction;
    const instalment =
        plan === 'full' ? owed : Number(form.data.deduction_per_payroll) || fallbackInstalment;
    const runs = instalment > 0 ? Math.ceil(owed / instalment) : 0;

    // Payroll can start collecting from the cutoff the money was released in.
    const startOptions = cutoffOptions(
        form.data.released_at || today(),
        12,
        editing ? editing.deduct_starting : null,
    );
    const startLabel = form.data.deduct_starting ? cutoffLabel(form.data.deduct_starting) : '';

    // Already collected by payroll — this part cannot be edited away.
    const collected = editing ? Math.round((editing.amount - editing.balance) * 100) / 100 : 0;

    const changeReleasedAt = (value: string) => {
        const earliest = cutoffStart(value);

        form.setData((data) => ({
            ...data,
            released_at: value,
            // A start cutoff before the release date makes no sense — move it up.
            deduct_starting:
                earliest && data.deduct_starting < earliest ? earliest : data.deduct_starting,
        }));
    };

    const cancelEdit = () => {
        form.setData({ ...blankForm });
        form.clearErrors();
        setPlan(defaultMode);
        setEditing(null);
    };

    const startEdit = (advance: Advance) => {
        const releasedAt = advance.released_at ?? today();
        const owedNow = advance.amount_locked ? advance.balance : advance.amount;

        form.setData({
            employee_id: String(advance.employee_id),
            amount: String(advance.amount),
            deduction_per_payroll:
                advance.deduction_per_payroll === null ? '' : String(advance.deduction_per_payroll),
            deduct_starting: advance.deduct_starting ?? cutoffStart(releasedAt),
            released_at: releasedAt,
            notes: advance.notes ?? '',
        });
        setPlan(
            advance.deduction_per_payroll === null
                ? defaultMode
                : advance.deduction_per_payroll >= owedNow
                  ? 'full'
                  : 'instalments',
        );
        form.clearErrors();
        setEditing(advance);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        // "All at once" is just an instalment as big as what is still owed.
        form.transform((data) => ({
            ...data,
            deduction_per_payroll: plan === 'full' ? String(owed) : data.deduction_per_payroll,
        }));

        const options = {
            preserveScroll: true,
            onError: (errors: Record<string, string>) => {
                const messages = Object.values(errors);

                toast.error(
                    messages.length === 1 ? messages[0] : `Please fix ${messages.length} fields.`,
                );
            },
        };

        if (editing) {
            form.put(`/cash-advances/${editing.id}`, { ...options, onSuccess: () => cancelEdit() });
        } else {
            form.post('/cash-advances', { ...options, onSuccess: () => form.reset('notes') });
        }
    };

    return (
        <>
            <Head title="Cash Advances" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div>
                    <h1 className="text-2xl font-bold text-slate-900">Cash Advances</h1>
                    <p className="mt-1 text-sm text-slate-500">
                        {autoDeduct ? (
                            <>
                                {defaultMode === 'full' ? (
                                    <>
                                        By default payroll deducts the <strong>whole advance</strong> in
                                        one cutoff.
                                    </>
                                ) : (
                                    <>
                                        Payroll deducts <strong>{formatPeso(defaultDeduction)}</strong> per
                                        run by default.
                                    </>
                                )}{' '}
                                Choose which payroll starts collecting each advance, and whether it comes
                                off all at once or in instalments.
                            </>
                        ) : (
                            <>
                                Auto-deduction is currently <strong>off</strong> in Payroll Settings, so
                                these balances will not be collected.
                            </>
                        )}
                    </p>
                </div>

                <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div className="mb-4 flex items-center gap-2">
                        <div className="rounded-xl bg-violet-100 p-2 text-violet-600">
                            {editing ? <Pencil className="size-4" /> : <Banknote className="size-4" />}
                        </div>
                        <h2 className="text-lg font-semibold text-slate-900">
                            {editing
                                ? `Edit advance — ${editing.employee_name ?? 'employee'}`
                                : 'Add Cash Advance'}
                        </h2>
                    </div>
                    {editing && (
                        <div className="mb-4 grid gap-3 rounded-xl bg-slate-50 px-4 py-3 text-sm sm:grid-cols-3">
                            <div>
                                <span className="block text-xs text-slate-500">Borrower</span>
                                <span className="font-medium text-slate-800">
                                    {editing.employee_code} — {editing.employee_name}
                                </span>
                            </div>
                            {editing.amount_locked && (
                                <div>
                                    <span className="block text-xs text-slate-500">Amount borrowed</span>
                                    <span className="font-medium text-slate-800">
                                        {formatPeso(editing.amount)}
                                    </span>
                                </div>
                            )}
                            <div>
                                <span className="block text-xs text-slate-500">
                                    Balance{collected > 0 ? ` (${formatPeso(collected)} collected)` : ''}
                                </span>
                                <span className="font-medium text-violet-700">
                                    {formatPeso(editing.balance)}
                                </span>
                            </div>
                            <p className="text-xs text-slate-500 sm:col-span-3">
                                {editing.amount_locked ? (
                                    <>
                                        Payroll already collected {formatPeso(collected)} on this advance, so
                                        the amount is locked. Only the deduction and the payroll it starts
                                        from can still be changed.
                                    </>
                                ) : (
                                    <>
                                        Nothing has been deducted yet, so the amount can still be corrected.
                                        The borrower cannot be changed.
                                    </>
                                )}
                            </p>
                        </div>
                    )}
                    <form className="grid gap-4 md:grid-cols-2" onSubmit={submit}>
                        {!editing && (
                            <div className="text-sm">
                                <span className="mb-1.5 block text-slate-600">Employee</span>
                                <EmployeeCombobox
                                    employees={employees}
                                    value={form.data.employee_id}
                                    onChange={(id) => form.setData('employee_id', id)}
                                />
                                {form.errors.employee_id && (
                                    <span className="mt-1 block text-xs text-rose-600">
                                        {form.errors.employee_id}
                                    </span>
                                )}
                            </div>
                        )}
                        {(!editing || !editing.amount_locked) && (
                            <label className="text-sm">
                                <span className="mb-1.5 block text-slate-600">Amount (₱)</span>
                                <input
                                    type="number"
                                    min={1}
                                    step="0.01"
                                    className="w-full rounded-xl border border-slate-200 px-3 py-2.5"
                                    value={form.data.amount}
                                    onChange={(e) => form.setData('amount', e.target.value)}
                                    required
                                />
                                {form.errors.amount && (
                                    <span className="mt-1 block text-xs text-rose-600">
                                        {form.errors.amount}
                                    </span>
                                )}
                            </label>
                        )}
                        {!editing && (
                            <label className="text-sm">
                                <span className="mb-1.5 block text-slate-600">Released Date</span>
                                <input
                                    type="date"
                                    className="w-full rounded-xl border border-slate-200 px-3 py-2.5"
                                    value={form.data.released_at}
                                    onChange={(e) => changeReleasedAt(e.target.value)}
                                    required
                                />
                            </label>
                        )}
                        <label className="text-sm">
                            <span className="mb-1.5 block text-slate-600">Start deducting on payroll</span>
                            <select
                                className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5"
                                value={form.data.deduct_starting}
                                onChange={(e) => form.setData('deduct_starting', e.target.value)}
                            >
                                {startOptions.map((start, index) => (
                                    <option key={start} value={start}>
                                        {cutoffLabel(start)}
                                        {index === 0 && start === cutoffStart(form.data.released_at || today())
                                            ? ' — next payday'
                                            : ''}
                                    </option>
                                ))}
                            </select>
                            {form.errors.deduct_starting ? (
                                <span className="mt-1 block text-xs text-rose-600">
                                    {form.errors.deduct_starting}
                                </span>
                            ) : (
                                <span className="mt-1 block text-xs text-slate-500">
                                    Payrolls before this cutoff will not touch the advance.
                                </span>
                            )}
                        </label>
                        <div className="text-sm">
                            <span className="mb-1.5 block text-slate-600">How to deduct</span>
                            <div className="grid grid-cols-2 gap-1 rounded-xl border border-slate-200 bg-slate-50 p-1">
                                {(
                                    [
                                        ['full', 'All at once'],
                                        ['instalments', 'Instalments'],
                                    ] as const
                                ).map(([value, label]) => (
                                    <button
                                        key={value}
                                        type="button"
                                        onClick={() => setPlan(value)}
                                        aria-pressed={plan === value}
                                        className={
                                            plan === value
                                                ? 'rounded-lg bg-white px-3 py-1.5 font-medium text-violet-700 shadow-sm'
                                                : 'rounded-lg px-3 py-1.5 text-slate-500 hover:text-slate-700'
                                        }
                                    >
                                        {label}
                                    </button>
                                ))}
                            </div>
                            {plan === 'full' && (
                                <span className="mt-1 block text-xs text-slate-500">
                                    {owed > 0
                                        ? `The whole ${formatPeso(owed)} comes off the ${startLabel} payroll.`
                                        : 'The whole amount comes off one payroll.'}
                                </span>
                            )}
                        </div>
                        {plan === 'instalments' && (
                            <label className="text-sm">
                                <span className="mb-1.5 block text-slate-600">Deduct per payroll (₱)</span>
                                <input
                                    type="number"
                                    min={1}
                                    step="0.01"
                                    className="w-full rounded-xl border border-slate-200 px-3 py-2.5"
                                    value={form.data.deduction_per_payroll}
                                    onChange={(e) => form.setData('deduction_per_payroll', e.target.value)}
                                    placeholder={
                                        defaultMode === 'full'
                                            ? 'Amount per payroll'
                                            : `Default: ${formatPeso(defaultDeduction)}`
                                    }
                                    required={defaultMode === 'full'}
                                />
                                {form.errors.deduction_per_payroll ? (
                                    <span className="mt-1 block text-xs text-rose-600">
                                        {form.errors.deduction_per_payroll}
                                    </span>
                                ) : (
                                    <span className="mt-1 block text-xs text-slate-500">
                                        {owed > 0 && instalment > 0
                                            ? `${formatPeso(instalment)} every payroll from ${startLabel} — about ${runs} run${runs === 1 ? '' : 's'} to clear${editing ? ' the balance' : ''}.`
                                            : 'Leave blank to use the payroll-settings default.'}
                                    </span>
                                )}
                            </label>
                        )}
                        {plan === 'full' && form.errors.deduction_per_payroll && (
                            <span className="block text-xs text-rose-600 md:col-span-2">
                                {form.errors.deduction_per_payroll}
                            </span>
                        )}
                        {!editing && (
                            <>
                                <label className="text-sm">
                                    <span className="mb-1.5 block text-slate-600">Notes</span>
                                    <input
                                        className="w-full rounded-xl border border-slate-200 px-3 py-2.5"
                                        value={form.data.notes}
                                        onChange={(e) => form.setData('notes', e.target.value)}
                                        placeholder="Optional"
                                    />
                                </label>
                            </>
                        )}
                        <div className="flex items-center gap-3 md:col-span-2">
                            <button
                                type="submit"
                                disabled={form.processing}
                                className="rounded-xl bg-violet-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-violet-700 disabled:opacity-60"
                            >
                                {editing ? 'Save Changes' : 'Save Cash Advance'}
                            </button>
                            {editing && (
                                <button
                                    type="button"
                                    onClick={cancelEdit}
                                    className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-50"
                                >
                                    <X className="size-4" />
                                    Cancel
                                </button>
                            )}
                        </div>
                    </form>
                </section>

                <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <table className="min-w-full text-left text-sm">
                        <thead className="border-b border-slate-200 bg-slate-50 text-slate-500">
                            <tr>
                                <th className="px-4 py-3 font-medium">Employee</th>
                                <th className="px-4 py-3 font-medium">Amount</th>
                                <th className="px-4 py-3 font-medium">Balance</th>
                                <th className="px-4 py-3 font-medium">Per Payroll</th>
                                <th className="px-4 py-3 font-medium">Deduct From</th>
                                <th className="px-4 py-3 font-medium">Released</th>
                                <th className="px-4 py-3 font-medium">Status</th>
                                <th className="px-4 py-3 font-medium">Notes</th>
                                <th className="px-4 py-3 text-right font-medium">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {advances.map((advance) => (
                                <tr key={advance.id} className="border-b border-slate-100 last:border-0">
                                    <td className="px-4 py-3">
                                        <div className="font-medium text-slate-800">
                                            {advance.employee_name}
                                        </div>
                                        <div className="text-xs text-slate-400">
                                            {advance.employee_code}
                                        </div>
                                    </td>
                                    <td className="px-4 py-3">{formatPeso(advance.amount)}</td>
                                    <td className="px-4 py-3 font-semibold text-violet-700">
                                        {formatPeso(advance.balance)}
                                    </td>
                                    <td className="px-4 py-3">
                                        <span className="text-slate-700">
                                            {formatPeso(advance.effective_deduction)}
                                        </span>
                                        {advance.deduction_per_payroll === null ? (
                                            <span className="block text-xs text-slate-400">
                                                {defaultMode === 'full' ? 'all at once (default)' : 'default'}
                                            </span>
                                        ) : (
                                            advance.deduction_per_payroll >=
                                                (advance.amount_locked ? advance.balance : advance.amount) && (
                                                <span className="block text-xs text-slate-400">all at once</span>
                                            )
                                        )}
                                    </td>
                                    <td className="px-4 py-3 text-slate-600">
                                        {advance.deduct_starting_label ?? (
                                            <span className="text-slate-400">Next payroll</span>
                                        )}
                                    </td>
                                    <td className="px-4 py-3 text-slate-600">{advance.released_at}</td>
                                    <td className="px-4 py-3">
                                        <span
                                            className={
                                                advance.status === 'active'
                                                    ? 'rounded-full bg-amber-100 px-2.5 py-1 text-xs font-medium text-amber-700'
                                                    : 'rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-medium text-emerald-700'
                                            }
                                        >
                                            {advance.status}
                                        </span>
                                    </td>
                                    <td className="px-4 py-3 text-slate-500">{advance.notes ?? '—'}</td>
                                    <td className="px-4 py-3">
                                        <div className="flex justify-end">
                                            <button
                                                type="button"
                                                onClick={() => startEdit(advance)}
                                                className="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100"
                                            >
                                                <Pencil className="size-3.5" />
                                                Edit
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </section>
            </div>
        </>
    );
}

CashAdvancesIndex.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: '/dashboard' },
        { title: 'Cash Advances', href: '/cash-advances' },
    ],
};
