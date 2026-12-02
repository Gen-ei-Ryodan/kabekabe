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

    /**
     * Extend a member's membership by the given number of months (30 days per month).
     * Rules:
     * - Jika pembayaran setelah expired / baru: tgl_pembayaran + (30 * bulan) hari.
     * - Jika pembayaran sebelum expired: tgl_selesai_lama + (30 * bulan) hari + 1 hari.
     */
    public function extend(User $member, int $months, bool $startNow = false, ?Carbon $paymentDate = null): Membership
    {
        $membership = $this->ensureMembership($member);
        $now = $paymentDate ?? Carbon::now();
        $isCurrentlyActive = $membership->isActive();

        if ($startNow || ! $isCurrentlyActive) {
            $startedAt = $now;
            $newExpiry = (clone $now)->addDays($months * 30);
        } else {
            $startedAt = $membership->started_at ?? $now;
            $newExpiry = (clone $membership->expires_at)->addDays($months * 30)->addDay();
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
