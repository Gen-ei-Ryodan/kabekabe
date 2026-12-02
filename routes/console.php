<?php

use App\Models\Promo;
use App\Models\Membership;
use App\Models\MembershipStatusChange;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function () {
    Promo::query()
        ->where('is_active', true)
        ->whereNotNull('end_date')
        ->whereDate('end_date', '<', now()->toDateString())
        ->update(['is_active' => false]);
})->daily()->name('deactivate-expired-promos');

Schedule::call(function () {
    Membership::query()
        ->where('status', Membership::STATUS_ACTIVE)
        ->whereNotNull('expires_at')
        ->where('expires_at', '<=', now())
        ->orderBy('id')
        ->chunkById(100, function ($memberships) {
            foreach ($memberships as $membership) {
                $lastStatus = MembershipStatusChange::query()
                    ->where('member_id', $membership->member_id)
                    ->latest('changed_at')
                    ->latest('id')
                    ->value('to_status');

                if ($lastStatus !== Membership::STATUS_INACTIVE) {
                    MembershipStatusChange::create([
                        'member_id' => $membership->member_id,
                        'from_status' => Membership::STATUS_ACTIVE,
                        'to_status' => Membership::STATUS_INACTIVE,
                        'changed_at' => $membership->expires_at,
                    ]);
                }
            }
        });
})->daily()->name('record-membership-expirations');

