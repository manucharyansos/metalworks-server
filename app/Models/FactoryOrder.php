<?php

namespace App\Models;

use DateTime;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class FactoryOrder extends Model
{
    use HasFactory, \App\Models\Concerns\BelongsToCompany;

    protected $with = ['helpers:id,name'];

    public function helpers(): BelongsToMany {
        return $this->belongsToMany(User::class, 'factory_order_helpers')->using(CompanyPivot::class)->withTimestamps();
    }

    protected $fillable = [
        'order_id',
        'factory_id',
        'status',
        'canceling',
        'cancel_date',
        'finish_date',
        'operator_finish_date',
        'admin_confirmation_date',
        'operator_id',
        'confirmation_required', 'confirmation_method', 'evidence_text', 'evidence_photo_path',
        'engineer_confirmation_at', 'engineer_confirmation_user_id', 'completed_at',
        'depends_on_id', 'predecessor_ids', 'route_position', 'ready_at', 'return_note', 'returned_at', 'deadline', 'priority',
        'planned_start', 'paint_ral', 'primer_required',
    ];

    // Timestamps written with now() are serialized with their timezone
    // (ISO 8601), so browsers show the local time instead of raw UTC text.
    protected $casts = ['task_scoped_operator' => 'boolean', 'confirmation_required' => 'boolean', 'primer_required' => 'boolean', 'predecessor_ids' => 'array', 'route_position' => 'integer',
        'completed_at' => 'datetime', 'engineer_confirmation_at' => 'datetime', 'ready_at' => 'datetime'];
    protected $hidden = ['evidence_photo_path', 'dependsOn'];
    protected $appends = ['team_version', 'awaiting_engineer_confirmation', 'has_evidence_photo', 'is_blocked', 'waiting_for'];

    public function getTeamVersionAttribute(): string { return \App\Support\TaskTeam::version($this); }

    public function dependsOn(): BelongsTo
    {
        return $this->belongsTo(self::class, 'depends_on_id');
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(TaskChangeRequest::class, 'factory_order_id');
    }

    // At most one request waits for the engineer at a time.
    public function pendingRequest(): HasOne
    {
        return $this->hasOne(TaskChangeRequest::class, 'factory_order_id')->where('status', TaskChangeRequest::PENDING)->orderByDesc('id');
    }

    public function isWorkCompleted(): bool
    {
        return (bool) $this->completed_at || (in_array($this->status, ['finished', 'completed', 'done'], true)
            && (!$this->confirmation_required || $this->engineer_confirmation_at));
    }

    public function getIsBlockedAttribute(): bool
    {
        $ids = $this->dependencyIds();
        if (!$ids) return false;
        $steps = $this->prerequisites();
        return $steps->count() !== count($ids) || $steps->contains(fn ($step) => $step->factory?->is_workshop && !$step->isWorkCompleted());
    }

    public function dependencyIds(): array
    {
        return array_values(array_unique(array_map('intval', $this->predecessor_ids ?? ($this->depends_on_id ? [$this->depends_on_id] : []))));
    }

    private function prerequisites()
    {
        // Never serialize another workshop's files or operator through this relation.
        $ids = $this->dependencyIds();
        return $ids ? self::where('order_id', $this->order_id)->whereIn('id', $ids)->with('factory')->get() : collect();
    }

    public function getWaitingForAttribute(): array
    {
        return $this->prerequisites()->filter(fn ($step) => $step->factory?->is_workshop && !$step->isWorkCompleted())
            ->map(fn ($step) => $step->factory->name)->values()->all();
    }

    public function getAwaitingEngineerConfirmationAttribute(): bool
    {
        return $this->confirmation_required && in_array($this->status, ['finished', 'completed', 'done'], true) && !$this->engineer_confirmation_at;
    }

    public function getHasEvidencePhotoAttribute(): bool { return (bool) $this->evidence_photo_path; }

    public function scopeAwaitingEngineer($query)
    {
        return $query->where('confirmation_required', true)->whereIn('status', ['finished', 'completed', 'done'])->whereNull('engineer_confirmation_at');
    }

    public function scopeForWorkshops($query)
    {
        return $query->whereHas('factory', fn ($factory) => $factory->workshops());
    }

    public function scopeVisibleOnBoard($query)
    {
        return $query->where(fn ($q) => $q->whereNull('completed_at')->orWhere('completed_at', '>', now()->subHours(48)));
    }

    protected static function booted(): void
    {
        static::deleting(function (FactoryOrder $step): void {
            $step->changeRequests()->delete();
            TaskNotification::where('factory_order_id', $step->id)->delete();
        });

        static::saving(function (FactoryOrder $factoryOrder): void {
            if (!$factoryOrder->exists || $factoryOrder->isDirty('status')) {
                $status = $factoryOrder->status;

                if (
                    $status !== null &&
                    $status !== '' &&
                    !in_array($status, ['pending', 'waiting'], true) &&
                    !FactoryOrderStatus::where('value', $status)->exists()
                ) {
                    throw ValidationException::withMessages([
                        'factory_order.status' => ['Արտադրամասի կարգավիճակը թույլատրելի չէ։'],
                    ]);
                }
            }

            if (
                $factoryOrder->operator_id &&
                (!$factoryOrder->exists || $factoryOrder->isDirty('operator_id') || $factoryOrder->isDirty('factory_id'))
            ) {
                $operatorMatchesFactory = $factoryOrder->task_scoped_operator
                    ? (bool) \App\Support\TaskTeam::worker((int) $factoryOrder->operator_id, (int) $factoryOrder->factory_id)
                    : User::query()
                    ->whereKey($factoryOrder->operator_id)
                    ->assignedToFactory((int) $factoryOrder->factory_id)
                    ->exists();

                if (!$operatorMatchesFactory) {
                    throw ValidationException::withMessages([
                        'operator_id' => ['Ընտրված աշխատակիցը չի պատկանում այս արտադրամասին։'],
                    ]);
                }
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function files(): BelongsToMany
    {
        return $this->belongsToMany(PmpFiles::class, 'factory_order_files')
            ->using(CompanyPivot::class)
            ->withPivot(array_merge(['quantity', 'material_type', 'thickness', 'dimensions', 'inspection_required', 'task_file_revision_id'],
                \App\Support\WorkshopFunctions::enabled() ? ['production_functions'] : []))
            ->withTimestamps();
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function factory(): BelongsTo
    {
        return $this->belongsTo(Factory::class, 'factory_id');
    }

    public function getCreatedAtAttribute($value): string
    {
        return (new DateTime($value))->format('d/m/Y');
    }
}
