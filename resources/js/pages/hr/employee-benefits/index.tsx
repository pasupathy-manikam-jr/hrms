import { Head, router, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { DataTable } from '@/components/data-table';
import type { Column } from '@/components/data-table';
import { FormDialog } from '@/components/form-dialog';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { SelectField } from '@/components/select-field';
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
import benefitRoutes from '@/routes/hr/employee-benefits';
import type { Paginated, TableFilters } from '@/types';

type Benefit = {
    id: number;
    year: number;
    kind: 'bik' | 'vola';
    description: string;
    start_month: number;
    end_month: number;
    basis: 'monthly' | 'total';
    amount: string;
    /** Added to the pay PCB is worked out on, each month. */
    taxed: string;
    employee: {
        employee_id: string;
        gender: 'male' | 'female' | null;
        user: { name: string; avatar: string | null };
    };
};

const KINDS = {
    bik: 'Benefit in kind',
    vola: 'Living accommodation',
} as const;

export default function EmployeeBenefits({
    benefits,
    employees,
    years,
    filters,
}: {
    benefits: Paginated<Benefit>;
    employees: { id: number; name: string; employee_id: string }[];
    years: number[];
    filters: TableFilters;
}) {
    const { t, locale } = useTranslation();
    const { money } = useFormat();
    const can = useCan();
    const url = benefitRoutes.index();
    const months = monthNames(locale);
    const [formOpen, setFormOpen] = useState(false);
    const [deleting, setDeleting] = useState<Benefit | null>(null);
    const form = useForm({
        employee_id: '',
        kind: 'bik',
        description: '',
        year: String(new Date().getFullYear()),
        start_month: String(new Date().getMonth() + 1),
        end_month: '12',
        basis: 'total',
        amount: '',
    });
    const canEdit =
        can('edit-employee-salaries') && can('manage-any-employee-salaries');

    const columns: Column<Benefit>[] = [
        {
            key: 'employee',
            label: 'Employee',
            render: (b) => (
                <PersonCell
                    name={b.employee.user.name}
                    detail={b.employee.employee_id}
                    src={b.employee.user.avatar}
                    gender={b.employee.gender}
                />
            ),
        },
        {
            key: 'description',
            label: 'Benefit',
            render: (b) => (
                <>
                    <div>{b.description}</div>
                    <div className="text-xs text-muted-foreground">
                        {t(KINDS[b.kind])}
                    </div>
                </>
            ),
        },
        {
            key: 'year',
            label: 'Months',
            sortable: true,
            render: (b) =>
                `${months[b.start_month - 1]} – ${months[b.end_month - 1]} ${b.year}`,
        },
        {
            key: 'amount',
            label: 'Value',
            render: (b) =>
                `${money(Number(b.amount))} ${t(b.basis === 'total' ? 'in total' : 'a month')}`,
        },
        {
            key: 'taxed',
            label: 'Taxed Each Month',
            render: (b) => (
                <span className="font-medium">{money(Number(b.taxed))}</span>
            ),
        },
    ];

    const monthField = (key: 'start_month' | 'end_month', label: string) => (
        <div className="grid gap-2">
            <Label htmlFor={`benefit-${key}`}>{t(label)}</Label>
            <SelectField
                id={`benefit-${key}`}
                value={form.data[key]}
                onChange={(e) => form.setData(key, e.target.value)}
            >
                {months.map((name, i) => (
                    <option key={name} value={i + 1}>
                        {name}
                    </option>
                ))}
            </SelectField>
            <InputError message={form.errors[key]} />
        </div>
    );

    return (
        <>
            <Head title={t('Benefits in Kind')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="Benefits in Kind"
                    description="Company cars, housing and other benefits. They are taxed every month (PCB) but are not part of gross or net pay."
                    action={
                        canEdit && (
                            <Button
                                onClick={() => {
                                    form.clearErrors();
                                    setFormOpen(true);
                                }}
                            >
                                <Plus /> {t('Add Benefit')}
                            </Button>
                        )
                    }
                />

                <DataTable
                    data={benefits}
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
                                    name: String(y),
                                }))}
                            />
                        </>
                    }
                    actions={
                        canEdit
                            ? (benefit) => (
                                  <Button
                                      variant="ghost"
                                      size="icon"
                                      aria-label={t('Delete')}
                                      onClick={() => setDeleting(benefit)}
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
                title="Add Benefit"
                description="Enter only the taxable value, by LHDN's public rulings on benefits in kind and living accommodation. It ends with the year: enter it again for the next one."
                onSubmit={(e) => {
                    e.preventDefault();
                    form.submit(benefitRoutes.store(), {
                        preserveScroll: true,
                        onSuccess: () => {
                            form.reset('description', 'amount');
                            setFormOpen(false);
                        },
                    });
                }}
                processing={form.processing}
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2">
                        <Label htmlFor="benefit-employee">
                            {t('Employee')}
                        </Label>
                        <SelectField
                            id="benefit-employee"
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
                        <Label htmlFor="benefit-kind">{t('Type')}</Label>
                        <SelectField
                            id="benefit-kind"
                            value={form.data.kind}
                            onChange={(e) =>
                                form.setData('kind', e.target.value)
                            }
                        >
                            {Object.entries(KINDS).map(([kind, label]) => (
                                <option key={kind} value={kind}>
                                    {t(label)}
                                </option>
                            ))}
                        </SelectField>
                        <InputError message={form.errors.kind} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="benefit-description">
                            {t('Description')}
                        </Label>
                        <Input
                            id="benefit-description"
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData('description', e.target.value)
                            }
                        />
                        <InputError message={form.errors.description} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="benefit-year">{t('Year')}</Label>
                        <SelectField
                            id="benefit-year"
                            value={form.data.year}
                            onChange={(e) =>
                                form.setData('year', e.target.value)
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
                    {monthField('start_month', 'First Month')}
                    {monthField('end_month', 'Last Month')}
                    <div className="grid gap-2">
                        <Label htmlFor="benefit-basis">{t('Value Is')}</Label>
                        <SelectField
                            id="benefit-basis"
                            value={form.data.basis}
                            onChange={(e) =>
                                form.setData('basis', e.target.value)
                            }
                        >
                            <option value="total">
                                {t('The total for these months')}
                            </option>
                            <option value="monthly">{t('Per month')}</option>
                        </SelectField>
                        <InputError message={form.errors.basis} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="benefit-amount">
                            {t('Value')} (RM)
                        </Label>
                        <Input
                            id="benefit-amount"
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
                description="This benefit will no longer be taxed. Months already paid keep it."
                onConfirm={() =>
                    deleting &&
                    router.delete(benefitRoutes.destroy(deleting.id), {
                        preserveScroll: true,
                        onSuccess: () => setDeleting(null),
                    })
                }
            />
        </>
    );
}

EmployeeBenefits.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Payroll Management', href: benefitRoutes.index() },
        { title: 'Benefits in Kind', href: benefitRoutes.index() },
    ],
};
