import { useForm } from '@inertiajs/react';
import { FormDialog } from '@/components/form-dialog';
import InputError from '@/components/input-error';
import { SelectField } from '@/components/select-field';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import salaryRoutes from '@/routes/hr/employee-salaries';

export type TaxOpening = {
    year: number;
    previous_employer: boolean;
    gross: string;
    epf: string;
    pcb: string;
    zakat: string;
};

const FIGURES = [
    ['gross', 'Taxable pay so far'],
    ['epf', 'Employee EPF so far'],
    ['pcb', 'PCB so far'],
    ['zakat', 'Zakat so far'],
] as const;

/**
 * Pay and tax from earlier in the year that this system did not run: a previous employer (TP3) or our own old payroll.
 */
export function TaxOpeningDialog({
    salaryId,
    employeeName,
    openings,
    onClose,
}: {
    salaryId: number;
    employeeName: string;
    openings: TaxOpening[];
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const saved = (year: number, previous: boolean) => {
        const found = openings.find(
            (o) => o.year === year && o.previous_employer === previous,
        );

        return {
            year,
            previous_employer: previous,
            gross: found?.gross ?? '0',
            epf: found?.epf ?? '0',
            pcb: found?.pcb ?? '0',
            zakat: found?.zakat ?? '0',
        };
    };
    const form = useForm(saved(new Date().getFullYear(), true));

    return (
        <FormDialog
            open
            onOpenChange={(open) => !open && onClose()}
            title="Pay from earlier in the year"
            description="So this year's tax counts what was paid before this payroll started. Copy the figures from Form TP3 or the old payroll."
            onSubmit={(e) => {
                e.preventDefault();
                form.submit(salaryRoutes.opening(salaryId), {
                    preserveScroll: true,
                    onSuccess: onClose,
                });
            }}
            processing={form.processing}
        >
            <div className="text-sm font-medium">{employeeName}</div>
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label htmlFor="opening-year">{t('Year')}</Label>
                    <Input
                        id="opening-year"
                        type="number"
                        value={form.data.year}
                        onChange={(e) =>
                            form.setData(
                                saved(
                                    Number(e.target.value),
                                    form.data.previous_employer,
                                ),
                            )
                        }
                    />
                    <InputError message={form.errors.year} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="opening-source">{t('Paid by')}</Label>
                    <SelectField
                        id="opening-source"
                        value={form.data.previous_employer ? '1' : '0'}
                        onChange={(e) =>
                            form.setData(
                                saved(form.data.year, e.target.value === '1'),
                            )
                        }
                    >
                        <option value="1">{t('A previous employer')}</option>
                        <option value="0">
                            {t('This company, before this system')}
                        </option>
                    </SelectField>
                </div>
                {FIGURES.map(([field, label]) => (
                    <div key={field} className="grid gap-2">
                        <Label htmlFor={`opening-${field}`}>{t(label)}</Label>
                        <Input
                            id={`opening-${field}`}
                            type="number"
                            min="0"
                            step="0.01"
                            value={form.data[field]}
                            onChange={(e) =>
                                form.setData(field, e.target.value)
                            }
                        />
                        <InputError message={form.errors[field]} />
                    </div>
                ))}
            </div>
        </FormDialog>
    );
}
