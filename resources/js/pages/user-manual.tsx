import { Head } from '@inertiajs/react';
import {
    Banknote,
    BookOpen,
    Boxes,
    Building2,
    CalendarCheck,
    CalendarDays,
    ChartNoAxesColumn,
    Clock,
    FileText,
    LifeBuoy,
    Rocket,
    Settings,
    ChartBar,
    UserCog,
    UserPlus,
    Users,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { PageHeader } from '@/components/page-header';
import { useTranslation } from '@/hooks/use-translation';
import { dashboard, userManual } from '@/routes';

/** A topic's explanation, optionally followed by numbered steps. */
type Topic = { title: string; body: string; steps?: string[] };

type Chapter = {
    id: string;
    title: string;
    icon: LucideIcon;
    intro: string;
    topics: Topic[];
};

/**
 * The HRMS user guide. Everyone who can sign in may read it; each chapter notes which role usually
 * does the work, and menus a user lacks permission for are simply hidden from their sidebar.
 */
const CHAPTERS: Chapter[] = [
    {
        id: 'getting-started',
        title: 'Getting Started',
        icon: Rocket,
        intro: 'How to sign in, find your way around and set up your own account.',
        topics: [
            {
                title: 'Signing in',
                body: 'Open the HRMS address in your browser and sign in with the email and password your HR team gave you. Use “Forgot password?” on the sign-in page to set a new password by email.',
            },
            {
                title: 'Roles',
                body: 'There are three standard roles. Company (administrator) manages everything, including settings. HR manages employees, attendance, leave, payroll and recruitment. Employee sees their own profile, attendance, leave, payslips, trainings and documents. Menus you are not allowed to use do not appear in your sidebar.',
            },
            {
                title: 'Finding your way',
                body: 'The sidebar groups every module. Only one group stays open at a time, and “Search menu…” at the top of the sidebar finds any page by name. The dashboard shows today’s attendance, leave, birthdays, open jobs and payroll at a glance.',
            },
            {
                title: 'Language and appearance',
                body: 'Use the language button at the top of every page to switch between English, Bahasa Melayu, 中文 and العربية. The moon/sun button switches between light and dark mode. Your choice is remembered for next time.',
            },
            {
                title: 'Your profile',
                body: 'Open the menu under your name (top right) to update your profile photo, name, email and password, and to turn on two-factor authentication.',
            },
        ],
    },
    {
        id: 'organisation',
        title: 'Organisation Structure',
        icon: Building2,
        intro: 'Set up the company before adding people. Usually done by the Company or HR role.',
        topics: [
            {
                title: 'Branches, departments and designations',
                body: 'Create your branches first (for example Kuala Lumpur HQ, Penang, Johor Bahru), then the departments inside each branch, then the designations (job titles) inside each department. Employees are always placed in a branch, department and designation.',
            },
            {
                title: 'Holidays',
                body: 'Organization Structure → Holidays lists public holidays per branch, since Malaysian state holidays differ. Holidays are skipped when working days and leave are counted. Switch to the calendar view to see the year at a glance.',
            },
            {
                title: 'Announcements',
                body: 'Post company-wide news or target specific branches and departments, mark it Featured or High Priority, and attach a file. Each announcement shows how many of its audience have opened it (Statistics).',
            },
            {
                title: 'Organization chart',
                body: 'Shows reporting lines automatically from each employee’s “Reports to” manager.',
            },
        ],
    },
    {
        id: 'employees',
        title: 'Employees',
        icon: Users,
        intro: 'Keep one record per person, with their job, pay details and documents.',
        topics: [
            {
                title: 'Adding an employee',
                body: 'Click “Add Employee” to open a five-step form: Personal (name, email, phone, date of birth, gender, MyKad or passport number and photo), Employment (branch, department, designation, shift, manager and joining date), Contact (address and emergency contact), Banking (bank account and income tax number) and Documents (identity proof, address proof, certificates). Use Next and Previous to move between steps; when you save, any problems are shown on the step where they are. A sign-in account is created for the employee at the same time.',
            },
            {
                title: 'Importing and exporting',
                body: 'Use Import to add many employees from a CSV file — download the template first so the columns match. Rows with problems are skipped and listed with the reason. Export downloads the current list, including any filters you applied.',
            },
            {
                title: 'Employee profile',
                body: 'Click the eye icon on any row to open the profile: personal and job details, salary, attendance, leave, documents, assets and history such as promotions and transfers.',
            },
        ],
    },
    {
        id: 'attendance',
        title: 'Attendance',
        icon: Clock,
        intro: 'Daily clock-in and clock-out, shifts and attendance rules.',
        topics: [
            {
                title: 'Clocking in and out',
                body: 'Employees clock in and out from the dashboard. Late arrivals, early departures and overtime are worked out from the employee’s shift.',
            },
            {
                title: 'Attendance records',
                body: 'The monthly grid shows every employee’s day (P present, A absent, HD half day, L on leave, H holiday). HR can click a day to add or correct a record, and import or export records as CSV.',
            },
            {
                title: 'Shifts, policies and regularizations',
                body: 'Shifts set working hours and breaks. Attendance Policies set grace periods and overtime rules. Employees who forgot to clock in submit an Attendance Regularization, which HR approves or rejects.',
            },
        ],
    },
    {
        id: 'leave',
        title: 'Leave',
        icon: CalendarCheck,
        intro: 'Leave types, entitlements and approvals.',
        topics: [
            {
                title: 'Leave types and policies',
                body: 'Create leave types such as Annual, Medical, Maternity or Emergency Leave, then Leave Policies that set how many days each type gives and whether unused days carry forward.',
            },
            {
                title: 'Applying for leave',
                body: 'Employees apply from Leave Applications by choosing the type and dates; only working days that are not holidays are counted. HR or the manager approves or rejects the application with a comment.',
            },
            {
                title: 'Balances and calendar',
                body: 'Leave Balances shows what each employee has taken and what remains. The Leave Calendar shows who is away on any day.',
            },
        ],
    },
    {
        id: 'recruitment',
        title: 'Recruitment',
        icon: UserPlus,
        intro: 'From job posting to a new employee’s first day.',
        topics: [
            {
                title: 'Job postings and the career page',
                body: 'Publish a job posting and it appears on your public Career Page (linked from the dashboard), where applicants can apply online. Job categories, types and locations keep postings organised.',
            },
            {
                title: 'Candidates and interviews',
                body: 'Every application becomes a candidate. Move candidates through the stages, schedule interviews by round, and collect interviewer feedback and assessments.',
            },
            {
                title: 'Offers and onboarding',
                body: 'Create an offer from an Offer Template — placeholders such as the candidate’s name, salary and start date are filled in for you. Once accepted, use Candidate Onboarding and checklists to prepare the new joiner.',
            },
        ],
    },
    {
        id: 'lifecycle',
        title: 'Employee Lifecycle',
        icon: UserCog,
        intro: 'Records of what happens to an employee during their time with the company.',
        topics: [
            {
                title: 'Awards, promotions and transfers',
                body: 'Record awards, promotions (with the new designation and salary change) and transfers between branches or departments. Approving a promotion or transfer updates the employee’s record.',
            },
            {
                title: 'Warnings, complaints and trips',
                body: 'Issue warnings (with an optional improvement plan and the employee’s acknowledgment), handle complaints, and manage business trips with advances and expenses.',
            },
            {
                title: 'Resignations and terminations',
                body: 'Record resignations and terminations with notice periods and supporting letters, and note the exit interview when it is done.',
            },
        ],
    },
    {
        id: 'performance',
        title: 'Performance & Training',
        icon: ChartNoAxesColumn,
        intro: 'Goals, reviews and staff development.',
        topics: [
            {
                title: 'Goals and reviews',
                body: 'Set employee goals and update their progress. Schedule employee reviews within a review cycle, then conduct the review by rating each performance indicator.',
            },
            {
                title: 'Training',
                body: 'Plan training programs and sessions, enrol employees, and record attendance, results and feedback. Training Types group programs by branch and department.',
            },
        ],
    },
    {
        id: 'payroll',
        title: 'Payroll',
        icon: Banknote,
        intro: 'Monthly pay in Ringgit, with Malaysian statutory deductions.',
        topics: [
            {
                title: 'Salary components',
                body: 'Components are earnings (Housing, Transport, Cost of Living allowances…) or deductions such as a loan repayment. Each is a fixed amount or a percentage of basic salary, and can be switched off with the lock icon. For each earning, tick what it counts towards: tax (PCB), EPF, and SOCSO with EIS. Basic salary always counts towards all of them.',
            },
            {
                title: 'Statutory deductions (EPF, SOCSO, EIS, PCB)',
                body: 'These are worked out automatically on every payslip from the official tables, so they are not salary components:',
                steps: [
                    'EPF (KWSP): the Third Schedule — 11% employee and 13% employer (12% above RM5,000) in wage bands, rounded up to the next ringgit; citizens aged 60+ pay nothing with 4% from the employer; permanent residents 60+ pay 5.5% (employer 6.5% / 6%); foreign workers 2% each.',
                    'SOCSO (PERKESO): the Act 4 table up to the RM6,000 wage ceiling — First Category below 60 (foreign workers too, since July 2024), Second Category (employer only) from 60 — plus the Lindung 24 Jam (SKBBK) employee share from June 2026 wages unless the employee opted out (foreign workers cannot).',
                    'EIS (SIP): the Act 800 table, the same amount from employer and employee, for citizens and permanent residents below 60.',
                    'PCB: LHDN’s computerised formula, with the reliefs and rates of the year the wages belong to (2026, and the new ones from January 2027), using the employee’s category (single; married with a non-working spouse; married with a working spouse, divorced, widowed, or single with children), child relief units and what earlier payslips this year already paid. Non-residents pay a flat 30%. Amounts are rounded up to 5 sen and not deducted below RM10.',
                    'Zakat paid through salary comes off that month’s PCB (PCB never goes below zero). CP38 is an extra amount LHDN orders you to deduct; it is shown as its own payslip line and is not part of PCB.',
                    'Bonus, irregular commission and other extra pay is taxed with LHDN’s additional-remuneration formula: the whole tax on it is taken once, in the month it is paid.',
                    'Reliefs claimed on Form TP1, disability reliefs and benefits in kind also count: see “Tax reliefs (Form TP1)” and “Benefits in kind” below.',
                ],
            },
            {
                title: 'Setting up statutory payroll (once)',
                body: 'Before the first submission, record the company’s registration numbers and each employee’s statutory details.',
                steps: [
                    'Settings → Statutory Settings: enter the SOCSO employer code (12 characters, e.g. E1300001111G), the SSM registration number, the EPF employer number and the LHDN employer number (E number, e.g. E 1234567890), then Save Changes.',
                    'Employees → Edit → Banking step: enter the Income Tax No. (e.g. IG12345678090) and the EPF Member No.',
                    'On the same step, under “Statutory (EPF, SOCSO, EIS, PCB)”, set citizenship, marital status, spouse working, child relief units, disabled person (OKU), disabled spouse, tax residence and Lindung 24 Jam.',
                    'Foreign workers: enter their SOCSO Foreign Worker No. (SSFW / SSFDW number). Everyone else is identified by the MyKad number on the Personal step, which must have 12 digits.',
                    'If the employee pays zakat through salary, enter Zakat per Month (RM).',
                    'If LHDN sends a CP38 notice for the employee, enter CP38 per Month (RM) and CP38 Last Month from the notice. Deductions stop automatically after that month.',
                ],
            },
            {
                title: 'Monthly submissions: PERKESO and LHDN PCB',
                body: 'After processing the month’s payroll run, download the files the agencies ask for and upload them on their portals by the 15th of the following month. The files are plain .txt in each agency’s required format, so open them only to check, never to edit.',
                steps: [
                    'Payroll Runs → open the month’s run → Process (again if you changed any employee details), then Complete when the figures are right.',
                    'Click “PERKESO File (SOCSO + EIS)”. Upload the downloaded perkeso-YYYY-MM.txt in PERKESO ASSIST 2.0 under Contribution → SOCSO + EIS, then pay.',
                    'Click “LHDN PCB File (CP39)”. Upload the downloaded pcb-YYYY-MM.txt in MyTax → e-PCB Plus (e-Data PCB). The system checks the file first and shows a test report; fix anything marked GAGAL / FAIL, then pay.',
                    'If a button shows an error instead of a file, it names the missing setting or the employees whose details are missing. Fix them, process the run again and download again.',
                    'Only employees with PCB or CP38 that month appear in the PCB file.',
                    'Runs completed before statutory contributions were introduced cannot be exported: their payslips have no SOCSO, EIS or PCB amounts.',
                ],
            },
            {
                title: 'Year-end: Form EA and C.P.8D',
                body: 'Both are built from the payslips of completed payroll runs paid in the year (by pay date), so complete every run before running them.',
                steps: [
                    'Form EA (by 28 February): Payslips → EA Form → choose the year and the employee → Download PDF. Print or send one to each employee. Employees can download their own from the same button.',
                    'C.P.8D (by 25 February through e-Data Praisi, or with Form E by 31 March): Payroll Runs → LHDN C.P.8D → choose the year → Download.',
                    'The file is named P<E number>_<year>.txt as LHDN requires. Upload it in MyTax → ezHASiL Services → e-Data Praisi / e-CP8D.',
                    'Each line is one employee, with the 22 fields separated by “|”. An empty field (“||”) means nothing to report, such as no benefits in kind.',
                    'The retirement / end-of-contract date is the leaving date for employees who left that year, otherwise their 60th birthday, so every employee needs a date of birth.',
                ],
            },
            {
                title: 'Employee salaries',
                body: 'Give each employee a basic salary and the components that apply to them. The salary list shows the salary in force today, and any rise still to come under it. The eye icon shows the salary history. The chart icon opens the Payroll Calculation page with that month’s earnings, deductions, the employer’s EPF/SOCSO/EIS contributions and the attendance summary.',
                steps: [
                    'For someone who joined during the year, or whose earlier months were paid outside this system, click the clock icon and enter the pay, EPF, PCB and zakat so far (from Form TP3 or the old payroll). Without it the rest of the year’s PCB is too low.',
                ],
            },
            {
                title: 'Giving a rise',
                body: 'Click Change Salary (the rising arrow), enter the start date, the new basic salary and its components, then Save. The old salary stays on record, and each payroll run uses the salary in force in its period.',
                steps: [
                    'A start date in the middle of a pay period pays each part by its calendar days: the monthly salary ÷ the days in the period × the days at that salary. The chart icon shows the split. Overtime uses the salary in force on the day it was worked.',
                    'A start date in the future waits for its day. HR sees it in the list; the employee does not until it starts.',
                    'Allowances and deductions belong to the salary they are ticked on. To add or stop one from a date, use Change Salary with the same basic salary.',
                    'A start date in a month that is already completed: the system tells you the arrears for each run, when you save and in the notices of the next processed run. It does not pay them. Add the amount as Salary arrears under Extra Pay & Deductions, and it is taken off what is owed. SOCSO, EPF and PCB on it are worked out in the run that pays it.',
                    'Once a completed run has paid a salary, its pay can no longer be edited. To correct it, use Change Salary with the same start date, or with the joining date if it is the first salary.',
                    'A change no completed run has paid can be edited or removed: eye icon → Salary History.',
                ],
            },
            {
                title: 'Tax reliefs (Form TP1)',
                body: 'Employees may ask for their reliefs (parents’ medical bills, books, insurance, SSPN…) to lower the monthly tax instead of waiting for their yearly return, by giving you LHDN’s Form TP1. Menu: Payroll Management → Tax Reliefs (TP1).',
                steps: [
                    'Click “Add Claim”, choose the employee, year, month and relief, and enter the amount. Enter one claim per line of the form, then process that month’s payroll run.',
                    'The yearly limits are LHDN’s, for each item and for the items that share a limit. A claim over the limit is refused, with how much is left.',
                    'Someone who joined this year: choose “Previous employer (TP3)” as the month for the reliefs Form TP3 says they already claimed. They count towards the tax and towards the limits.',
                    'If the month is already paid, enter the claim for the next month. The rest of the year’s tax counts it in full, so nothing is lost.',
                    'Voluntary EPF shares its RM4,000 with the EPF taken from salary, so it counts for less as the year goes on. Alimony cannot be claimed with the spouse relief.',
                    'SOCSO and EIS taken from salary are not claimed automatically: enter them if the employee puts them on the form.',
                    'Zakat paid directly to the zakat authority is entered here too; it comes off that month’s PCB. The exemption for the Umrah departure levy is not included.',
                    'Check the receipts and conditions yourself. Some reliefs are allowed only once every 2 or 3 years (breastfeeding equipment, food waste machines, CCTV), which the system does not check.',
                    'Export downloads the list of claims. Reliefs do not appear on the payslip; the Payroll Calculation page shows what was counted.',
                ],
            },
            {
                title: 'Benefits in kind and living accommodation',
                body: 'A company car, housing or another benefit is taxed with the monthly pay but never paid out. Menu: Payroll Management → Benefits in Kind.',
                steps: [
                    'Work out the taxable value for the year from LHDN’s public rulings, leaving out what is exempt.',
                    'Click “Add Benefit” and enter the employee, type, first and last month, and either the value per month or the total, which is divided over the months.',
                    'It raises that month’s PCB only. Gross pay, net pay, EPF and SOCSO stay the same, it is not on the payslip, and Form EA shows it on its own line.',
                    'Each benefit ends with the year. Enter it again in January.',
                    'If the first month is already paid, start from the next month and enter the total for the year.',
                    'If someone leaves early or gives the benefit back, delete it before processing the next run; the months already paid keep it.',
                ],
            },
            {
                title: 'Payroll runs and payslips',
                body: 'Create a payroll run for the month, add any extra pay, process it to calculate every payslip, then complete it. Employees see their own payslips; Payslips shows one month at a time — pick the month at the top.',
                steps: [
                    'Everyone active or on probation with a salary is paid. People who join or leave during the month are paid for the calendar days they were employed; the last day comes from the approved termination or resignation.',
                    'Extra Pay & Deductions: open the run and add overtime, bonus, commission, arrears, unused leave pay, notice pay, a reimbursement, absence or another deduction for one employee, then process the run again.',
                    'Get overtime and absence from attendance: adds overtime at 1.5×, rest-day and public-holiday work at the Employment Act rates (for people earning up to RM4,000 a month), and takes off days recorded absent. Check the lines, remove any that are wrong, then process.',
                    'Approved leave of an unpaid leave type is taken off automatically.',
                    'Weekly and bi-weekly runs share out the month’s salary by days, and the month’s EPF, SOCSO, EIS and PCB are counted across its runs.',
                    'One-off run: pays only the extra lines, for example a bonus paid on another day.',
                    'Check before completing: the run lists people it left out and why, such as someone with no salary. It also warns about arrears owed and a basic salary under the minimum wage (RM1,700 a month under the Minimum Wages Order 2024). The minimum wage warning does not stop the run: part-time workers may be paid less.',
                ],
            },
        ],
    },
    {
        id: 'assets',
        title: 'Assets',
        icon: Boxes,
        intro: 'Company equipment, who has it, and what it is worth.',
        topics: [
            {
                title: 'Assets and assignment',
                body: 'Register assets by type, assign them to employees and record their return. The Asset Dashboard shows status, maintenance schedules and recent activity.',
            },
            {
                title: 'Depreciation',
                body: 'Book value is worked out automatically from purchase cost, salvage value and useful life. The Depreciation Report can be filtered and exported.',
            },
        ],
    },
    {
        id: 'meetings',
        title: 'Meetings',
        icon: CalendarDays,
        intro: 'Schedule meetings and follow up on decisions.',
        topics: [
            {
                title: 'Scheduling',
                body: 'Pick a day on the calendar to see its agenda. Schedule a meeting with a type, room, organizer and attendees; the refresh icon changes its status (Scheduled, In Progress, Completed, Cancelled).',
            },
            {
                title: 'Minutes and action items',
                body: 'Record minutes during the meeting and create action items with an owner and due date. Use Update Progress to move an action item to In Progress or Completed.',
            },
        ],
    },
    {
        id: 'documents',
        title: 'Documents & Contracts',
        icon: FileText,
        intro: 'Company policies, letters and employment contracts.',
        topics: [
            {
                title: 'HR documents and acknowledgments',
                body: 'Upload policies and handbooks into categories. For documents that need acknowledgment, use Acknowledgments → Assign Document; employees then confirm they have read it, and you can see who is still outstanding.',
            },
            {
                title: 'Templates',
                body: 'Document and contract templates contain placeholders such as {{employee_name}} or {{start_date}}. Preview a template for any employee to see it filled in, or download it as a PDF.',
            },
            {
                title: 'Employee contracts',
                body: 'Create contracts per employee with dates and salary. The ⋯ menu lets you view, edit, update the status (Draft, Pending Approval, Active, Expired, Terminated, Renewed) or delete a contract.',
            },
        ],
    },
    {
        id: 'benchmark',
        title: 'Salary Benchmark Survey',
        icon: ChartBar,
        intro: 'Turn the Salary & Benefits Benchmark Survey workbooks that participating companies send in into pooled market data you can cut by industry, state, size, job and more. There is no online form: companies fill in the Excel workbook and you upload it. Menu: Benchmark Survey → Salary Benchmark (Company role only).',
        topics: [
            {
                title: '1. How it works',
                body: 'Every survey edition is a cycle. A cycle is built from the blank survey template, which supplies the standard job catalogue and every answer list. You then upload each company’s completed workbook into the cycle. Each company’s answers are stored separately and kept private; Analytics pools them into market figures.',
                steps: [
                    'Create the cycle and upload the blank template (once per edition).',
                    'Upload the completed workbooks as they arrive. Files with errors are kept as “Needs fixing”; export their issues, send them to the company and upload the corrected file.',
                    'Open Analytics, choose your filters and read or export the results.',
                ],
            },
            {
                title: '2. Create a survey cycle',
                body: 'Go to Salary Benchmark → Survey Cycles and choose Add Cycle.',
                steps: [
                    'Name: the edition, for example 2025/2026.',
                    'Status: Open while you are collecting workbooks, Closed when the edition is final.',
                    'Min. Companies per Figure: the confidentiality rule for reports you share (3 is the usual choice). When you switch confidentiality on in Analytics, a figure is hidden unless at least this many companies contribute to it.',
                    'Completed Workbooks: drop in the companies’ filled-in workbooks. Each one carries the survey’s hidden Lookups sheet — the 420 standard job titles and every dropdown list — so the cycle’s job catalogue is taken from them. Each file’s result is shown; the dialog closes when all are imported.',
                    'Blank Survey Template (optional): the unfilled .xlsx the companies were sent. You only need it to create a cycle before any workbooks arrive, or to let the system clean out remarks that companies left as the template’s grey guidance text. You can add it later by editing the cycle; remarks already imported are cleaned then.',
                    'Save. To use a corrected template later, edit the cycle and upload it again; the catalogue and lists are replaced.',
                ],
            },
            {
                title: '3. Upload completed workbooks',
                body: 'Go to Participants, check that the right cycle is selected in the Cycle filter, and choose Upload Workbooks. You can select one file or many at once (up to 50 files, 10 MB each). Each file gets a result:',
                steps: [
                    'Imported — the company has been added to the cycle.',
                    'Replaced — the company was already in the cycle and “Replace existing submissions” was ticked, so its previous data was overwritten.',
                    'Skipped — the company is already in the cycle. Tick “Replace existing submissions” and upload again if this file is a correction.',
                    'Needs fixing — the file was saved but has errors (listed under it). It stays out of Analytics until the corrected file is uploaded; that upload replaces it automatically, without ticking “Replace”.',
                    'Rejected — the file is not the survey workbook or has no company name, so nothing was saved.',
                ],
            },
            {
                title: '4. What the upload checks',
                body: 'Companies are recognised by name, ignoring case and endings like Sdn Bhd, Berhad or (M), so “Client A Sdn Bhd” and “CLIENT A SDN. BHD.” are the same company. The template’s “Ex.” example row and its own formula columns are ignored; averages and totals are recalculated. A file is marked “Needs fixing” when:',
                steps: [
                    'A survey sheet is missing or renamed, or consent in “5. Consent & Submission” is not “Yes”.',
                    'A cell holds a formula or text (such as “-” or “30 days”) where a figure is expected.',
                    'Company name, industry, state or number of employees is missing, or an answer is not one of the dropdown options.',
                    'A salary row uses a Standard Job Title that is not in the catalogue, or has no job level or median salary.',
                    'Male + Female does not equal Total Headcount, or the tenure columns do not add up to it.',
                    'Minimum salary is above the median, maximum is below it, or a number is negative or not a number.',
                    'The same job title and level appear twice.',
                ],
            },
            {
                title: '5. Following up files that need fixing',
                body: 'In Participants, filter Status to “Needs fixing” to see every company still to follow up. Export Issues downloads one spreadsheet with every error and warning in the cycle (company, file, issue), ready to send. A company’s page has an Issues tab listing its own errors and warnings, with Download Issues (CSV) for just that company. When the company returns the corrected workbook, upload it: it replaces the old one and, once it has no errors, counts in Analytics.',
            },
            {
                title: '6. Warnings',
                body: 'Warnings do not stop a file; it is imported and the warning count shows in the Participants list and on the company’s page. Examples: an average male or female salary missing although there are staff of that gender, more than 6 months of guaranteed bonus, an attrition rate above 100%, the same job family ranked twice, or retrenchment “Yes” without a driver. Remarks left as the template’s grey guidance text are cleaned out automatically.',
            },
            {
                title: '7. Each company’s results',
                body: 'Participants lists every company in the cycle with its industry, state, size, number of roles and staff. Filter by industry, state or size, or search by name. The eye icon opens the company’s page:',
                steps: [
                    'Salary Data: each role’s median base pay next to the market median for the same job and level, and how far above or below the market it is. The market figure only appears once enough companies report that role.',
                    'Benefits, Attrition & Hiring and Company Profile: everything the company answered, plus any warnings.',
                    'Original Workbook downloads the file exactly as it was uploaded. Delete removes the company and its file from the cycle.',
                ],
            },
            {
                title: '8. Analytics — slice and dice',
                body: 'Analytics pools every company in the chosen cycle. Every filter applies to every view, so you can combine them freely (for example Manufacturing + Selangor + Executive level). Clear Filters resets everything except the cycle.',
                steps: [
                    'Company filters: industry, state, company size, revenue band, ownership, listed status, unionised workforce.',
                    'Job filters: job family, standard job title, job level.',
                    'Gender: shows average male or female pay instead of the median.',
                    'Weighting: company-weighted (default — each company counts once) or incumbent-weighted (larger employers count more, by headcount).',
                    'Compare with: put a second cut beside the first. It uses the same filters except the ones you change here — for example set Industry to Technology / IT to compare Manufacturing against IT, or pick “Whole market” to compare your cut with everyone. Salary Benchmarks then adds the compared median and the difference for each role.',
                ],
            },
            {
                title: '9. The analytics views',
                body: 'The cards at the top show how many companies, roles and employees are in your cut, and the confidentiality rule. The tabs:',
                steps: [
                    'Salary Benchmarks: per job and level — companies, incumbents, P25, median, P75 and average base pay, average allowances, guaranteed bonus months and total monthly cash (median + allowances + bonus ÷ 12).',
                    'Gender Pay: average male and female pay by job level and job family, the pay gap (positive = women paid less) and the female share of staff.',
                    'Allowances: for each of the eight allowance types, the share of companies paying it and the average and median amount where paid, plus the “other” allowances described.',
                    'Benefits: the share of companies offering each benefit (overall and by tier) and median values such as leave days, EPF rate, medical limits and bonus months.',
                    'Attrition & Hiring: median attrition rates, exits per 100 staff, time to fill, the hardest job families to hire and retain (ranked 1st = 3 points, 2nd = 2, 3rd = 1), headcount plans, pay as a reason for leaving and retrenchment.',
                    'Workforce: tenure mix, experience required to hire, headcount by level and the share of shift-based roles.',
                    'Participants: how many companies are in each industry, state, size and ownership type.',
                ],
            },
            {
                title: '10. Confidentiality and “Insufficient data”',
                body: 'Analytics shows every figure by default, even one that comes from a single company, because it is your own working view. Before sharing results outside your team, set the last filter to “Hide figures from < N companies” (N is the cycle’s Min. Companies per Figure, usually 3). Figures reported by fewer companies then read “Insufficient data”, so no single company’s pay can be worked out, and Excel and PDF exports follow the same setting.',
            },
            {
                title: '11. Exporting reports',
                body: 'Export Excel downloads the current cut as a workbook with one sheet per view. PDF Report downloads a landscape report with a cover page (sample size, confidentiality rule and weighting), the filters used, and every view as a table. Both follow the filters currently selected and apply the same confidentiality rule.',
            },
            {
                title: '12. Job Catalogue',
                body: 'Job Catalogue lists the standard job titles of the selected cycle with their code, job family, industry, typical level and MASCO reference. Use it to answer companies’ questions about which Standard Job Title to choose.',
            },
        ],
    },
    {
        id: 'settings',
        title: 'Settings',
        icon: Settings,
        intro: 'Company-wide options. Only the Company role can change these.',
        topics: [
            {
                title: 'Brand',
                body: 'Set the title shown in the sidebar and browser tab, the footer text and the theme colour.',
            },
            {
                title: 'System',
                body: 'Choose the default language, date format (for example 31/12/2026), time format, first day of the week, time zone (Asia/Kuala_Lumpur) and working days.',
            },
            {
                title: 'Currency and email',
                body: 'Set the default currency (RM) and how amounts are shown, and the mail server used to send notifications. Email Templates let you edit the wording of each notification.',
            },
            {
                title: 'Statutory',
                body: 'The employer registration numbers printed on the PERKESO, LHDN and KWSP submission files and on Form EA: SOCSO employer code, SSM registration number, EPF employer number and LHDN employer number (E number). See Payroll → Setting up statutory payroll.',
            },
            {
                title: 'Users and roles',
                body: 'Users lists everyone who can sign in. Roles control exactly which pages and actions each role may use.',
            },
        ],
    },
    {
        id: 'help',
        title: 'Tips & Help',
        icon: LifeBuoy,
        intro: 'Common questions.',
        topics: [
            {
                title: 'I can’t see a menu or button',
                body: 'Your role does not include that permission. Ask your administrator to update your role under Users → Roles.',
            },
            {
                title: 'Filtering and exporting lists',
                body: 'Every list has a search box, filters and status tabs; “Filters” holds extra options and “Clear Filters” resets them. Exports include whatever filters are applied.',
            },
            {
                title: 'Getting help',
                body: 'Contact your HR department or system administrator for account access, corrections to your records, or questions about your pay and leave.',
            },
        ],
    },
];

export default function UserManual() {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('User Manual')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="User Manual"
                    description="A guide to every part of the HRMS, from setting up the company to running payroll."
                />

                <div className="grid gap-6 lg:grid-cols-[16rem_minmax(0,1fr)]">
                    <nav
                        aria-label={t('Contents')}
                        className="h-fit rounded-xl border bg-card p-4 shadow-sm lg:sticky lg:top-4"
                    >
                        <div className="mb-2 flex items-center gap-2 text-sm font-semibold">
                            <BookOpen className="size-4" /> {t('Contents')}
                        </div>
                        <ol className="grid gap-0.5 text-sm">
                            {CHAPTERS.map(({ id, title, icon: Icon }) => (
                                <li key={id}>
                                    <a
                                        href={`#${id}`}
                                        className="flex items-center gap-2 rounded-md px-2 py-1.5 text-muted-foreground hover:bg-muted hover:text-foreground"
                                    >
                                        <Icon className="size-4 shrink-0" />
                                        {t(title)}
                                    </a>
                                </li>
                            ))}
                        </ol>
                    </nav>

                    <div className="grid gap-6">
                        {CHAPTERS.map(
                            ({ id, title, icon: Icon, intro, topics }) => (
                                <section
                                    key={id}
                                    id={id}
                                    className="scroll-mt-4 rounded-xl border bg-card p-6 shadow-sm"
                                >
                                    <div className="flex items-center gap-3">
                                        <span className="flex size-10 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                            <Icon className="size-5" />
                                        </span>
                                        <div>
                                            <h2 className="text-lg font-semibold">
                                                {t(title)}
                                            </h2>
                                            <p className="text-sm text-muted-foreground">
                                                {t(intro)}
                                            </p>
                                        </div>
                                    </div>
                                    <dl className="mt-5 grid gap-4">
                                        {topics.map((topic) => (
                                            <div key={topic.title}>
                                                <dt className="font-medium">
                                                    {t(topic.title)}
                                                </dt>
                                                <dd className="mt-1 text-sm leading-relaxed text-muted-foreground">
                                                    {t(topic.body)}
                                                    {topic.steps && (
                                                        <ol className="mt-2 grid list-decimal gap-1 ps-5">
                                                            {topic.steps.map(
                                                                (step) => (
                                                                    <li
                                                                        key={
                                                                            step
                                                                        }
                                                                    >
                                                                        {t(
                                                                            step,
                                                                        )}
                                                                    </li>
                                                                ),
                                                            )}
                                                        </ol>
                                                    )}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </section>
                            ),
                        )}
                    </div>
                </div>
            </div>
        </>
    );
}

UserManual.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'User Manual', href: userManual() },
    ],
};
