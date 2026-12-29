import { router, useForm } from '@inertiajs/react';
import { CalendarClock, Plus, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { SelectField } from '@/components/select-field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFormat } from '@/hooks/use-format';
import { useTranslation } from '@/hooks/use-translation';
import entryRoutes from '@/routes/hr/payroll-runs/entries';

export type PayrollEntry = {
    id: number;
    employee: string;
    kind: string;
    label: string;
    amount: string;
    from_attendance: boolean;
};

/** Kinds taken from pay instead of added to it. */
const MINUS = ['absence', 'deduction'];

/**
 * One payroll run's extra pay and deductions: add them by hand, take them from attendance, or remove them.
 */
export function PayrollEntries({
    runId,
    entries,
    kinds,
    employees,
    editable,
    hasAttendance,
}: {
    runId: number;
    entries: PayrollEntry[];
    kinds: Record<string, string>;
    employees: { id: number; name: string; employee_id: string }[];
    editable: boolean;
    hasAttendance: boolean;
}) {
    const { t } = useTranslation();
    const { money } = useFormat();
    const form = useForm({
        employee_id: '',
        kind: 'bonus',
        description: '',
        amount: '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.submit(entryRoutes.store(runId), {
            preserveScroll: true,
            onSuccess: () => form.reset('employee_id', 'description', 'amount'),
        });
    };

    return (
        <div className="grid gap-6">
            {editable && (
                <form
                    noValidate
                    onSubmit={submit}
                    className="grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
                >
                    <div className="grid gap-2">
                        <Label htmlFor="entry-employee">{t('Employee')}</Label>
                        <SelectField
                            id="entry-employee"
                            value={form.data.employee_id}
                            onChange={(e) =>
                                form.setData('employee_id', e.target.value)
                            }
                        >
                            <option value="">{t('Select Employee')}</option>
                            {employees.map((employee) => (
                                <option key={employee.id} value={employee.id}>
                                    {employee.name} ({employee.employee_id})
                                </option>
                            ))}
                        </SelectField>
                        <InputError message={form.errors.employee_id} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="entry-kind">{t('Type')}</Label>
                        <SelectField
                            id="entry-kind"
                            value={form.data.kind}
                            onChange={(e) =>
                                form.setData('kind', e.target.value)
                            }
                        >
                            {Object.entries(kinds).map(([kind, label]) => (
                                <option key={kind} value={kind}>
                                    {t(label)}
                                </option>
                            ))}
                        </SelectField>
                        <InputError message={form.errors.kind} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="entry-amount">{t('Amount')}</Label>
                        <Input
                            id="entry-amount"
                            type="number"
                            min="0"
                            step="0.01"
                            value={form.data.amount}
                            onChange={(e) =>
                                form.setData('amount', e.target.value)
                            }
                        />
                        <InputError message={form.errors.amount} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="entry-description">
                            {t('Name on the payslip (optional)')}
                        </Label>
                        <Input
                            id="entry-description"
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData('description', e.target.value)
                            }
                        />
                        <InputError message={form.errors.description} />
                    </div>
                    <div className="flex flex-wrap gap-2 sm:col-span-2">
                        <Button type="submit" disabled={form.processing}>
                            <Plus /> {t('Add')}
                        </Button>
                        {hasAttendance && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() =>
                                    router.post(
                                        entryRoutes.attendance(runId),
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                <CalendarClock />{' '}
                                {t('Get overtime and absence from attendance')}
                            </Button>
                        )}
                    </div>
                </form>
            )}

            {entries.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('Nothing extra in this payroll run.')}
                </p>
            ) : (
                <ul className="divide-y rounded-lg border text-sm">
                    {entries.map((entry) => {
                        const minus = MINUS.includes(entry.kind);

                        return (
                            <li
                                key={entry.id}
                                className="flex items-center gap-3 p-3"
                            >
                                <div className="min-w-0 flex-1">
                                    <div className="font-medium">
                                        {entry.employee}
                                    </div>
                                    <div className="text-muted-foreground">
                                        {t(entry.label)}
                                        {entry.from_attendance &&
                                            ` · ${t('From attendance')}`}
                                    </div>
                                </div>
                                <span
                                    className={`font-semibold whitespace-nowrap ${minus ? 'text-destructive' : ''}`}
                                >
                                    {minus && '−'}
                                    {money(Number(entry.amount))}
                                </span>
                                {editable && (
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        aria-label={t('Delete')}
                                        onClick={() =>
                                            router.delete(
                                                entryRoutes.destroy([
                                                    runId,
                                                    entry.id,
                                                ]),
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        <Trash2 />
                                    </Button>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}
