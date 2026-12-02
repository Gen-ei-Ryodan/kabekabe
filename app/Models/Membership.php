<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Carbon;

#[Fillable(['member_id', 'status', 'started_at', 'expires_at'])]
class Membership extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::created(function (Membership $membership) {
            if ($membership->isActive()) {
                MembershipStatusChange::create([
                    'member_id' => $membership->member_id,
                    'from_status' => Membership::STATUS_INACTIVE,
                    'to_status' => Membership::STATUS_ACTIVE,
                    'changed_at' => $membership->created_at ?? now(),
                ]);
            }

            static::syncFirstPartnerExpiry($membership);
        });

        static::updated(function (Membership $membership) {
            if ($membership->wasChanged(['status', 'expires_at'])) {
                $previousExpiry = $membership->getRawOriginal('expires_at');
                $previousStatus = $membership->getRawOriginal('status') ?? Membership::STATUS_INACTIVE;
                $previouslyActive = $previousStatus === Membership::STATUS_ACTIVE
                    && $previousExpiry !== null
                    && Carbon::parse($previousExpiry)->isFuture();
                $isActiveNow = $membership->isActive();

                if ($previousStatus === Membership::STATUS_ACTIVE
                    && $previousExpiry !== null
                    && Carbon::parse($previousExpiry)->isPast()) {
                    $lastChange = MembershipStatusChange::query()
                        ->where('member_id', $membership->member_id)
                        ->latest('changed_at')
                        ->latest('id')
                        ->first();

                    if ($lastChange?->to_status !== Membership::STATUS_INACTIVE) {
                        MembershipStatusChange::create([
                            'member_id' => $membership->member_id,
                            'from_status' => Membership::STATUS_ACTIVE,
                            'to_status' => Membership::STATUS_INACTIVE,
                            'changed_at' => $previousExpiry,
                        ]);
                    }
                }

                if ($previouslyActive !== $isActiveNow) {
                    MembershipStatusChange::create([
                        'member_id' => $membership->member_id,
                        'from_status' => $previouslyActive ? Membership::STATUS_ACTIVE : Membership::STATUS_INACTIVE,
                        'to_status' => $isActiveNow ? Membership::STATUS_ACTIVE : Membership::STATUS_INACTIVE,
                        'changed_at' => now(),
                    ]);
                }
            }

            static::syncFirstPartnerExpiry($membership);
        });
    }

    private static function syncFirstPartnerExpiry(Membership $membership): void
    {
        $partnerExpiry = $membership->isActive()
            ? $membership->expires_at
            : now()->subDay()->endOfDay();

        Partner::query()
            ->where('member_user_id', $membership->member_id)
            ->where('is_primary_member_business', true)
            ->get()
            ->each(function (Partner $partner) use ($partnerExpiry) {
                $partner->forceFill(['expires_at' => $partnerExpiry])->save();
            });
    }

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public function plan(): HasOneThrough
    {
        return $this->hasOneThrough(
            MembershipPlan::class,
            Payment::class,
            'member_id',
            'id',
            'member_id',
            'plan_id',
        )
            ->where('payments.status', Payment::STATUS_APPROVED)
            ->latest('payments.approved_at');
    }

    public function getLatestPlan()
    {
        $latestPayment = Payment::where('member_id', $this->member_id)
            ->where('status', Payment::STATUS_APPROVED)
            ->whereNotNull('plan_id')
            ->latest('approved_at')
            ->first();

        return $latestPayment?->plan;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->expires_at !== null
            && $this->expires_at->isAfter(now());
    }

    public function isExpiringSoon(int $days = 7): bool
    {
        return $this->isActive() && $this->expires_at->isBetween(now(), now()->addDays($days));
    }
}
