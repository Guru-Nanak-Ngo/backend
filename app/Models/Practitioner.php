<?php

namespace App\Models;

use App\Concerns\Auditable;
use Database\Factories\PractitionerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['user_id', 'department_id', 'title', 'specialty', 'bio', 'accepts_online_booking', 'is_active'])]
#[Hidden(['id', 'user_id', 'department_id'])]
class Practitioner extends Model
{
    /** @use HasFactory<PractitionerFactory> */
    use Auditable, HasFactory, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return HasMany<PractitionerSchedule, $this>
     */
    public function schedules(): HasMany
    {
        return $this->hasMany(PractitionerSchedule::class);
    }

    /**
     * @return HasMany<ScheduleException, $this>
     */
    public function exceptions(): HasMany
    {
        return $this->hasMany(ScheduleException::class);
    }

    public function displayName(): string
    {
        return trim(($this->title ? $this->title.' ' : '').$this->user?->name);
    }

    /**
     * Practitioners whose slots may be offered to the public.
     *
     * @param  Builder<Practitioner>  $query
     */
    public function scopeBookableOnline(Builder $query): void
    {
        $query->where('is_active', true)
            ->where('accepts_online_booking', true)
            ->whereHas('department', fn (Builder $department) => $department->bookableOnline())
            ->whereHas('user', fn (Builder $user) => $user->where('status', 'active'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'accepts_online_booking' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
