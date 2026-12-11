<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SendNotificationRequest;
use App\Models\AppNotification;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function index(Request $request): Response
    {
        $recipients = User::query()->whereIn('role', [User::ROLE_MEMBER, User::ROLE_VENDOR])
            ->with(['membership', 'partner.memberUser.membership'])->orderBy('name')->get();

        return Inertia::render('Admin/Notifications/Index', [
            'sent' => AppNotification::query()
                ->with('user:id,name,member_code')
                ->latest()
                ->limit(30)
                ->get(),
            'recipients' => $recipients->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'member_code' => $user->member_code,
                'role' => $user->role,
                'account_status' => ($user->role === User::ROLE_MEMBER ? ($user->membership?->isActive() ?? false) : ($user->partner?->isActive() ?? false)) ? 'active' : 'inactive',
                'expiring_7_days' => $user->role === User::ROLE_MEMBER
                    ? ($user->membership?->isExpiringSoon(7) ?? false)
                    : (bool) ($user->partner?->isActive() && $user->partner->expires_at?->isBetween(now(), now()->addDays(7))),
            ])->values(),
        ]);
    }

    public function store(SendNotificationRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $audienceIds = $this->recipientQuery($validated['audience'])->with(['membership', 'partner.memberUser.membership'])->get()
            ->filter(fn (User $user) => $this->matchesAccountStatus($user, $validated['account_status']))
            ->pluck('id');
        $recipientIds = $validated['target_mode'] === 'specific'
            ? $audienceIds->intersect(collect($validated['recipient_ids'] ?? [])->map(fn ($id) => (int) $id))
            : $audienceIds;
        $count = $this->notifications->broadcastToUsers($recipientIds, $validated['title'], $validated['body'], $validated['type'] ?? null, $validated['action_url'] ?? null);
        $message = "Notifikasi terkirim ke {$count} akun.";

        return redirect()
            ->route('admin.notifications.index')
            ->with('success', $message);
    }

    private function recipientQuery(string $audience)
    {
        $roles = match ($audience) {
            'member' => [User::ROLE_MEMBER],
            'partner' => [User::ROLE_VENDOR],
            default => [User::ROLE_MEMBER, User::ROLE_VENDOR],
        };

        return User::query()->whereIn('role', $roles);
    }

    private function matchesAccountStatus(User $user, string $status): bool
    {
        if ($status === 'all') return true;
        if ($user->role === User::ROLE_MEMBER) {
            return match ($status) {
                'active' => $user->membership?->isActive() ?? false,
                'inactive' => ! ($user->membership?->isActive() ?? false),
                'expiring_7_days' => $user->membership?->isExpiringSoon(7) ?? false,
            };
        }
        $partner = $user->partner;
        return match ($status) {
            'active' => $partner?->isActive() ?? false,
            'inactive' => ! ($partner?->isActive() ?? false),
            'expiring_7_days' => (bool) ($partner?->isActive() && $partner->expires_at?->isBetween(now(), now()->addDays(7))),
        };
    }
}
