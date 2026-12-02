<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Fillable(['user_id', 'member_user_id', 'is_primary_member_business', 'master_identity_id', 'name', 'trade_name', 'slug', 'category', 'description', 'address', 'employee_count', 'established_since', 'is_member', 'member_id_number', 'member_name', 'member_email', 'member_birth_date', 'member_code', 'phone', 'email', 'logo', 'is_active', 'status', 'expires_at', 'sort_number', 'total_belanja', 'diskon1', 'diskon2', 'diskon3', 'pic_name', 'pic_email', 'pic_whatsapp', 'pic_phone', 'district', 'city', 'industry', 'joined_at', 'hobbies', 'date_of_birth'])]
#[Appends(['logo_url', 'is_partnership_active'])]
class Partner extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_member' => 'boolean',
            'is_primary_member_business' => 'boolean',
            'expires_at' => 'datetime',
            'joined_at' => 'datetime',
            'member_birth_date' => 'date',
            'hobbies' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function memberUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_user_id');
    }

    public function masterIdentity(): BelongsTo
    {
        return $this->belongsTo(MasterIdentity::class, 'master_identity_id');
    }

    public function isLinkedToMember(): bool
    {
        return $this->member_user_id !== null;
    }

    public function promos(): HasMany
    {
        return $this->hasMany(Promo::class, 'partner_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'partner_id');
    }

    public function ads(): HasMany
    {
        return $this->hasMany(PartnerAd::class, 'partner_id');
    }

    public function logoUrl(): ?string
    {
        if (! $this->logo) {
            return null;
        }

        return '/storage/'.$this->logo;
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logoUrl();
    }

    public function getIsPartnershipActiveAttribute(): bool
    {
        return $this->isActive();
    }

    public function isActive(): bool
    {
        $requiredAttributes = ['is_active', 'status', 'expires_at', 'is_primary_member_business', 'member_user_id'];
        if ($this->exists && array_diff($requiredAttributes, array_keys($this->getAttributes())) !== []) {
            return self::query()->active()->whereKey($this->getKey())->exists();
        }

        $active = ($this->status === null || $this->status === self::STATUS_ACTIVE)
            && (bool) $this->is_active
            && ($this->expires_at === null || $this->expires_at->isFuture());

        if (! $active) {
            return false;
        }

        return ! $this->is_primary_member_business
            || ($this->memberUser?->hasActiveMembership() ?? false);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', self::STATUS_ACTIVE);
            })
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->where(function ($q) {
                $q->where('is_primary_member_business', false)
                    ->orWhereHas('memberUser.membership', fn ($membership) => $membership
                        ->where('status', 'active')
                        ->where('expires_at', '>', now()));
            });
    }

    protected static function booted(): void
    {
        static::created(function (Partner $partner) {
            if ($partner->member_user_id) {
                $partner->ensurePrimaryBusinessForMember((int) $partner->member_user_id);
            }
        });

        static::updated(function (Partner $partner) {
            if ($partner->wasChanged(['expires_at', 'status', 'is_active'])) {
                $limit = $partner->isActive()
                    ? $partner->expires_at?->toDateString()
                    : now()->subDay()->toDateString();

                if ($limit) {
                    $partner->capPromotionsTo($limit);
                }
            }

            if (! $partner->wasChanged('member_user_id')) {
                return;
            }

            $previousMemberId = $partner->getPrevious()['member_user_id'] ?? null;
            $currentMemberId = $partner->member_user_id;

            if ($previousMemberId && (int) $previousMemberId !== (int) $currentMemberId) {
                if ($partner->is_primary_member_business) {
                    $partner->forceFill(['is_primary_member_business' => false])->saveQuietly();
                }

                $partner->ensurePrimaryBusinessForMember((int) $previousMemberId);
            }

            if ($currentMemberId) {
                $partner->ensurePrimaryBusinessForMember((int) $currentMemberId);
            }
        });

        static::deleted(function (Partner $partner) {
            if ($partner->is_primary_member_business && $partner->member_user_id) {
                $partner->ensurePrimaryBusinessForMember((int) $partner->member_user_id);
            }
        });
    }

    private function capPromotionsTo(string $limit): void
    {
        $this->promos()->whereDate('end_date', '>', $limit)->update(['end_date' => $limit]);
        $this->ads()->whereDate('end_date', '>', $limit)->update(['end_date' => $limit]);
    }

    private function ensurePrimaryBusinessForMember(int $memberId): void
    {
        DB::transaction(function () use ($memberId) {
            $member = User::query()->with('membership')->lockForUpdate()->find($memberId);
            if (! $member) {
                return;
            }

            $primaryExists = self::query()
                ->where('member_user_id', $memberId)
                ->where('is_primary_member_business', true)
                ->exists();

            if ($primaryExists) {
                return;
            }

            $firstBusiness = self::query()
                ->where('member_user_id', $memberId)
                ->orderBy('id')
                ->first();

            if (! $firstBusiness) {
                return;
            }

            $membership = $member->membership;
            $expiresAt = $membership?->isActive() ? $membership->expires_at : now()->subDay()->endOfDay();

            $firstBusiness->forceFill([
                'is_primary_member_business' => true,
                'expires_at' => $expiresAt,
            ])->saveQuietly();

            $firstBusiness->capPromotionsTo($expiresAt?->toDateString() ?? now()->subDay()->toDateString());
        });
    }

    public static function slugFor(string $name): string
    {
        return Str::slug($name).'-'.Str::lower(Str::random(4));
    }
}
