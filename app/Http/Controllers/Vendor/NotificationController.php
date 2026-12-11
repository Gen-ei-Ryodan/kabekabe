<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Services\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    private function user()
    {
        return Auth::guard('partner')->user() ?? auth()->user();
    }

    public function index(): Response
    {
        return Inertia::render('Vendor/Notifications/Index', [
            'notifications' => $this->user()->appNotifications()->latest()->paginate(15)->withQueryString(),
        ]);
    }

    public function read(AppNotification $notification): RedirectResponse
    {
        abort_unless($notification->user_id === $this->user()->id, 403);
        $notification->markAsRead();
        return $notification->action_url ? redirect($notification->action_url) : back();
    }

    public function readAll(): RedirectResponse
    {
        $this->notifications->markAllAsRead($this->user());
        return back();
    }
}
