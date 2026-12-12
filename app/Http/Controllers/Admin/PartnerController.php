<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePartnerRequest;
use App\Http\Requests\UpdatePartnerRequest;
use App\Models\MasterIdentity;
use App\Models\Partner;
use App\Models\User;
use App\Services\ApprovalNotifier;
use App\Services\ImageUploadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PartnerController extends Controller
{
    public function index(Request $request): Response
    {
        $query = Partner::query()->with([
            'user:id,name,email,approval_status',
            'memberUser:id,name,email,member_code',
            'memberUser.membership:id,member_id,status,expires_at',
        ]);

        $search = $request->string('search')->toString();
        $category = $request->string('category')->toString();
        $status = $request->string('status')->toString();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%");
            });
        }

        if ($status === 'pending') {
            $query->where(function ($q) {
                $q->where('status', 'inactive')
                    ->whereHas('user', fn ($u) => $u->where('approval_status', User::APPROVAL_PENDING));
            });
        } elseif ($status === 'active') {
            $query->whereDoesntHave('user', fn ($u) => $u->where('approval_status', User::APPROVAL_PENDING))
                ->active();
        } elseif ($status === 'inactive') {
            $query->whereDoesntHave('user', fn ($u) => $u->where('approval_status', User::APPROVAL_PENDING))
                ->where(function ($q) {
                $q->where('is_active', false)
                    ->orWhere('status', Partner::STATUS_INACTIVE)
                    ->orWhere('expires_at', '<=', now())
                    ->orWhere(function ($q) {
                        $q->where('is_primary_member_business', true)
                            ->whereDoesntHave('memberUser.membership', fn ($membership) => $membership
                                ->where('status', 'active')
                                ->where('expires_at', '>', now()));
                    });
            });
        }

        if ($category !== '') {
            $query->where('category', $category);
        }

        $partners = $query->orderByRaw('COALESCE(sort_number, 999999) ASC')
            ->orderBy('name')
            ->paginate(12)
            ->withQueryString();

        $drawer = $this->drawerPayload($request);

        if ($drawer !== null) {
            $partners->appends($request->except(['drawer', 'id']));
        }

        $partnerBase = Partner::query();
        $pendingCount = (clone $partnerBase)
            ->where('status', 'inactive')
            ->whereHas('user', fn ($u) => $u->where('approval_status', User::APPROVAL_PENDING))
            ->count();
        $activeCount = (clone $partnerBase)
            ->whereDoesntHave('user', fn ($u) => $u->where('approval_status', User::APPROVAL_PENDING))
            ->active()->count();
        $inactiveCount = (clone $partnerBase)
            ->whereDoesntHave('user', fn ($u) => $u->where('approval_status', User::APPROVAL_PENDING))
            ->where(function ($q) {
                $q->where('is_active', false)
                    ->orWhere('status', Partner::STATUS_INACTIVE)
                    ->orWhere('expires_at', '<=', now())
                    ->orWhere(function ($q) {
                        $q->where('is_primary_member_business', true)
                            ->whereDoesntHave('memberUser.membership', fn ($membership) => $membership
                                ->where('status', 'active')
                                ->where('expires_at', '>', now()));
                    });
            })->count();

        return Inertia::render('Admin/Partners/Index', [
            'partners' => $partners,
            'all_count' => (clone $partnerBase)->count(),
            'pending_count' => $pendingCount,
            'active_count' => $activeCount,
            'inactive_count' => $inactiveCount,
            'filters' => ['search' => $search, 'category' => $category, 'status' => $status],
            'categories' => Partner::query()->select('category')->distinct()->orderBy('category')->pluck('category'),
            'drawer' => $drawer,
        ]);
    }

    private function drawerPayload(Request $request): ?array
    {
        $mode = $request->string('drawer')->toString();

        if (! in_array($mode, ['create', 'edit'], true)) {
            return null;
        }

        $drawer = ['mode' => $mode];

        if ($mode === 'edit') {
            $partner = Partner::query()->with('user:id,name,nickname,email,approval_status,birth_date,birth_place,hobbies,gender,marital_status,religion,place_of_worship_address,phone,address,city,district')->find($request->integer('id'));

            if ($partner) {
                $drawer['partner'] = $partner;
            }
        }

        return $drawer;
    }

    public function show(Partner $partner): Response
    {
        return Inertia::render('Admin/Partners/Show', [
            'partner' => $partner->load([
                'user:id,name,email',
                'memberUser:id,name,email,member_code',
                'memberUser.membership:id,member_id,status,expires_at',
            ]),
            'transactions' => $partner->transactions()->with('member:id,name')->latest('transacted_at')->limit(10)->get(),
            'promos' => $partner->promos()->latest()->limit(10)->get(),
        ]);
    }

    public function store(StorePartnerRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $isMember = ($validated['is_member'] ?? '') === 'yes' || filter_var($validated['is_member'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // Handle Master Identity based on is_member status
        if ($isMember) {
            // Cari User member via member_email dan gunakan MasterIdentity miliknya
            $member = User::query()->where('role', User::ROLE_MEMBER)->where('email', $validated['member_email'] ?? '')->first();

            if (! $member) {
                return back()->withErrors(['member_email' => 'Email member tidak ditemukan.'])->withInput();
            }

            $identity = $member->masterIdentity ?? MasterIdentity::forEmail($member->email, [
                'name' => $member->name,
                'phone' => $member->phone,
            ]);
            $masterIdentityId = $identity?->id;
        } else {
            // Bukan member: buat/kaitkan MasterIdentity::forEmail dari biodata PIC
            $identity = MasterIdentity::forEmail($validated['vendor_email'], [
                'name' => $validated['vendor_name'],
                'phone' => $validated['phone'] ?? null,
                'birth_date' => $validated['birth_date'] ?? null,
                'birth_place' => $validated['birth_place'] ?? null,
                'gender' => $validated['gender'] ?? null,
                'religion' => $validated['religion'] ?? null,
                'marital_status' => $validated['marital_status'] ?? null,
                'address' => $validated['member_address'] ?? $validated['address'] ?? null,
                'city' => $validated['member_city'] ?? $validated['city'] ?? null,
                'district' => $validated['member_district'] ?? $validated['district'] ?? null,
                'hobbies' => $validated['hobbies'] ?? null,
            ]);
            $masterIdentityId = $identity?->id;
        }

        // Hitung category dari industry menggunakan PartnerCategory::fromIndustries
        $industryInput = $validated['industry'] ?? null;
        $industryArray = is_array($industryInput) ? $industryInput : ($industryInput ? explode(',', (string) $industryInput) : []);
        $industryArray = array_map('trim', array_filter($industryArray));
        $category = ! empty($validated['category']) ? $validated['category'] : PartnerCategory::fromIndustries($industryArray);
        $industryString = is_array($industryInput) ? implode(', ', $industryArray) : ($industryInput ?? null);

        // Bersihkan akun vendor yatim piatu (bekas partner yang pernah dihapus)
        User::query()
            ->where('role', User::ROLE_VENDOR)
            ->where('email', $validated['vendor_email'])
            ->doesntHave('partner')
            ->delete();

        // Create vendor user
        $vendorUser = User::create([
            'name' => $validated['vendor_name'],
            'nickname' => $validated['nickname'] ?? null,
            'email' => $validated['vendor_email'],
            'password' => $validated['vendor_password'],
            'must_change_password' => (bool) ($validated['must_change_password'] ?? false),
            'role' => User::ROLE_VENDOR,
            'master_identity_id' => $masterIdentityId,
            'phone' => $validated['phone'] ?? null,
            'whatsapp' => $validated['phone'] ?? null,
            'gender' => $isMember ? null : ($validated['gender'] ?? null),
            'birth_date' => $isMember ? null : ($validated['birth_date'] ?? null),
            'birth_place' => $isMember ? null : ($validated['birth_place'] ?? null),
            'hobbies' => $isMember ? null : ($validated['hobbies'] ?? null),
            'marital_status' => $isMember ? null : ($validated['marital_status'] ?? null),
            'religion' => $isMember ? null : ($validated['religion'] ?? null),
            'place_of_worship_address' => $isMember ? null : ($validated['place_of_worship_address'] ?? null),
            'address' => $isMember ? ($validated['address'] ?? null) : ($validated['member_address'] ?? $validated['address'] ?? null),
            'district' => $isMember ? ($validated['district'] ?? null) : ($validated['member_district'] ?? $validated['district'] ?? null),
            'city' => $isMember ? ($validated['city'] ?? null) : ($validated['member_city'] ?? $validated['city'] ?? null),
            'approval_status' => User::APPROVAL_APPROVED,
        ]);

        $partner = $vendorUser->partner()->create([
            'name' => $validated['name'],
            'trade_name' => $validated['trade_name'] ?? null,
            'slug' => Partner::slugFor(($validated['trade_name'] ?? null) ?: $validated['name']),
            'category' => $category,
            'industry' => $industryString,
            'employee_count' => $validated['employee_count'] ?? null,
            'established_since' => $validated['established_since'] ?? null,
            'pic_name' => $isMember ? ($member?->name ?: $validated['vendor_name']) : ($validated['pic_name'] ?? $validated['vendor_name']),
            'pic_email' => $isMember ? null : ($validated['pic_email'] ?? null),
            'pic_whatsapp' => $isMember ? null : ($validated['pic_whatsapp'] ?? null),
            'pic_phone' => $isMember ? null : ($validated['pic_phone'] ?? null),
            'description' => $validated['description'] ?? null,
            'address' => $validated['address'] ?? null,
            'district' => $validated['district'] ?? null,
            'city' => $validated['city'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'logo' => $request->hasFile('logo') ? ImageUploadService::uploadAndResize($request->file('logo'), 'partner-logos', 600, 600) : null,
            'joined_at' => $validated['joined_at'] ?? now(),
            'expires_at' => $validated['expires_at'] ?? now()->addYear(),
            'is_active' => true,
            'status' => Partner::STATUS_ACTIVE,
            'is_member' => $isMember,
            'member_user_id' => $isMember ? $member?->id : null,
            'member_email' => $isMember ? $member?->email : null,
            'member_code' => $isMember ? $member?->member_code : null,
            'member_id_number' => $isMember ? ($member?->member_code ?? $validated['member_id_number'] ?? null) : null,
            'member_name' => $isMember ? ($member?->name ?? $validated['vendor_name']) : ($validated['member_name'] ?? $validated['vendor_name']),
            'member_birth_date' => $isMember ? ($member?->birth_date?->toDateString() ?? $validated['member_birth_date'] ?? null) : ($validated['member_birth_date'] ?? null),
            'total_belanja' => $validated['total_belanja'] ?? null,
            'diskon1' => $validated['diskon1'] ?? null,
            'diskon2' => $validated['diskon2'] ?? null,
            'diskon3' => $validated['diskon3'] ?? null,
            'sort_number' => $validated['sort_number'] ?? null,
            'master_identity_id' => $masterIdentityId,
        ]);

        return redirect()
            ->route('admin.partners.index')
            ->with('success', "Partner {$partner->name} created successfully.");
    }

    public function update(UpdatePartnerRequest $request, Partner $partner): RedirectResponse
    {
        $validated = $request->validated();
        $isMember = ($validated['is_member'] ?? '') === 'yes' || filter_var($validated['is_member'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // Handle Master Identity and member linking based on is_member
        if ($isMember && ! empty($validated['member_email'])) {
            $member = User::query()->where('role', User::ROLE_MEMBER)->where('email', $validated['member_email'])->first();

            if (! $member) {
                return back()->withErrors(['member_email' => 'Email member tidak ditemukan.'])->withInput();
            }

            $partner->forceFill([
                'member_user_id' => $member->id,
                'is_member' => true,
                'member_id_number' => $member->member_code,
                'member_name' => $member->name,
                'member_email' => $member->email,
                'member_code' => $member->member_code,
                'member_birth_date' => $member->birth_date?->toDateString(),
            ])->save();

            // Update user with member data
            if ($partner->user) {
                $partner->user->forceFill([
                    'name' => $member->name,
                    'nickname' => $member->nickname,
                    'email' => $member->email,
                    'approval_status' => User::APPROVAL_APPROVED,
                ])->save();
            }
        } else {
            // Bila tidak mengubah status member saat edit, pertahankan data keanggotaan yang sudah tersimpan
            // Hapus field member dari validasi jika bukan member
            unset(
                $validated['member_user_id'],
                $validated['member_email'],
                $validated['member_code'],
                $validated['member_id_number'],
                $validated['member_name'],
                $validated['member_birth_date']
            );

            // Update user - when switching to non-member, keep user data as-is or clear member-linked fields
            if ($partner->user) {
                $partner->user->forceFill([
                    'approval_status' => User::APPROVAL_APPROVED,
                ])->save();
            }
        }

        // Handle category derivation from industry
        if (empty($validated['category'])) {
            $industryInput = $validated['industry'];
            $industryArray = is_array($industryInput) ? $industryInput : ($industryInput ? explode(',', $industryInput) : []);
            $validated['category'] = PartnerCategory::fromIndustries(array_filter($industryArray));
        }

        if ($request->hasFile('logo')) {
            if ($partner->logo) {
                Storage::disk('public')->delete($partner->logo);
            }

            $validated['logo'] = ImageUploadService::uploadAndResize($request->file('logo'), 'partner-logos', 600, 600);
        }

        $partnerFields = [
            'name', 'trade_name', 'category', 'industry', 'employee_count', 'established_since',
            'pic_name', 'pic_email', 'pic_whatsapp', 'pic_phone', 'district', 'city', 'joined_at', 'expires_at',
            'description', 'address', 'phone', 'email', 'sort_number',
            'total_belanja', 'diskon1', 'diskon2', 'diskon3', 'is_member',
            'member_id_number', 'member_name', 'member_birth_date', 'member_user_id',
            'member_email', 'member_code',
        ];
        if (isset($validated['logo'])) {
            $partnerFields[] = 'logo';
        }

        $partnerData = array_intersect_key($validated, array_flip($partnerFields));
        if ($partner->is_primary_member_business) {
            unset($partnerData['expires_at']);
        }

        $partner->update($partnerData);

        if ($partner->user) {
            $userUpdate = [];
            if (array_key_exists('pic_name', $validated) && $validated['pic_name']) {
                $userUpdate['name'] = $validated['pic_name'];
            }
            if (array_key_exists('nickname', $validated)) {
                $userUpdate['nickname'] = $validated['nickname'];
            }
            if (array_key_exists('gender', $validated)) {
                $userUpdate['gender'] = $validated['gender'];
            }
            if (array_key_exists('birth_place', $validated)) {
                $userUpdate['birth_place'] = $validated['birth_place'];
            }
            if (array_key_exists('birth_date', $validated)) {
                $userUpdate['birth_date'] = $validated['birth_date'];
            }
            if (array_key_exists('marital_status', $validated)) {
                $userUpdate['marital_status'] = $validated['marital_status'];
            }
            if (array_key_exists('religion', $validated)) {
                $userUpdate['religion'] = $validated['religion'];
            }
            if (array_key_exists('place_of_worship_address', $validated)) {
                $userUpdate['place_of_worship_address'] = $validated['place_of_worship_address'];
            }
            if (array_key_exists('member_phone', $validated) && $validated['member_phone']) {
                $userUpdate['phone'] = $validated['member_phone'];
            }
            if (array_key_exists('member_address', $validated) && $validated['member_address']) {
                $userUpdate['address'] = $validated['member_address'];
            }
            if (array_key_exists('member_district', $validated) && $validated['member_district']) {
                $userUpdate['district'] = $validated['member_district'];
            }
            if (array_key_exists('member_city', $validated) && $validated['member_city']) {
                $userUpdate['city'] = $validated['member_city'];
            }
            if (array_key_exists('hobbies', $validated)) {
                $userUpdate['hobbies'] = $validated['hobbies'];
            }

            if (! empty($userUpdate)) {
                $partner->user->update($userUpdate);
            }
        }

        return redirect()
            ->route('admin.partners.index')
            ->with('success', 'Partner updated successfully.');
    }

    public function toggle(Request $request, Partner $partner): RedirectResponse
    {
        $partner->update(['is_active' => $request->boolean('is_active')]);

        return back()->with('success', $partner->is_active ? 'Partner activated.' : 'Partner deactivated.');
    }

    public function approve(Request $request, Partner $partner): RedirectResponse
    {
        $validated = $request->validate([
            // member_option: 'member' = kaitkan ke member, 'non_member' = tanpa kaitan member.
            'member_option' => ['nullable', 'in:member,non_member'],
            'member_user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('role', User::ROLE_MEMBER),
            ],
        ]);

        $data = [
            'status' => Partner::STATUS_ACTIVE,
            'is_active' => true,
            'joined_at' => $partner->joined_at ?? now(),
            'expires_at' => $partner->expires_at ?? now()->addYear(),
        ];

        $option = $validated['member_option'] ?? null;
        $linked = false;

        if (($option === 'member' || ! empty($validated['member_user_id'])) && ! empty($validated['member_user_id'])) {
            // Tolak keras: 1 partner hanya boleh terhubung ke 1 member.
            if ($partner->member_user_id !== null
                && (int) $partner->member_user_id !== (int) $validated['member_user_id']) {
                throw ValidationException::withMessages([
                    'member_user_id' => 'Partner sudah terhubung dengan Member lain.',
                ]);
            }

            $member = User::query()->findOrFail($validated['member_user_id']);

            $data['member_user_id'] = $member->id;
            $data['is_member'] = true;
            $data['member_id_number'] = $member->member_code;
            $data['member_name'] = $member->name;
            $linked = true;
        } elseif ($option === 'non_member') {
            // Admin eksplisit memilih non-member saat approval manual.
            $data['member_user_id'] = null;
            $data['is_member'] = false;
            $data['member_id_number'] = null;
        } else {
            // Default (direct approve tanpa popup): data pendaftaran sudah terverifikasi OTP saat registrasi.
            // Pertahankan link member jika sudah ada, atau tetap non-member jika tidak ada.
            if ($partner->member_user_id) {
                $linked = true;
            }
        }

        $partner->forceFill($data)->save();

        if ($partner->user) {
            $partner->user->forceFill([
                'approval_status' => User::APPROVAL_APPROVED,
                'email_verified_at' => $partner->user->email_verified_at ?? now(),
            ])->save();
        }

        $emailSent = true;
        if ($partner->user) {
            $emailSent = app(ApprovalNotifier::class)->notifyApproved($partner->user);
        }

        $message = "Pendaftaran partner {$partner->name} berhasil disetujui"
            .($linked
                ? " dan dikaitkan ke member {$partner->member_name}."
                : ($partner->member_user_id ? '.' : ' (Non Member).'));
        $message .= $partner->user
            ? ($emailSent
                ? " Email notifikasi & password awal dikirim ke {$partner->user->email}."
                : " Gagal mengirim email ke {$partner->user->email} — periksa konfigurasi SMTP.")
            : '';

        return back()->with($emailSent ? 'success' : 'error', $message);
    }

    public function reject(Partner $partner): RedirectResponse
    {
        $partner->forceFill([
            'status' => Partner::STATUS_INACTIVE,
            'is_active' => false,
        ])->save();

        if ($partner->user) {
            $partner->user->forceFill(['approval_status' => User::APPROVAL_REJECTED])->save();
        }

        return back()->with('success', "Pendaftaran partner {$partner->name} ditolak.");
    }

    public function destroy(Partner $partner): RedirectResponse
    {
        $name = $partner->name;
        $vendorUser = $partner->user;

        $partner->delete();

        if ($vendorUser && $vendorUser->role === User::ROLE_VENDOR) {
            $vendorUser->delete();
        }

        return redirect()
            ->route('admin.partners.index')
            ->with('success', "Partner {$name} deleted.");
    }
}
