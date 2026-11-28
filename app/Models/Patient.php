<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Enums\Gender;
use App\Enums\PatientSource;
use App\Support\PhoneNumber;
use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'first_name', 'last_name', 'other_names', 'gender', 'date_of_birth', 'phone', 'email', 'national_id',
    'address', 'next_of_kin_name', 'next_of_kin_phone', 'next_of_kin_relationship', 'user_id', 'source', 'registered_by',
])]
#[Hidden(['id', 'user_id', 'registered_by'])]
class Patient extends Model
{
    /** @use HasFactory<PatientFactory> */
    use Auditable, HasFactory, HasUlids, SoftDeletes;

    /**
     * Stored as "[redacted]" in audit logs.
     *
     * @var list<string>
     */
    protected array $auditRedact = ['national_id'];

    protected static function booted(): void
    {
        static::created(function (Patient $patient): void {
            $patient->patient_no = sprintf('GNH-%06d', $patient->id);
            $patient->saveQuietly();
        });
    }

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
        return $this->belongsTo(User::class);
    }

    public function fullName(): string
    {
        return trim(implode(' ', array_filter([$this->first_name, $this->other_names, $this->last_name])));
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id !== null && $this->user_id === $user->id;
    }

    /**
     * Free-text search on name, phone, patient number and national ID.
     *
     * @param  Builder<Patient>  $query
     */
    public function scopeSearch(Builder $query, string $term): void
    {
        $like = '%'.addcslashes($term, '%_\\').'%';
        $phone = PhoneNumber::normalize($term);

        $query->where(function (Builder $inner) use ($like, $phone, $term): void {
            $inner->where('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)
                ->orWhere('other_names', 'like', $like)
                ->orWhere('patient_no', 'like', $like)
                ->orWhere('national_id', $term)
                ->orWhere('phone', 'like', $like);

            if ($phone !== null) {
                $inner->orWhere('phone', $phone);
            }
        });
    }

    /**
     * The duplicate key used to spot a patient registered twice.
     *
     * @param  Builder<Patient>  $query
     */
    public function scopeDuplicateOf(Builder $query, string $phone, ?string $dateOfBirth, string $firstName): void
    {
        $query->where('phone', PhoneNumber::normalize($phone) ?? $phone)
            ->whereDate('date_of_birth', $dateOfBirth)
            ->whereRaw('LOWER(first_name) = ?', [mb_strtolower(trim($firstName))]);
    }

    /**
     * @return Attribute<string, string>
     */
    protected function phone(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => PhoneNumber::normalize($value) ?? $value);
    }

    /**
     * @return Attribute<?string, ?string>
     */
    protected function nextOfKinPhone(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => PhoneNumber::normalize($value) ?? $value);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'gender' => Gender::class,
            'source' => PatientSource::class,
            'date_of_birth' => 'date:Y-m-d',
        ];
    }
}
