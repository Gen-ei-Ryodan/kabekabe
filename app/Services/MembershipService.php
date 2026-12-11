<?php

namespace App\Services;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Carbon;

class MembershipService
{
    public function ensureMembership(User $member): Membership
    {
        $membership = $member->relationLoaded('membership')
            ? $member->membership
            : $member->membership()->first();

        if (! $membership) {
            $membership = $member->membership()->create([
                'status' => Membership::STATUS_INACTIVE,
            ]);
        }

        $member->setRelation('membership', $membership);

        return $membership;
    }

    /** Extend membership using calendar months, with expiry aligned to the first day. */
    public function extend(User $member, int $months, bool $startNow = false, ?Carbon $paymentDate = null): Membership
    {
        $membership = $this->ensureMembership($member);
        $now = $paymentDate ?? Carbon::now();
        $isCurrentlyActive = $membership->isActive();

        if ($startNow || ! $isCurrentlyActive) {
            $startedAt = $now;
            $newExpiry = self::expiryAfterCalendarMonths(null, $months, $now);
        } else {
            $startedAt = $membership->started_at ?? $now;
            $newExpiry = self::expiryAfterCalendarMonths($membership->expires_at, $months, $now);
        }

        $membership->forceFill([
            'status' => Membership::STATUS_ACTIVE,
            'started_at' => $startedAt,
            'expires_at' => $newExpiry,
        ])->save();

        $member->setRelation('membership', $membership->fresh());

        $this->syncPrimaryPartnerExpiry($member, $newExpiry);

        return $membership->fresh();
    }

    public static function expiryAfterCalendarMonths(?Carbon $currentExpiry, int $months, Carbon $paymentDate): Carbon
    {
        if ($currentExpiry && $currentExpiry->isAfter($paymentDate)) {
            $base = $currentExpiry->copy()->startOfDay();
            if ($base->day !== 1) {
                $base->startOfMonth()->addMonthNoOverflow();
            }
        } else {
            $base = $paymentDate->copy()->startOfMonth();
        }

        return $base->addMonthsNoOverflow($months)->startOfDay();
    }

    public function syncPrimaryPartnerExpiry(User $member, Carbon $memberNewExpiry): void
    {
        $partner = $member->linkedPartners()
            ->where('is_primary_member_business', true)
            ->first();

        if (! $partner) {
            return;
        }

        // Akun partner gratis pertama mengikuti tanggal membership. Usaha lain
        // tidak disentuh dan tetap memakai masa aktif partner masing-masing.
        $partner->forceFill(['expires_at' => $memberNewExpiry])->save();
    }

    public function deactivate(User $member): Membership
    {
        $membership = $this->ensureMembership($member);

        $membership->forceFill([
            'status' => Membership::STATUS_INACTIVE,
        ])->save();

        $member->setRelation('membership', $membership->fresh());

        return $membership->fresh();
    }

    public function activate(User $member, int $months = 12): Membership
    {
        return $this->extend($member, $months, startNow: true);
    }

    /**
     * Activate a member's membership until an explicit expiry date.
     */
    public function activateUntil(User $member, string|Carbon $expiresAt): Membership
    {
        $membership = $this->ensureMembership($member);

        $membership->forceFill([
            'status' => Membership::STATUS_ACTIVE,
            'started_at' => Carbon::now(),
            'expires_at' => Carbon::parse($expiresAt)->endOfDay(),
        ])->save();

        $member->setRelation('membership', $membership->fresh());

        return $membership->fresh();
    }

    public function isActive(User $member): bool
    {
        return $member->hasActiveMembership();
    }
}
