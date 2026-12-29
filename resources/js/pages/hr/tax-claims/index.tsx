import { Head, router, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { DataTable } from '@/components/data-table';
import type { Column } from '@/components/data-table';
import { FormDialog } from '@/components/form-dialog';
import { ExportButton } from '@/components/import-export';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { SelectField } from '@/components/select-field';
import { DateCell } from '@/components/table-cells';
import { FilterSelect } from '@/components/table-filters';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { PersonCell } from '@/components/user-avatar';
import { useCan } from '@/hooks/use-can';
import { useFormat } from '@/hooks/use-format';
import { useTranslation } from '@/hooks/use-translation';
import { monthNames } from '@/lib/months';
import { dashboard } from '@/routes';
import claimRoutes from '@/routes/hr/tax-claims';
import type { Paginated, TableFilters } from '@/types';

type Claim = {
    id: number;
    year: number;
    month: number | null;
    form: string;
    label: string;
    amount: string;
    created_at: string;
    employee: {
        employee_id: string;
        gender: 'male' | 'female' | null;
        user: { name: string; avatar: string | null };
    };
};

type Item = {
    key: string;
    form: string;
    group: string;
    label: string;
    limit: number | null;
};

export default function TaxClaims({
    claims,
    employees,
    items,
    filters,
}: {
    claims: Paginated<Claim>;
    employees: { id: number; name: string; employee_id: string }[];
    items: Record<string, Item[]>;
    filters: TableFilters;
}) {
    const { t, locale } = useTranslation();
    const { money } = useFormat();
    const can = useCan();
    const url = claimRoutes.index();
    const months = monthNames(locale);
    const years = Object.keys(items);
    const [formOpen, setFormOpen] = useState(false);
    const [deleting, setDeleting] = useState<Claim | null>(null);
    const form = useForm({
        employee_id: '',
        year: String(new Date().getFullYear()),
        month: String(new Date().getMonth() + 1),
        item: '',
        amount: '',
    });
    const canEdit =
        can('edit-employee-salaries') && can('manage-any-employee-salaries');

    const yearItems = items[form.data.year] ?? [];
    const groups = [...new Set(yearItems.map((item) => item.group))];

    const columns: Column<Claim>[] = [
        {
            key: 'employee',
            label: 'Employee',
            render: (c) => (
                <PersonCell
                    name={c.employee.user.name}
                    detail={c.employee.employee_id}
                    src={c.employee.user.avatar}
                    gender={c.employee.gender}
                />
            ),
        },
        {
            key: 'year',
            label: 'Month',
            sortable: true,
            render: (c) =>
                c.month
                    ? `${months[c.month - 1]} ${c.year}`
                    : `${c.year} · ${t('Previous employer (TP3)')}`,
        },
        {
            key: 'item',
            label: 'Relief',
            render: (c) => (
                <>
                    {t(c.label)}{' '}
                    <span className="text-muted-foreground">{c.form}</span>
                </>
            ),
        },
        {
            key: 'amount',
            label: 'Amount',
            sortable: true,
            render: (c) => (
                <span className="font-medium">{money(Number(c.amount))}</span>
            ),
        },
        {
            key: 'created_at',
            label: 'Created At',
            sortable: true,
            render: (c) => <DateCell value={c.created_at} />,
        },
    ];

    return (
        <>
            <Head title={t('Tax Reliefs (TP1)')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="Tax Reliefs (TP1)"
                    description="Reliefs employees claim on LHDN Form TP1. They lower the monthly tax (PCB) from the month they are entered for."
                    action={
                        <div className="flex flex-wrap gap-2">
                            <ExportButton
                                href={claimRoutes.export({ query: filters })}
                            />
                            {canEdit && (
                                <Button
                                    onClick={() => {
                                        form.clearErrors();
                                        setFormOpen(true);
                                    }}
                                >
                                    <Plus /> {t('Add Claim')}
                                </Button>
                            )}
                        </div>
                    }
                />

                <DataTable
                    data={claims}
                    columns={columns}
                    filters={filters}
                    url={url}
                    toolbar={
                        <>
                            {employees.length > 0 && (
                                <FilterSelect
                                    url={url}
                                    filters={filters}
                                    name="employee_id"
                                    label="All Employees"
                                    options={employees}
                                />
                            )}
                            <FilterSelect
                                url={url}
                                filters={filters}
                                name="year"
                                label="All Years"
                                options={years.map((y) => ({
                                    id: y,
                                    name: y,
                                }))}
                            />
                            <FilterSelect
                                url={url}
                                filters={filters}
                                name="month"
                                label="All Months"
                                options={months.map((name, i) => ({
                                    id: i + 1,
                                    name,
                                }))}
                            />
                        </>
                    }
                    actions={
                        canEdit
                            ? (claim) => (
                                  <Button
                                      variant="ghost"
                                      size="icon"
                                      aria-label={t('Delete')}
                                      onClick={() => setDeleting(claim)}
                                  >
                                      <Trash2 />
                                  </Button>
                              )
                            : undefined
                    }
                />
            </div>

            <FormDialog
                open={formOpen}
                onOpenChange={setFormOpen}
                title="Add Claim"
                description="Copy one item from the employee's Form TP1. For someone who joined this year, also enter what Form TP3 says they claimed with the previous employer."
                onSubmit={(e) => {
                    e.preventDefault();
                    form.submit(claimRoutes.store(), {
                        preserveScroll: true,
                        onSuccess: () => {
                            form.reset('item', 'amount');
                            setFormOpen(false);
                        },
                    });
                }}
                processing={form.processing}
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2 sm:col-span-2">
                        <Label htmlFor="claim-employee">{t('Employee')}</Label>
                        <SelectField
                            id="claim-employee"
                            required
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
                        <Label htmlFor="claim-year">{t('Year')}</Label>
                        <SelectField
                            id="claim-year"
                            value={form.data.year}
                            onChange={(e) =>
                                form.setData({
                                    ...form.data,
                                    year: e.target.value,
                                    item: '',
                                })
                            }
                        >
                            {years.map((year) => (
                                <option key={year} value={year}>
                                    {year}
                                </option>
                            ))}
                        </SelectField>
                        <InputError message={form.errors.year} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="claim-month">{t('Month')}</Label>
                        <SelectField
                            id="claim-month"
                            value={form.data.month}
                            onChange={(e) =>
                                form.setData('month', e.target.value)
                            }
                        >
                            {months.map((name, i) => (
                                <option key={name} value={i + 1}>
                                    {name}
                                </option>
                            ))}
                            <option value="">
                                {t('Previous employer (TP3)')}
                            </option>
                        </SelectField>
                        <InputError message={form.errors.month} />
                    </div>
                    <div className="grid gap-2 sm:col-span-2">
                        <Label htmlFor="claim-item">{t('Relief')}</Label>
                        <SelectField
                            id="claim-item"
                            required
                            value={form.data.item}
                            onChange={(e) =>
                                form.setData('item', e.target.value)
                            }
                        >
                            <option value="">{t('Select Relief')}</option>
                            {groups.map((group) => (
                                <optgroup key={group} label={t(group)}>
                                    {yearItems
                                        .filter((item) => item.group === group)
                                        .map((item) => (
                                            <option
                                                key={item.key}
                                                value={item.key}
                                            >
                                                {item.form} {t(item.label)}
                                                {item.limit !== null &&
                                                    ` (RM${item.limit.toLocaleString('en')})`}
                                            </option>
                                        ))}
                                </optgroup>
                            ))}
                        </SelectField>
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'In brackets: the most for the year. Items under one heading share its limit.',
                            )}
                        </p>
                        <InputError message={form.errors.item} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="claim-amount">{t('Amount')} (RM)</Label>
                        <Input
                            id="claim-amount"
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
                </div>
            </FormDialog>

            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                description="This claim will be deleted. If its month is already paid, the later months of the year take the tax back."
                onConfirm={() =>
                    deleting &&
                    router.delete(claimRoutes.destroy(deleting.id), {
                        preserveScroll: true,
                        onSuccess: () => setDeleting(null),
                    })
                }
            />
        </>
    );
}

TaxClaims.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Payroll Management', href: claimRoutes.index() },
        { title: 'Tax Reliefs (TP1)', href: claimRoutes.index() },
    ],
};
