<?php

namespace App\Models;

use App\Projects\ProjectStructureService;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * Note: uuid is intentionally excluded — it is auto-generated in the creating hook below.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Auto-generate a UUID for new Company records.
     */
    protected static function booted(): void
    {
        static::creating(function (Company $company) {
            if (empty($company->uuid)) {
                $company->uuid = Str::uuid()->toString();
            }
        });
        // Phase 3.5: every new tenant starts with the default project roles (idempotent, insert-only).
        static::created(function (Company $company) {
            if (Schema::hasTable('project_roles')) {
                ProjectStructureService::ensureDefaults((int) $company->id);
            }
        });
    }

    /**
     * Get the users associated with the company.
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Get the departments associated with the company.
     */
    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }

    /**
     * Get the job titles associated with the company.
     */
    public function jobTitles(): HasMany
    {
        return $this->hasMany(JobTitle::class);
    }

    /**
     * Get the employees associated with the company.
     */
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /**
     * Get the CEO employee of the company.
     */
    public function ceoEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'ceo_employee_id');
    }

    /**
     * Get projects of the company.
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * Get leave types of the company.
     */
    public function leaveTypes(): HasMany
    {
        return $this->hasMany(LeaveType::class);
    }

    /**
     * Get work schedules of the company.
     */
    public function workSchedules(): HasMany
    {
        return $this->hasMany(CompanyWorkSchedule::class);
    }

    /**
     * Get active work schedule of the company.
     */
    public function activeWorkSchedule(): ?CompanyWorkSchedule
    {
        return $this->workSchedules()->where('is_active', true)->first();
    }

    /**
     * Get holidays of the company.
     */
    public function holidays(): HasMany
    {
        return $this->hasMany(CompanyHoliday::class);
    }
}
