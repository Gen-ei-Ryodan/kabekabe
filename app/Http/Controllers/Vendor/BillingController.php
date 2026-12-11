<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\PartnerAd;
use App\Models\Promo;
use App\Models\Payment;
use App\Models\User;
use App\Services\ImageUploadService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BillingController extends Controller
{
    private function vendorUser(): ?User
    {
        return Auth::guard('partner')->user() ?? auth()->user();
    }

    public function index(): Response
    {
        $user = $this->vendorUser();
        $partner = $user?->partner;

        abort_if(! $partner, 403, 'Anda bukan akun Partner.');

        $isActive = $partner->isActive();

        $history = Payment::query()
            ->where('member_id', $user->id)
            ->latest('created_at')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'invoice_number' => $p->invoice_number,
                'period_months' => $p->period_months,
                'amount' => $p->amount,
                'status' => $p->status,
                'paid_at' => $p->paid_at?->translatedFormat('d M Y'),
                'notes' => $p->notes,
            ]);

        $ads = $partner->ads()
            ->with('promo:id,title')
            ->latest('created_at')
            ->get()
            ->map(fn (PartnerAd $ad) => [
                'id' => $ad->id,
                'type' => $ad->type,
                'type_label' => $ad->type === PartnerAd::TYPE_POPUP ? 'Pop-up Pembuka (3 Hari)' : 'Banner Beranda (7 Hari)',
                'promo_title' => $ad->promo_title ?: $ad->promo?->title,
                'pic_name' => $ad->pic_name,
                'pic_whatsapp' => $ad->pic_whatsapp,
                'image_url' => $ad->imageUrl(),
                'start_date' => $ad->start_date?->format('d M Y'),
                'end_date' => $ad->end_date?->format('d M Y'),
                'start_date_raw' => $ad->start_date?->format('Y-m-d'),
                'end_date_raw' => $ad->end_date?->format('Y-m-d'),
                'status' => $ad->status,
                'notes' => $ad->notes,
                'admin_feedback' => $ad->admin_feedback,
                'created_at' => $ad->created_at?->format('d M Y H:i'),
            ]);

        $promos = $partner->promos()
            ->where('status', 'approved')
            ->get(['id', 'title']);

        $hasPurchasedBanner = $partner->ads()
            ->where('type', PartnerAd::TYPE_BANNER)
            ->where(function ($query) {
                $query->where('status', PartnerAd::STATUS_PAID)
                    ->orWhereNotNull('paid_at');
            })
            ->exists();

        return Inertia::render('Vendor/Billing/Index', [
            'partner' => [
                'id' => $partner->id,
                'name' => $partner->name,
                'pic_name' => $partner->pic_name ?: $user?->name,
                'pic_whatsapp' => $partner->pic_whatsapp ?: ($partner->pic_phone ?: $user?->whatsapp),
                'category' => $partner->category,
                'status' => $partner->status ?? 'active',
                'status_label' => $isActive ? 'AKTIF' : 'TIDAK AKTIF',
                'is_active' => $isActive,
                'expires_at' => $partner->expires_at?->translatedFormat('d M Y'),
                'days_remaining' => $partner->expires_at ? max(0, (int) $partner->expires_at->diffInDays(now())) : null,
            ],
            'ads' => $ads,
            'promos' => $promos,
            'has_purchased_banner' => $hasPurchasedBanner,
            'history' => $history,
        ]);
    }

    public function storeAd(Request $request): RedirectResponse
    {
        $partner = $this->vendorUser()?->partner;
        abort_if(! $partner, 403);
        abort_unless($partner->isActive(), 403, 'Masa aktif partner telah berakhir.');

        $validated = $request->validate([
            'type' => ['required', 'in:popup,banner'],
            'promo_title' => ['required', 'string', 'max:255'],
            'promo_id' => ['required', 'integer', Rule::exists('promos', 'id')->where('partner_id', $partner->id)],
            'pic_name' => ['required', 'string', 'max:255'],
            'pic_whatsapp' => ['required', 'string', 'max:30'],
            'start_date' => ['required', 'date'],
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'promo_id.required' => 'Silakan pilih promo yang akan dihubungkan dengan iklan ini.',
        ]);

        if ($validated['type'] === PartnerAd::TYPE_POPUP) {
            $hasPurchasedBanner = $partner->ads()
                ->where('type', PartnerAd::TYPE_BANNER)
                ->where(function ($query) {
                    $query->where('status', PartnerAd::STATUS_PAID)
                        ->orWhereNotNull('paid_at');
                })
                ->exists();

            if (! $hasPurchasedBanner) {
                throw ValidationException::withMessages([
                    'type' => 'Pembelian Banner Slider Beranda wajib dilakukan sebelum mengajukan Pop-up Pembuka.',
                ]);
            }
        }

        $startDate = Carbon::parse($validated['start_date'])->startOfDay();
        // Popup 3 hari, Banner 7 hari
        $durationDays = $validated['type'] === PartnerAd::TYPE_POPUP ? 3 : 7;
        $endDate = $startDate->copy()->addDays($durationDays);

        if ($partner->expires_at) {
            $partnerExpiry = $partner->expires_at->copy()->startOfDay();

            if ($startDate->greaterThan($partnerExpiry)) {
                throw ValidationException::withMessages([
                    'start_date' => 'Tanggal mulai iklan melewati tanggal berakhirnya masa aktif partner.',
                ]);
            }

            if ($endDate->greaterThan($partnerExpiry)) {
                $endDate = $partnerExpiry;
            }
        }

        $imagePath = ImageUploadService::uploadAndResize($request->file('image'), 'partner-ads', 800, 800);

        PartnerAd::create([
            'partner_id' => $partner->id,
            'promo_id' => $validated['promo_id'] ?? null,
            'type' => $validated['type'],
            'promo_title' => $validated['promo_title'],
            'pic_name' => $validated['pic_name'],
            'pic_whatsapp' => $validated['pic_whatsapp'],
            'image_path' => $imagePath,
            'start_date' => $startDate->format('Y-m-d'),
            'end_date' => $endDate->format('Y-m-d'),
            'price' => 50000,
            'status' => PartnerAd::STATUS_PENDING,
            'notes' => $validated['notes'] ?? null,
        ]);

        // Sesuaikan tanggal promo agar otomatis sinkron dari awal pengajuan iklan oleh partner
        if (! empty($validated['promo_id']) && ($promo = $partner->promos()->find($validated['promo_id']))) {
            $promo->update([
                'start_date' => $startDate->format('Y-m-d'),
                'end_date' => $endDate->format('Y-m-d'),
            ]);
        }

        return back()->with('success', 'Pengajuan iklan berhasil dikirim! Menunggu persetujuan admin.');
    }

    public function payAd(PartnerAd $ad): RedirectResponse
    {
        $partner = $this->vendorUser()?->partner;
        abort_if(! $partner || $ad->partner_id !== $partner->id, 403);

        $ad->update([
            'status' => PartnerAd::STATUS_PAID,
            'paid_at' => now(),
        ]);

        return back()->with('success', 'Konfirmasi pembayaran berhasil dicatat! Admin telah diberitahu untuk segera mengatur penayangan iklan Anda.');
    }
}
