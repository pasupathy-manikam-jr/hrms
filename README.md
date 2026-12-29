# HRMS — Human Resource & Payroll Management

A complete HR system for Malaysian companies: employees, attendance, leave, payroll with EPF / SOCSO / EIS / PCB,
recruitment, performance, training, assets, meetings, documents and contracts — in one web app.

**Live demo:** <https://ui.staging.oriclabdev.com/hrms>

| Role     | Email                | Password   |
| -------- | -------------------- | ---------- |
| Company  | company@example.com  | `Zx123456` |
| HR       | hr@example.com       | `Zx123456` |
| Employee | employee@example.com | `Zx123456` |

On the site that sells the app, set `SALES_WHATSAPP` (e.g. `60123456789`) and/or `SALES_EMAIL` in `.env`: the home page becomes a
sales page with a live 2027 payslip, and its buttons go straight to those contacts. Other sites keep the editable landing page.

Built with Laravel 13, Inertia 3, React 19, Tailwind CSS 4 and shadcn/ui.

---

## Features

### Made for Malaysia

- Amounts in Ringgit (RM), dates as dd/mm/yyyy, Asia/Kuala_Lumpur time zone, weeks starting Monday.
- Statutory payroll calculated from the official 2026 rules: **EPF (KWSP)** Third Schedule (citizens, PRs, foreign workers, 60+),
  **SOCSO (PERKESO)** with Lindung 24 Jam, **EIS (SIP)** and **PCB** by LHDN's computerised formula — employee and employer shares
  on every payslip.
- **MyKad (NRIC)** numbers for citizens and PRs — validated and formatted as `YYMMDD-PB-####` — or passport numbers for foreign staff.
- Branch-specific public holidays, Malaysian addresses and postcodes, LHDN income tax numbers.
- Four interface languages: **English, Bahasa Melayu, 中文 and العربية** (with right-to-left layout).

### Dashboard & calendar

- Separate dashboards for company, HR and employees: payroll this month, headcount, branches, attendance rate,
  pending leave, open jobs, today's birthdays and who is on leave.
- Employee clock-in / clock-out from their dashboard.
- Company calendar with holidays, approved leave, meetings and birthdays.
- Quick link to the public career page.

### Organisation structure

- Branches, departments (per branch) and designations (per department).
- Organization chart built from each employee's manager.
- Holidays per branch, with a calendar view.
- Announcements — company-wide or targeted to branches/departments, featured and high-priority flags,
  attachments, and read statistics per audience.
- Award types and awards; document types.

### Employees

- Five-step **Create Employee wizard** — Personal, Employment, Contact, Banking, Documents — validated
  step by step on the server (Laravel Precognition).
- Profile photo, MyKad / passport, emergency contact, bank account and tax number.
- Uploaded identity, address and education documents per document type, required types enforced.
- Employee profile page with tabs for employment, contact, banking, certifications and documents.
- CSV import (with a template and row-by-row error report) and CSV export.
- List and grid views, filters by branch/department/designation, status tabs.

### Attendance

- Monthly attendance grid (present, absent, half day, leave, holiday), editable per day.
- Shifts with working hours and breaks; employee shift assignment.
- Attendance policies (grace period, overtime rules).
- Attendance regularization requests with approval.
- Biometric attendance import and time entries.
- CSV import/export of attendance records.

### Leave

- Leave types and leave policies (entitlement, accrual, carry forward).
- Leave applications counting only working days that aren't holidays, with approve/reject.
- Leave balances per employee and a leave calendar.

### Recruitment

- Job postings, categories, types and locations; public **career page** with online applications.
- Candidates, candidate sources, custom application questions.
- Interview types, rounds, scheduling and interviewer feedback; candidate assessments.
- Offer letters generated from offer templates with placeholders.
- Candidate onboarding with checklists and checklist items.

### Employee lifecycle

- Promotions and transfers (with approval and supporting documents).
- Warnings with improvement plans and employee acknowledgment.
- Complaints (including anonymous) with assignment and follow-up.
- Business trips with advances and expenses.
- Resignations and terminations, with exit interviews.

### Performance

- Goal types and employee goals with progress tracking.
- Performance indicator categories and indicators.
- Review cycles, scheduled employee reviews and a conduct-review page rating each indicator.

### Training

- Training types, programs and sessions.
- Employee enrolment, attendance, results, certifications and assessments.

### Payroll

- Salary components — earnings or deductions, fixed or percentage of basic, lockable.
- Employee salaries with a start date for every rise and the history kept, and a **payroll calculation** page
  (earnings, deductions, attendance summary).
- Tax reliefs from LHDN **Form TP1 / TP3** with yearly limits, disability reliefs, and **benefits in kind / living accommodation** in the monthly tax (PCB).
- Monthly payroll runs: process, review and complete; payslips per employee, browsable by month.

### Assets

- Asset types and assets; assign to and return from employees.
- Asset dashboard: status breakdown, assets by type, maintenance schedule, 12-month value trend,
  depreciation summary and recent assets.
- Straight-line depreciation report with export.

### Meetings

- Day agenda with a month calendar and per-day summary.
- Meeting types, rooms, attendees and status changes.
- Meeting minutes and action items with progress updates.

### Documents & contracts

- HR documents in categories (with icons, mandatory/optional), versions, expiry and download counts.
- Document acknowledgments — assign documents to employees and track who has read them.
- Document templates and contract templates with placeholders, preview for any employee and PDF download.
- Contract types and employee contracts (draft, pending approval, active, expired, terminated, renewed).

### Salary & Benefits Benchmark Survey

- Survey cycles built from the survey's blank Excel template (job catalogue and answer lists read from it).
- Bulk upload of the completed workbooks that participating companies send in. Each file is checked (consent,
  job titles, headcount and tenure totals, salary ranges, dropdown answers) with a per-file report; re-uploads
  replace a company's previous submission.
- Each company's data kept separately, with its own page: pay per role against the market median, benefits,
  attrition and the original file.
- Analytics explorer sliced by industry, state, company size, revenue, ownership, listing, union, job family,
  title, level and gender: salary P25 / median / P75 / average (company- or incumbent-weighted), total cash,
  gender pay gap, allowances, benefits, attrition & hiring, workforce profile.
- Side-by-side comparison of two cuts (e.g. Manufacturing vs Technology / IT, or a cut vs the whole market).
- Confidentiality threshold (minimum companies per figure) and Excel / PDF report export.

### Website & system

- Public landing page (editable sections), custom pages and newsletter subscribers.
- Contact messages with replies.
- Media library.
- Users, roles and fine-grained permissions (every page and action).
- Login history.
- Settings: brand (title, footer, theme colour), system (language, date/time format, time zone,
  working days), currency, email server and editable email templates.
- In-app **User Manual**.
- Light and dark mode.

---

## Getting started

Requirements: PHP 8.4, Composer, Node 22, MySQL 8 (or SQLite).

```bash
git clone https://github.com/pasupathy-manikam-jr/hrms.git
cd hrms
composer install
cp .env.example .env
php artisan key:generate
# set DB_* in .env, then:
php artisan migrate --seed
npm install
npm run build
php artisan serve
```

Sign in with one of the demo accounts above. `php artisan migrate --seed` loads a full set of Malaysian sample data.

## Checks

```bash
composer ci:check   # lint, formatting, TypeScript, PHPStan and the test suite
```

## Deployment

Servers never run Node. On every push to `main`, GitHub Actions builds the front-end and publishes a `deploy`
branch (`main` + compiled assets); the server then runs:

```bash
cd ~/hrms && bash scripts/deploy.sh
```

Before a month's payroll, `php artisan payroll:check 2027-01` works out everyone's pay for that month beside their last
completed payslip and lists what to correct first. It saves nothing.
