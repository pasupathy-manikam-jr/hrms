import { Head, Link } from '@inertiajs/react';
import { Mail } from 'lucide-react';
import { useEffect, useState } from 'react';
import HrmWordmark from '@/components/hrm-wordmark';
import hiring from '../../images/sales/hiring.webp';
import leave from '../../images/sales/leave.webp';
import phoneLeave from '../../images/sales/phone-leave.webp';
import phonePayslip from '../../images/sales/phone-payslip.webp';
import { login, samplePayslip } from '@/routes';

type Payslip = Record<
    'salary' | 'bonus' | 'epf' | 'socso' | 'eis' | 'pcb' | 'net' | 'employer',
    number
>;

const rm = (sen: number) =>
    (sen < 0 ? '−' : '') +
    (Math.abs(sen) / 100).toLocaleString('en-MY', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

// LHDN's worked example for 2027; StatutoryContributionsTest checks the app against every figure.
const LHDN_EXAMPLE = [
    ['January, RM5,500 salary', '95.00'],
    ['February', '95.00'],
    ['March, with tax relief claims', '93.20'],
    ['April, with more relief claims', '91.20'],
    ['April, with an RM8,250 bonus as well', '668.70'],
];

const INCLUDED = [
    [
        'Payroll',
        'Payslips, overtime, unpaid leave, bonuses, people who join or leave mid-month, and pay rises with a start date.',
    ],
    [
        'Tax and statutory',
        'EPF, SOCSO, EIS and PCB, the PCB and PERKESO files, and EA forms.',
    ],
    [
        'Attendance',
        'Clock in and out, shifts, timesheets and records from fingerprint machines.',
    ],
    [
        'Leave',
        'Leave types, balances, approvals and public holidays for each branch.',
    ],
    [
        'Employees',
        'Profiles, documents, contracts, promotions, transfers, warnings and resignations.',
    ],
    [
        'Hiring',
        'Job adverts, interviews, offer letters and first-day checklists.',
    ],
    [
        'Performance and training',
        'Goals, reviews, courses, results and certificates.',
    ],
    [
        'Company',
        'Branches, organisation chart, announcements, meetings and company assets.',
    ],
    [
        'Your own site',
        'Your staff data is kept apart from other companies’, and you choose who sees what.',
    ],
];

const FIELD =
    'h-12 w-full rounded-lg bg-white px-3 text-base text-slate-900 outline-none focus-visible:ring-4 focus-visible:ring-yellow-300';
const BAND = 'px-4 py-14 sm:px-6 md:py-20 lg:px-8';
const WRAP = 'mx-auto max-w-6xl';
const TITLE =
    'text-3xl leading-tight font-extrabold tracking-tight md:text-4xl';

function WhatsAppLogo({ className }: { className?: string }) {
    return (
        <svg
            viewBox="0 0 24 24"
            fill="currentColor"
            aria-hidden="true"
            className={className}
        >
            <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413Z" />
        </svg>
    );
}

function ContactButtons({
    whatsapp,
    email,
}: {
    whatsapp: string;
    email: string;
}) {
    const text =
        'Hi, I would like to know more about your HR and payroll system.';

    return (
        <div className="flex flex-wrap gap-3">
            {whatsapp && (
                <a
                    href={`https://wa.me/${whatsapp}?text=${encodeURIComponent(text)}`}
                    target="_blank"
                    rel="noreferrer"
                    className="inline-flex min-h-12 items-center gap-2 rounded-lg bg-[#25D366] px-6 font-bold text-slate-900 hover:bg-[#1fbd5a]"
                >
                    <WhatsAppLogo className="size-7 text-white" />
                    Contact developer
                </a>
            )}
            {email && (
                <a
                    href={`mailto:${email}?subject=${encodeURIComponent('HR and payroll system')}`}
                    className={`inline-flex min-h-12 items-center gap-2 rounded-lg px-6 font-bold ${whatsapp ? 'border-2 border-white text-white hover:bg-white hover:text-slate-900' : 'bg-yellow-300 text-slate-900 hover:bg-white'}`}
                >
                    <Mail className="size-5" />
                    {email}
                </a>
            )}
        </div>
    );
}

function PayslipCalculator({
    first,
    children,
}: {
    first: Payslip;
    children: React.ReactNode;
}) {
    const [payslip, setPayslip] = useState(first);
    const [input, setInput] = useState({
        salary: String(first.salary / 100),
        bonus: String(first.bonus / 100),
        family: 'married_working',
        children: '2',
    });
    const [changed, setChanged] = useState(false);

    useEffect(() => {
        if (!changed) {
            return;
        }

        const request = new AbortController();
        const timer = setTimeout(() => {
            const query = {
                ...input,
                salary: input.salary || '0',
                bonus: input.bonus || '0',
                children: input.children || '0',
            };

            // An amount outside the allowed range keeps the last payslip.
            fetch(samplePayslip.url({ query }), {
                headers: { Accept: 'application/json' },
                signal: request.signal,
            })
                .then((response) => (response.ok ? response.json() : null))
                .then((result: Payslip | null) => result && setPayslip(result))
                .catch(() => {});
        }, 250);

        return () => {
            clearTimeout(timer);
            request.abort();
        };
    }, [input, changed]);

    const field = (name: keyof typeof input) => ({
        id: name,
        value: input[name],
        className: FIELD,
        onChange: (
            event: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>,
        ) => {
            setChanged(true);
            setInput({ ...input, [name]: event.target.value });
        },
    });

    const lines: [string, number][] = [
        ['Basic salary', payslip.salary],
        ...(payslip.bonus
            ? ([['Bonus', payslip.bonus]] as [string, number][])
            : []),
        ['EPF', -payslip.epf],
        ['SOCSO and Lindung 24 Jam', -payslip.socso],
        ['EIS', -payslip.eis],
        ['Income tax (PCB)', -payslip.pcb],
    ];

    return (
        <div
            className={`${WRAP} grid items-center gap-10 lg:grid-cols-2 lg:gap-16`}
        >
            <div>
                {children}
                <div className="mt-8 grid grid-cols-2 gap-3 [&_label]:mb-1.5 [&_label]:block [&_label]:text-sm [&_label]:font-bold">
                    <div>
                        <label htmlFor="salary">Monthly salary (RM)</label>
                        <input
                            type="number"
                            inputMode="decimal"
                            min={0}
                            max={100000}
                            step={100}
                            {...field('salary')}
                        />
                    </div>
                    <div>
                        <label htmlFor="bonus">Bonus this month (RM)</label>
                        <input
                            type="number"
                            inputMode="decimal"
                            min={0}
                            max={500000}
                            step={100}
                            {...field('bonus')}
                        />
                    </div>
                    <div>
                        <label htmlFor="family">Family</label>
                        <select {...field('family')}>
                            <option value="single">Single</option>
                            <option value="married">
                                Married, spouse not working
                            </option>
                            <option value="married_working">
                                Married, spouse working
                            </option>
                        </select>
                    </div>
                    <div>
                        <label htmlFor="children">Children under 18</label>
                        <input
                            type="number"
                            inputMode="numeric"
                            min={0}
                            max={15}
                            disabled={input.family === 'single'}
                            {...field('children')}
                        />
                    </div>
                </div>
            </div>
            <div className="rounded-2xl bg-white p-6 text-slate-900 shadow-2xl sm:p-8">
                <h2 className="text-xl font-extrabold">
                    Payslip, January 2027
                </h2>
                <p className="mb-3 text-sm text-slate-600">
                    Malaysian, aged 35
                </p>
                <dl aria-live="polite">
                    {lines.map(([label, amount]) => (
                        <div
                            key={label}
                            className="flex justify-between gap-4 border-b border-slate-200 py-2.5"
                        >
                            <dt>{label}</dt>
                            <dd className="tabular-nums">{rm(amount)}</dd>
                        </div>
                    ))}
                    <div className="flex justify-between gap-4 pt-4 text-2xl font-extrabold">
                        <dt>Take-home pay</dt>
                        <dd className="tabular-nums">{rm(payslip.net)}</dd>
                    </div>
                    <div className="flex justify-between gap-4 pt-1 text-sm text-slate-600">
                        <dt>Employer also pays EPF, SOCSO and EIS</dt>
                        <dd className="tabular-nums">{rm(payslip.employer)}</dd>
                    </div>
                </dl>
            </div>
        </div>
    );
}

export default function Sales({
    whatsapp,
    email,
    demo,
    payslip,
}: {
    whatsapp: string;
    email: string;
    demo: boolean;
    payslip: Payslip;
}) {
    return (
        <div className="min-h-screen bg-white text-slate-900 dark:bg-gray-950 dark:text-white">
            <Head title="HR and payroll for Malaysian companies">
                <meta
                    name="description"
                    content="HR and payroll for Malaysian companies: EPF, SOCSO, EIS and PCB with the 2027 tax rules, leave, attendance and hiring."
                />
            </Head>

            <header className="bg-white dark:bg-gray-950">
                <div
                    className={`${WRAP} flex h-16 items-center justify-between gap-4 px-4 sm:px-6 lg:px-8`}
                >
                    <HrmWordmark className="text-3xl" />
                    <nav className="flex items-center gap-6 font-semibold">
                        <a href="#included" className="hidden sm:block">
                            What’s included
                        </a>
                        <a href="#contact">Contact</a>
                        <Link href={login()}>Log in</Link>
                    </nav>
                </div>
            </header>

            <main>
                <section className={`bg-indigo-600 text-white ${BAND}`}>
                    <PayslipCalculator first={payslip}>
                        <h1 className="text-4xl leading-[1.08] font-extrabold tracking-tight text-balance md:text-5xl">
                            HR and payroll for Malaysian companies, with the
                            2027 tax rules built in
                        </h1>
                        <p className="mt-5 text-lg">
                            EPF, SOCSO, EIS and monthly tax are worked out for
                            you. Try it: type a salary and see the January 2027
                            payslip.
                        </p>
                        <div className="mt-6">
                            <ContactButtons whatsapp={whatsapp} email={email} />
                        </div>
                    </PayslipCalculator>
                </section>

                <section className={BAND}>
                    <div
                        className={`${WRAP} grid items-center gap-10 lg:grid-cols-[5fr_7fr]`}
                    >
                        <div>
                            <h2 className={TITLE}>
                                Checked against LHDN’s own example
                            </h2>
                            <p className="mt-4 text-slate-600 dark:text-gray-300">
                                LHDN’s 2027 tax guide works through one
                                employee’s deductions step by step. The app
                                gives the same answer every time, to the sen.
                            </p>
                        </div>
                        <table className="w-full tabular-nums [&_td]:py-3 [&_td+td]:text-right [&_th]:pb-2 [&_th]:text-left [&_th]:text-sm [&_th+th]:pl-3 [&_th+th]:text-right">
                            <thead className="border-b-2 border-current">
                                <tr>
                                    <th>PCB in LHDN’s example</th>
                                    <th>LHDN</th>
                                    <th>This app</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200 dark:divide-gray-700">
                                {LHDN_EXAMPLE.map(([month, amount]) => (
                                    <tr key={month}>
                                        <td>{month}</td>
                                        <td>{amount}</td>
                                        <td className="font-bold">{amount}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>

                <section className={`bg-indigo-50 dark:bg-gray-900 ${BAND}`}>
                    <div className={WRAP}>
                        <h2 className={TITLE}>
                            Everything about your staff in one place
                        </h2>
                        <div className="mt-8 grid gap-8 md:grid-cols-2">
                            {[
                                [
                                    leave,
                                    'Leave',
                                    'See who is away, approve requests and check balances.',
                                ],
                                [
                                    hiring,
                                    'Hiring',
                                    'Your own career page, with every candidate from application to offer.',
                                ],
                            ].map(([image, title, text]) => (
                                <figure key={title}>
                                    <img
                                        src={image}
                                        alt={`The ${title.toLowerCase()} screen`}
                                        width={1500}
                                        height={937}
                                        loading="lazy"
                                        className="h-auto w-full rounded-xl border border-slate-200 dark:border-gray-700"
                                    />
                                    <figcaption className="mt-3">
                                        <b>{title}.</b> {text}
                                    </figcaption>
                                </figure>
                            ))}
                        </div>
                    </div>
                </section>

                <section className={BAND}>
                    <div
                        className={`${WRAP} grid items-center gap-10 lg:grid-cols-2`}
                    >
                        <div>
                            <h2 className={TITLE}>
                                Staff help themselves, on their phone
                            </h2>
                            <p className="mt-4 text-slate-600 dark:text-gray-300">
                                They open their payslip, apply for leave and
                                clock in from the phone’s browser. HR answers
                                fewer questions.
                            </p>
                            <p className="mt-3 text-slate-600 dark:text-gray-300">
                                It works in English, Bahasa Melayu, 中文 and
                                العربية.
                            </p>
                        </div>
                        <div className="grid max-w-lg grid-cols-2 gap-4 lg:justify-self-end">
                            {[phonePayslip, phoneLeave].map((image, index) => (
                                <img
                                    key={image}
                                    src={image}
                                    alt={
                                        index
                                            ? 'Leave applications on a phone'
                                            : 'A payslip on a phone'
                                    }
                                    width={640}
                                    height={1280}
                                    loading="lazy"
                                    className={`h-auto w-full rounded-3xl border-[6px] border-slate-900 dark:border-gray-700 ${index ? 'mt-10' : ''}`}
                                />
                            ))}
                        </div>
                    </div>
                </section>

                <section
                    id="included"
                    className={`bg-indigo-50 dark:bg-gray-900 ${BAND}`}
                >
                    <div className={WRAP}>
                        <h2 className={TITLE}>What’s included</h2>
                        <div className="mt-8 grid gap-x-10 gap-y-7 sm:grid-cols-2 lg:grid-cols-3">
                            {INCLUDED.map(([title, text]) => (
                                <div key={title}>
                                    <h3 className="mb-1 text-lg font-extrabold">
                                        {title}
                                    </h3>
                                    <p className="text-slate-600 dark:text-gray-300">
                                        {text}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </div>
                </section>

                <section
                    id="contact"
                    className={`bg-indigo-600 text-white ${BAND}`}
                >
                    <div
                        className={`${WRAP} grid items-center gap-8 lg:grid-cols-2`}
                    >
                        <div>
                            <h2 className={TITLE}>
                                Ask for a price or a short demo
                            </h2>
                            {demo && (
                                <p className="mt-4">
                                    Or look around on your own:{' '}
                                    <Link
                                        href={login()}
                                        className="font-bold underline underline-offset-4"
                                    >
                                        open the demo
                                    </Link>{' '}
                                    and pick a login. The people in it are made
                                    up.
                                </p>
                            )}
                        </div>
                        <ContactButtons whatsapp={whatsapp} email={email} />
                    </div>
                </section>
            </main>

            <footer className="px-4 py-6 text-center text-sm text-slate-600 dark:text-gray-400">
                Names in the pictures are made up.
            </footer>
        </div>
    );
}
