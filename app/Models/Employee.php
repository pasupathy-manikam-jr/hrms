<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The HR profile of a `users` row (1:1 via user_id).
 *
 * @property int $id
 * @property int $user_id
 * @property string $employee_id
 * @property Carbon|null $date_of_birth
 * @property Carbon|null $date_of_joining
 * @property string $employee_status
 * @property string|null $id_type
 * @property string|null $citizenship
 * @property string|null $marital_status
 * @property bool $spouse_working
 * @property int $tax_children
 * @property bool $disabled
 * @property bool $spouse_disabled
 * @property bool $tax_resident
 * @property bool $lindung24_opt_out
 * @property string $zakat_monthly
 * @property string $cp38_monthly
 * @property Carbon|null $cp38_until
 */
#[Fillable([
    'user_id', 'employee_id', 'phone', 'date_of_birth', 'gender',
    'branch_id', 'department_id', 'designation_id', 'shift_id', 'date_of_joining', 'employment_type', 'employee_status',
    'address_line_1', 'address_line_2', 'city', 'state', 'country', 'postal_code',
    'emergency_contact_name', 'emergency_contact_relationship', 'emergency_contact_number',
    'bank_name', 'account_holder_name', 'account_number', 'bank_identifier_code', 'bank_branch', 'tax_payer_id', 'id_type', 'id_number',
    'citizenship', 'marital_status', 'spouse_working', 'tax_children', 'disabled', 'spouse_disabled', 'tax_resident', 'epf_number', 'socso_number', 'lindung24_opt_out', 'zakat_monthly', 'cp38_monthly', 'cp38_until',
])]
class Employee extends Model
{
    /** @use HasFactory<EmployeeFactory> */
    use HasFactory;

    public const STATUSES = ['active', 'inactive', 'probation', 'terminated'];

    public const GENDERS = ['male', 'female', 'other'];

    /** Identity documents: MyKad for Malaysians and PRs, passport for foreign staff. */
    public const ID_TYPES = ['mykad', 'passport'];

    /**
     * A MyKad number in its standard 12-digit form (YYMMDD-PB-####), whether typed with dashes, spaces or none.
     */
    public static function formatMyKad(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number) ?? '';

        return strlen($digits) === 12 ? substr($digits, 0, 6).'-'.substr($digits, 6, 2).'-'.substr($digits, 8) : $number;
    }

    public const EMPLOYMENT_TYPES = ['Full-time', 'Part-time', 'Contract', 'Temporary'];

    public const MARITAL_STATUSES = ['single', 'married', 'divorced', 'widowed'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'branch_id' => 'integer',
            'department_id' => 'integer',
            'designation_id' => 'integer',
            'shift_id' => 'integer',
            'date_of_birth' => 'date:Y-m-d',
            'date_of_joining' => 'date:Y-m-d',
            'spouse_working' => 'boolean',
            'tax_children' => 'integer',
            'disabled' => 'boolean',
            'spouse_disabled' => 'boolean',
            'tax_resident' => 'boolean',
            'lindung24_opt_out' => 'boolean',
            'zakat_monthly' => 'decimal:2',
            'cp38_monthly' => 'decimal:2',
            'cp38_until' => 'date:Y-m-d',
        ];
    }

    /**
     * Everyone for manage-any-employees; only the user's own record for manage-own-employees.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->can('manage-any-employees')) {
            $query->where('user_id', $user->can('manage-own-employees') ? $user->id : 0);
        }
    }

    /**
     * Their last day with the company: the earlier of an approved termination's date and an approved resignation's last
     * working day (someone can be dismissed while serving notice), ignoring any from before they (re)joined. Null while nothing is approved.
     */
    public function lastDay(): ?CarbonImmutable
    {
        $dates = $this->terminations->whereIn('status', ['in progress', 'completed'])->pluck('termination_date')
            ->concat($this->resignations->whereIn('status', ['approved', 'completed'])->pluck('last_working_day'))
            ->filter(fn ($date) => $date && (! $this->date_of_joining || $date->gte($this->date_of_joining)));

        return $dates->isEmpty() ? null : CarbonImmutable::parse($dates->min());
    }

    /**
     * Whether a completed payroll run paid them: their payslips must be kept, so they can no longer be deleted.
     */
    public function hasBeenPaid(): bool
    {
        return Payslip::query()->where('employee_id', $this->id)->whereHas('payrollRun', fn ($q) => $q->where('status', 'completed'))->exists();
    }

    /**
     * @return HasMany<Termination, $this>
     */
    public function terminations(): HasMany
    {
        return $this->hasMany(Termination::class);
    }

    /**
     * @return HasMany<Resignation, $this>
     */
    public function resignations(): HasMany
    {
        return $this->hasMany(Resignation::class);
    }

    /**
     * @return HasMany<EmployeeTaxOpening, $this>
     */
    public function taxOpenings(): HasMany
    {
        return $this->hasMany(EmployeeTaxOpening::class);
    }

    /**
     * @return HasMany<EmployeeTaxClaim, $this>
     */
    public function taxClaims(): HasMany
    {
        return $this->hasMany(EmployeeTaxClaim::class);
    }

    /**
     * @return HasMany<EmployeeBenefit, $this>
     */
    public function benefits(): HasMany
    {
        return $this->hasMany(EmployeeBenefit::class);
    }

    /**
     * Whether a completed monthly run has paid them for this month, so nothing new can change its tax.
     */
    public function monthIsPaid(int $year, int $month): bool
    {
        $start = CarbonImmutable::create($year, $month)->startOfMonth();

        return Payslip::query()->where('employee_id', $this->id)
            ->whereHas('payrollRun', fn ($run) => $run->where('status', 'completed')->where('payroll_frequency', 'monthly')
                ->whereDate('pay_period_start', '>=', $start->toDateString())->whereDate('pay_period_start', '<=', $start->endOfMonth()->toDateString()))
            ->exists();
    }

    /**
     * The next free code in the demo's EMP000001 format.
     */
    public static function nextCode(): string
    {
        $number = (int) static::query()->max('id');

        do {
            $code = 'EMP'.str_pad((string) ++$number, 6, '0', STR_PAD_LEFT);
        } while (static::query()->where('employee_id', $code)->exists());

        return $code;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<Designation, $this>
     */
    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }

    /**
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /**
     * @return HasMany<AttendanceRecord, $this>
     */
    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    /**
     * Today's attendance record (company timezone), or null before clocking in.
     */
    public function todayAttendance(): ?AttendanceRecord
    {
        return $this->attendanceRecords()->whereDate('date', AttendanceRecord::now()->toDateString())->first();
    }

    /**
     * Clock in for today (company timezone).
     *
     * @throws ValidationException when already clocked in today
     */
    public function clockIn(): AttendanceRecord
    {
        $now = AttendanceRecord::now();

        if ($this->todayAttendance()) {
            throw ValidationException::withMessages(['attendance' => __('You have already clocked in today.')]);
        }

        $record = new AttendanceRecord([
            'employee_id' => $this->id,
            'date' => $now->toDateString(),
            'clock_in' => $now->format('H:i'),
            'status' => 'present',
        ]);
        $record->computeTimes($this->shift)->save();

        return $record;
    }

    /**
     * Clock out of the open record from today or yesterday, so a night shift can clock out after midnight.
     *
     * @throws ValidationException when there is no open record
     */
    public function clockOut(): AttendanceRecord
    {
        $now = AttendanceRecord::now();

        $record = $this->attendanceRecords()
            ->whereNotNull('clock_in')
            ->whereNull('clock_out')
            ->whereDate('date', '>=', $now->subDay()->toDateString())
            ->latest('date')
            ->first()
            ?? throw ValidationException::withMessages(['attendance' => __('You have not clocked in today.')]);

        $record->clock_out = $now->format('H:i');
        $record->computeTimes($this->shift)->save();

        return $record;
    }

    /**
     * Uploaded identity, address, education and other documents, one per document type.
     *
     * @return HasMany<EmployeeDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }
}
