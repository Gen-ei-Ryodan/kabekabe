<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ImportRowsRequest;
use App\Http\Requests\StoreMemberRequest;
use App\Http\Requests\UpdateMemberRequest;
use App\Models\MasterIdentity;
use App\Models\User;
use App\Services\ApprovalNotifier;
use App\Services\ImageUploadService;
use App\Services\Import\ImportTemplateDownloader;
use App\Services\Import\MemberImporter;
use App\Services\MembershipService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MemberController extends Controller
{
    public function __construct(
        private readonly MembershipService $memberships,
    ) {}

    public function index(Request $request): Response
    {
        $query = User::query()->where('role', User::ROLE_MEMBER)
            ->with('membership')
            ->withMax('membership as membership_expires_at', 'expires_at')
            ->withMax(['payments as last_transfer_at' => fn ($payments) => $payments->where('status', \App\Models\Payment::STATUS_APPROVED)], 'paid_at')
            ->withMax(['paymentHistories as last_history_paid_at' => fn ($history) => $history->where('entry_type', 'paid')], 'paid_at');

        $search = $request->string('search')->toString();
        $name = $request->string('name')->toString();
        $memberId = $request->string('member_id')->toString();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('member_code', 'like', "%{$search}%");
            });
        }

        if ($name !== '') {
            $query->where('name', 'like', "%{$name}%");
        }

        if ($memberId !== '') {
            $query->where('member_code', 'like', "%{$memberId}%");
        }

        $status = $request->string('status')->toString();
        $approvalStatus = $request->string('approval_status')->toString();

        if ($status === 'pending' || $approvalStatus === 'pending') {
            $query->where('approval_status', User::APPROVAL_PENDING);
        } elseif ($approvalStatus === 'approved') {
            $query->where('approval_status', User::APPROVAL_APPROVED);
        } elseif ($approvalStatus === 'rejected') {
            $query->where('approval_status', User::APPROVAL_REJECTED);
        }

        if ($status === 'active') {
            $query->where('approval_status', User::APPROVAL_APPROVED)
                ->whereHas('membership', fn ($q) => $q->where('status', 'active')->where('expires_at', '>', now()));
        } elseif ($status === 'inactive') {
            $query->where('approval_status', User::APPROVAL_APPROVED)
                ->whereDoesntHave('membership', fn ($q) => $q->where('status', 'active')->where('expires_at', '>', now()));
        }

        $validFrom = $request->string('valid_from')->toString();
        $validTo = $request->string('valid_to')->toString();
        $joinedFrom = $request->string('joined_from')->toString();
        $joinedTo = $request->string('joined_to')->toString();
        $expiring = $request->string('expiring')->toString();

        if ($expiring === 'next_month') {
            $query->where('approval_status', User::APPROVAL_APPROVED)
                ->whereHas('membership', function ($q) {
                    $q->where('status', 'active')
                        ->whereBetween('expires_at', [now(), now()->addMonth()]);
                });
        } elseif ($expiring === 'next_2_months') {
            $query->where('approval_status', User::APPROVAL_APPROVED)
                ->whereHas('membership', function ($q) {
                    $q->where('status', 'active')
                        ->whereBetween('expires_at', [now(), now()->addMonths(2)]);
                });
        }

        if ($validFrom !== '' || $validTo !== '') {
            $query->whereHas('membership', function ($q) use ($validFrom, $validTo) {
                $q->when($validFrom !== '', fn ($membership) => $membership->whereDate('expires_at', '>=', $validFrom))
                    ->when($validTo !== '', fn ($membership) => $membership->whereDate('expires_at', '<=', $validTo));
            });
        }

        $query->when($joinedFrom !== '', fn ($q) => $q->whereDate('created_at', '>=', $joinedFrom))
            ->when($joinedTo !== '', fn ($q) => $q->whereDate('created_at', '<=', $joinedTo));

        $sort = $request->string('sort')->toString();
        $direction = strtolower($request->string('direction')->toString());
        $sortable = ['name', 'member_code', 'email', 'status', 'expires_at', 'last_transfer_at', 'created_at'];
        if (! in_array($sort, $sortable, true)) {
            $sort = '';
        }
        if (! in_array($direction, ['asc', 'desc'], true)) {
            $direction = 'asc';
        }

        if ($sort === 'status') {
            $query->orderByRaw(
                "CASE WHEN users.approval_status = ? THEN 0 WHEN EXISTS (SELECT 1 FROM memberships WHERE memberships.member_id = users.id AND memberships.status = ? AND memberships.expires_at > ?) THEN 1 ELSE 2 END {$direction}",
                [User::APPROVAL_PENDING, 'active', now()],
            );
        } elseif ($sort !== '') {
            $column = $sort === 'expires_at' ? 'membership_expires_at' : $sort;
            $query->orderBy($column, $direction);
        } else {
            $query->orderByDesc('created_at');
        }

        $members = $query->orderByDesc('users.id')->paginate(12)->withQueryString();

        $members->getCollection()->transform(fn (User $m) => $this->memberPayload($m));

        $drawer = $this->drawerPayload($request);

        if ($drawer !== null) {
            $members->appends($request->except(['drawer', 'id']));
        }

        $memberBase = User::query()->where('role', User::ROLE_MEMBER);
        $pendingCount = (clone $memberBase)->where('approval_status', User::APPROVAL_PENDING)->count();
        $activeCount = (clone $memberBase)->where('approval_status', User::APPROVAL_APPROVED)
            ->whereHas('membership', fn ($q) => $q->where('status', 'active')->where('expires_at', '>', now()))
            ->count();
        $inactiveCount = (clone $memberBase)->where('approval_status', User::APPROVAL_APPROVED)
            ->whereDoesntHave('membership', fn ($q) => $q->where('status', 'active')->where('expires_at', '>', now()))
            ->count();

        return Inertia::render('Admin/Members/Index', [
            'members' => $members,
            'all_count' => (clone $memberBase)->count(),
            'pending_count' => $pendingCount,
            'active_count' => $activeCount,
            'inactive_count' => $inactiveCount,
            'filters' => [
                'search' => $search,
                'name' => $name,
                'member_id' => $memberId,
                'status' => $status,
                'approval_status' => $approvalStatus,
                'valid_from' => $validFrom,
                'valid_to' => $validTo,
                'joined_from' => $joinedFrom,
                'joined_to' => $joinedTo,
                'expiring' => $expiring,
                'sort' => $sort,
                'direction' => $direction,
            ],
            'drawer' => $drawer,
        ]);
    }

    private function drawerPayload(Request $request): ?array
    {
        $mode = $request->string('drawer')->toString();

        if (! in_array($mode, ['create', 'edit', 'show'], true)) {
            return null;
        }

        $drawer = ['mode' => $mode];

        if ($mode !== 'create') {
            $member = User::query()->where('role', User::ROLE_MEMBER)
                ->withMax(['payments as last_transfer_at' => fn ($payments) => $payments->where('status', \App\Models\Payment::STATUS_APPROVED)], 'paid_at')
                ->withMax(['paymentHistories as last_history_paid_at' => fn ($history) => $history->where('entry_type', 'paid')], 'paid_at')
                ->find($request->integer('id'));

            if ($member) {
                $member->load(
                    'membership.plan',
                    'linkedPartners:id,member_user_id,name,trade_name,status,is_active,expires_at,is_primary_member_business',
                    'linkedPartners.memberUser.membership:id,member_id,status,expires_at',
                );
                $drawer['member'] = $this->memberPayload($member);

                if ($mode === 'show') {
                    $drawer['membership'] = $member->membership;
                    $drawer['payments'] = $member->payments()->with('plan:id,name,duration_months')->latest()->limit(10)->get();
                    $drawer['payment_histories'] = $member->paymentHistories()->orderByDesc('covered_month')->get(['id', 'covered_month', 'paid_at', 'entry_type', 'notes']);
                    $drawer['transactions'] = $member->memberTransactions()->with('partner:id,name,total_belanja,diskon1,diskon2,diskon3')->latest('transacted_at')->limit(10)->get();
                }
            }
        }

        return $drawer;
    }

    public function search(Request $request)
    {
        $q = $request->string('q')->toString();

        return response()->json(
            User::query()
                ->where('role', User::ROLE_MEMBER)
                ->when($q !== '', fn ($query) => $query->where(function ($query) use ($q) {
                    $query->where('name', 'like', "%{$q}%")
                        ->orWhere('member_code', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%");
                }))
                ->orderBy('name')
                ->limit(10)
                ->get(['id', 'name', 'member_code', 'email'])
        );
    }

    public function store(StoreMemberRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        // Normalisasi companies array menjadi string company, industry, business_fields, business_address
        $companies = $validated['companies'] ?? [];
        $formattedCompanyParts = [];
        $extractedIndustries = [];
        $extractedFields = [];

        foreach ($companies as $c) {
            $cName = trim((string) ($c['company'] ?? ''));
            $cInd = trim((string) ($c['industry'] ?? ''));
            $cPos = trim((string) ($c['position'] ?? ''));
            $cAddr = trim((string) ($c['address'] ?? ''));

            if ($cName !== '' || $cInd !== '' || $cPos !== '' || $cAddr !== '') {
                $formattedCompanyParts[] = $cInd !== '' ? "{$cName} ({$cInd})" : $cName;
                $extractedFields[] = $cName;
                if ($cInd !== '') {
                    $extractedIndustries[] = $cInd;
                }
            }
        }

        $validated['company'] = ! empty($formattedCompanyParts) ? implode(', ', $formattedCompanyParts) : ($validated['company'] ?? null);
        $validated['industry'] = ! empty($extractedIndustries) ? implode(', ', $extractedIndustries) : ($validated['industry'] ?? null);
        $validated['business_fields'] = ! empty($extractedFields) ? $extractedFields : ($validated['business_fields'] ?? null);
        $validated['business_address'] = $companies[0]['address'] ?? $validated['business_address'] ?? null;

        // Handle is_partner and partner_email: connect to existing MasterIdentity
        if (($validated['is_partner'] ?? '') === 'yes' && ! empty($validated['partner_email'])) {
            $partner = Partner::where('email', $validated['partner_email'])->first()
                ?? User::where('email', $validated['partner_email'])->where('role', User::ROLE_VENDOR)->first()?->partner;
            $identity = $partner?->masterIdentity ?? MasterIdentity::forEmail($validated['partner_email'], [
                'name' => $validated['name'],
                'email' => $validated['partner_email'],
            ]);
            $masterIdentityId = $identity?->id;

            // Create user member
            $member = User::create([
                'name' => $validated['name'],
                'nickname' => $validated['nickname'] ?? null,
                'gender' => $validated['gender'] ?? null,
                'birth_date' => $validated['birth_date'] ?? null,
                'birth_place' => $validated['birth_place'] ?? null,
                'marital_status' => $validated['marital_status'] ?? null,
                'religion' => $validated['religion'] ?? null,
                'place_of_worship_address' => $validated['place_of_worship_address'] ?? null,
                'email' => $validated['email'],
                'password' => $validated['password'],
                'must_change_password' => (bool) ($validated['must_change_password'] ?? false),
                'role' => User::ROLE_MEMBER,
                'phone' => $validated['phone'] ?? null,
                'whatsapp' => $validated['whatsapp'] ?? $validated['phone'] ?? null,
                'instagram' => $validated['instagram'] ?? null,
                'broadcast_contact' => $validated['broadcast_contact'] ?? null,
                'address' => $validated['address'] ?? null,
                'district' => $validated['district'] ?? null,
                'city' => $validated['city'] ?? null,
                'company' => $validated['company'] ?? null,
                'industry' => $validated['industry'] ?? null,
                'business_fields' => $validated['business_fields'] ?? null,
                'business_address' => $validated['business_address'] ?? null,
                'business_district' => $validated['business_district'] ?? null,
                'business_city' => $validated['business_city'] ?? null,
                'hobbies' => $validated['hobbies'] ?? null,
                'is_pengurus' => ($validated['jabatan'] ?? 'anggota') === 'pengurus',
                'jabatan' => $validated['jabatan'],
                'approval_status' => User::APPROVAL_APPROVED,
                'master_identity_id' => $masterIdentityId,
            ]);
        } else {
            // Normal Member: create MasterIdentity from biodata
            $identity = MasterIdentity::forEmail($validated['email'], [
                'name' => $validated['name'],
                'phone' => $validated['phone'] ?? null,
                'birth_date' => $validated['birth_date'] ?? null,
                'birth_place' => $validated['birth_place'] ?? null,
                'gender' => $validated['gender'] ?? null,
                'religion' => $validated['religion'] ?? null,
                'marital_status' => $validated['marital_status'] ?? null,
                'address' => $validated['address'] ?? null,
                'city' => $validated['city'] ?? null,
                'district' => $validated['district'] ?? null,
                'hobbies' => $validated['hobbies'] ?? null,
            ]);
            $masterIdentityId = $identity?->id;

            // Create user member
            $member = User::create([
                'name' => $validated['name'],
                'nickname' => $validated['nickname'] ?? null,
                'gender' => $validated['gender'] ?? null,
                'birth_date' => $validated['birth_date'] ?? null,
                'birth_place' => $validated['birth_place'] ?? null,
                'marital_status' => $validated['marital_status'] ?? null,
                'religion' => $validated['religion'] ?? null,
                'place_of_worship_address' => $validated['place_of_worship_address'] ?? null,
                'email' => $validated['email'],
                'password' => $validated['password'],
                'must_change_password' => (bool) ($validated['must_change_password'] ?? false),
                'role' => User::ROLE_MEMBER,
                'phone' => $validated['phone'] ?? null,
                'whatsapp' => $validated['whatsapp'] ?? $validated['phone'] ?? null,
                'instagram' => $validated['instagram'] ?? null,
                'broadcast_contact' => $validated['broadcast_contact'] ?? null,
                'address' => $validated['address'] ?? null,
                'district' => $validated['district'] ?? null,
                'city' => $validated['city'] ?? null,
                'company' => $validated['company'] ?? null,
                'industry' => $validated['industry'] ?? null,
                'business_fields' => $validated['business_fields'] ?? null,
                'business_address' => $validated['business_address'] ?? null,
                'business_district' => $validated['business_district'] ?? null,
                'business_city' => $validated['business_city'] ?? null,
                'hobbies' => $validated['hobbies'] ?? null,
                'is_pengurus' => ($validated['jabatan'] ?? 'anggota') === 'pengurus',
                'jabatan' => $validated['jabatan'],
                'approval_status' => User::APPROVAL_APPROVED,
                'master_identity_id' => $masterIdentityId,
            ]);
        }

        // Apply membership range
        if ($this->hasMembershipRange($validated)) {
            $this->applyMembershipRange($member, $validated);
        } elseif (! empty($validated['valid_until'])) {
            $this->memberships->activateUntil($member, $validated['valid_until']);
        } else {
            $this->memberships->activate($member, 12);
        }

        return redirect()
            ->route('admin.members.index')
            ->with('success', "Member {$member->name} created successfully.");
    }

    private function hasMembershipRange(array $input): bool
    {
        return ! empty($input['membership_status'])
            || ! empty($input['membership_started_at'])
            || ! empty($input['membership_expires_at']);
    }

    /**
     * Simpan status keanggotaan + rentang tanggal masa aktif dari form admin
     * (create/edit member maupun form membership di halaman detail).
     */
    private function applyMembershipRange(User $member, array $input): void
    {
        $status = $input['membership_status'] ?? null;
        $started = $input['membership_started_at'] ?? null;
        $expires = $input['membership_expires_at'] ?? null;

        if (empty($status) && empty($started) && empty($expires)) {
            return;
        }

        $membership = $this->memberships->ensureMembership($member);

        $membership->forceFill([
            'status' => $status ?: $membership->status,
            'started_at' => $started ?: $membership->started_at,
            'expires_at' => $expires ?: $membership->expires_at,
        ])->save();

        $member->setRelation('membership', $membership->fresh());
    }

    public function show(User $member): Response
    {
        abort_unless($member->isMember(), 404);

        $member->setAttribute('last_transfer_at', $member->payments()->where('status', \App\Models\Payment::STATUS_APPROVED)->max('paid_at'));
        $member->setAttribute('last_history_paid_at', $member->paymentHistories()->where('entry_type', 'paid')->max('paid_at'));

        $member->load('membership.plan', 'linkedPartners:id,member_user_id,name,trade_name,status,is_active,expires_at,is_primary_member_business', 'linkedPartners.memberUser.membership:id,member_id,status,expires_at');

        return Inertia::render('Admin/Members/Show', [
            'member' => $this->memberPayload($member),
            'membership' => $member->membership,
            'payments' => $member->payments()->with('plan:id,name,duration_months')->latest()->limit(10)->get(),
            'payment_histories' => $member->paymentHistories()->orderByDesc('covered_month')->get(['id', 'covered_month', 'paid_at', 'entry_type', 'notes']),
            'transactions' => $member->memberTransactions()->with('partner:id,name,total_belanja,diskon1,diskon2,diskon3')->latest('transacted_at')->limit(10)->get(),
        ]);
    }

    public function importTemplate(ImportTemplateDownloader $templates): StreamedResponse
    {
        return $templates->download(
            'members-import-template.xlsx',
            [
                'Timestamp/Bergabung Sejak', 'Email Address', 'Nama Lengkap', 'Nama Panggilan',
                'Jenis Kelamin', 'Tanggal Lahir', 'Kota Lahiran', 'Jabatan', 'Status Pernikahan',
                'Alamat Tempat Ibadah', 'Agama', 'No WhatsApp', 'Alamat Tempat Tinggal',
                "Kecamatan/Kota/Kab\nTempat Tinggal", 'Nama Usaha/Tempat Kerja', 'Jabatan/Posisi',
                'Bidang Usaha', 'Hobi / Kesukaan', 'Aktif Sejak', 'Aktif Sampai',
            ],
            array_fill(0, 20, ''),
        );
    }

    public function import(ImportRowsRequest $request, MemberImporter $importer): RedirectResponse
    {
        $result = $importer->import($request->file('file')->getRealPath());

        if ($result['imported'] === 0) {
            $error = $result['errors'][0] ?? 'Tidak ada baris data untuk diimpor.';

            return back()->with('error', 'Impor gagal. '.$error);
        }

        $message = "{$result['imported']} member berhasil diimpor.";

        if ($result['failed'] > 0) {
            $message .= " {$result['failed']} baris dilewati. Kesalahan pertama: ".($result['errors'][0] ?? 'Data tidak valid.');
        }

        return back()->with('success', $message);
    }

    public function update(UpdateMemberRequest $request, User $member): RedirectResponse
    {
        $validated = $request->validated();

        // Normalisasi companies array menjadi string company, industry, business_fields, business_address
        if (isset($validated['companies']) && is_array($validated['companies'])) {
            $companies = $validated['companies'];
            $formattedCompanyParts = [];
            $extractedIndustries = [];
            $extractedFields = [];

            foreach ($companies as $c) {
                $cName = trim((string) ($c['company'] ?? ''));
                $cInd = trim((string) ($c['industry'] ?? ''));
                $cPos = trim((string) ($c['position'] ?? ''));
                $cAddr = trim((string) ($c['address'] ?? ''));

                if ($cName !== '' || $cInd !== '' || $cPos !== '' || $cAddr !== '') {
                    $formattedCompanyParts[] = $cInd !== '' ? "{$cName} ({$cInd})" : $cName;
                    $extractedFields[] = $cName;
                    if ($cInd !== '') {
                        $extractedIndustries[] = $cInd;
                    }
                }
            }

            $validated['company'] = ! empty($formattedCompanyParts) ? implode(', ', $formattedCompanyParts) : ($validated['company'] ?? null);
            $validated['industry'] = ! empty($extractedIndustries) ? implode(', ', $extractedIndustries) : ($validated['industry'] ?? null);
            $validated['business_fields'] = ! empty($extractedFields) ? $extractedFields : ($validated['business_fields'] ?? null);
            $validated['business_address'] = $companies[0]['address'] ?? $validated['business_address'] ?? null;
        }

        // Handle is_partner update
        if (isset($validated['is_partner'])) {
            if ($validated['is_partner'] === 'yes' && $validated['partner_email']) {
                $identity = MasterIdentity::forEmail($validated['partner_email'], [
                    'name' => $validated['name'],
                    'email' => $validated['partner_email'],
                ]);
                $member->forceFill(['master_identity_id' => $identity?->id])->save();
            } elseif ($validated['is_partner'] === 'no') {
                // If switching from partner to member, create new MasterIdentity
                $identity = MasterIdentity::forEmail($validated['email'], [
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'phone' => $validated['phone'] ?? null,
                    'birth_date' => $validated['birth_date'] ?? null,
                    'birth_place' => $validated['birth_place'] ?? null,
                    'gender' => $validated['gender'] ?? null,
                    'religion' => $validated['religion'] ?? null,
                    'marital_status' => $validated['marital_status'] ?? null,
                    'address' => $validated['address'] ?? null,
                    'city' => $validated['city'] ?? null,
                    'district' => $validated['district'] ?? null,
                    'hobbies' => $validated['hobbies'] ?? null,
                ]);
                $member->forceFill(['master_identity_id' => $identity?->id])->save();
            }
        }

        $updateData = [
            'name' => $validated['name'],
            'nickname' => $validated['nickname'] ?? null,
            'gender' => $validated['gender'] ?? null,
            'birth_date' => $validated['birth_date'] ?? null,
            'birth_place' => $validated['birth_place'] ?? null,
            'marital_status' => $validated['marital_status'] ?? null,
            'religion' => $validated['religion'] ?? null,
            'place_of_worship_address' => $validated['place_of_worship_address'] ?? null,
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'whatsapp' => $validated['whatsapp'] ?? null,
            'instagram' => $validated['instagram'] ?? null,
            'broadcast_contact' => $validated['broadcast_contact'] ?? null,
            'address' => $validated['address'] ?? null,
            'district' => $validated['district'] ?? null,
            'city' => $validated['city'] ?? null,
            'company' => $validated['company'] ?? null,
            'industry' => $validated['industry'] ?? null,
            'business_fields' => $validated['business_fields'] ?? null,
            'business_address' => $validated['business_address'] ?? null,
            'business_district' => $validated['business_district'] ?? null,
            'business_city' => $validated['business_city'] ?? null,
            'hobbies' => $validated['hobbies'] ?? null,
            'is_pengurus' => ($validated['jabatan'] ?? 'anggota') === 'pengurus',
            'jabatan' => $validated['jabatan'],
        ];

        if (! empty($validated['password'])) {
            $updateData['password'] = $validated['password'];
            $updateData['must_change_password'] = false;
        }

        $member->update($updateData);

        if ($request->boolean('remove_avatar') && $member->avatar) {
            Storage::disk('public')->delete($member->avatar);
            $member->update(['avatar' => null]);
        } elseif ($request->hasFile('avatar')) {
            if ($member->avatar) {
                Storage::disk('public')->delete($member->avatar);
            }
            $path = ImageUploadService::uploadAndResize($request->file('avatar'), 'avatars', 400, 400);
            $member->update(['avatar' => $path]);
        }

        $this->applyMembershipRange($member, $validated);

        return redirect()
            ->route('admin.members.index')
            ->with('success', 'Member updated successfully.');
    }

    /**
     * Aktivasi/status membership diatur manual oleh admin
     * (status aktif/tidak aktif + tanggal aktif + aktif sampai).
     */
    public function updateMembership(Request $request, User $member): RedirectResponse
    {
        abort_unless($member->isMember(), 404);

        $validated = $request->validate([
            'status' => ['required', 'in:active,inactive'],
            'started_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after_or_equal:started_at'],
        ]);

        $this->applyMembershipRange($member, [
            'membership_status' => $validated['status'],
            'membership_started_at' => $validated['started_at'],
            'membership_expires_at' => $validated['expires_at'],
        ]);

        return back()->with('success', "Membership {$member->name} diperbarui ({$validated['status']}).");
    }

    public function toggleStatus(Request $request, User $member): RedirectResponse
    {
        abort_unless($member->isMember(), 404);

        $action = $request->string('action')->toString();

        if ($action === 'deactivate') {
            $this->memberships->deactivate($member);
            $message = "Member's membership deactivated.";
        } else {
            $this->memberships->activate($member, (int) $request->integer('months', 12));
            $message = "Member's membership activated.";
        }

        return back()->with('success', $message);
    }

    public function destroy(User $member): RedirectResponse
    {
        abort_unless($member->isMember(), 404);

        $name = $member->name;

        $member->delete();

        return redirect()
            ->route('admin.members.index')
            ->with('success', "Member {$name} deleted.");
    }

    public function approve(User $member): RedirectResponse
    {
        abort_unless($member->isMember(), 404);

        $member->forceFill([
            'approval_status' => User::APPROVAL_APPROVED,
        ])->save();

        $this->memberships->ensureMembership($member);

        $emailSent = app(ApprovalNotifier::class)->notifyApproved($member);

        $message = "Pendaftaran member {$member->name} berhasil disetujui.";
        $message .= $emailSent
            ? " Email notifikasi & password awal dikirim ke {$member->email}."
            : " Gagal mengirim email ke {$member->email} — periksa konfigurasi SMTP.";

        return back()->with($emailSent ? 'success' : 'error', $message);
    }

    public function reject(User $member): RedirectResponse
    {
        abort_unless($member->isMember(), 404);

        $member->forceFill([
            'approval_status' => User::APPROVAL_REJECTED,
        ])->save();

        return back()->with('success', "Pendaftaran member {$member->name} ditolak.");
    }

    private function memberPayload(User $m): array
    {
        return [
            'id' => $m->id,
            'name' => $m->name,
            'nickname' => $m->nickname,
            'gender' => $m->gender,
            'birth_date' => $m->birth_date?->toDateString(),
            'birth_place' => $m->birth_place,
            'hobbies' => $m->hobbies,
            'is_pengurus' => (bool) $m->is_pengurus,
            'jabatan' => $m->jabatan ?? 'anggota',
            'linked_partners' => $m->relationLoaded('linkedPartners')
                ? $m->linkedPartners->map(fn ($partner) => [
                    'id' => $partner->id,
                    'name' => $partner->trade_name ?: $partner->name,
                    'is_active' => $partner->isActive(),
                    'expires_at' => $partner->expires_at?->toDateString(),
                    'is_primary_member_business' => (bool) $partner->is_primary_member_business,
                ])->values()
                : [],
            'marital_status' => $m->marital_status,
            'religion' => $m->religion,
            'place_of_worship_address' => $m->place_of_worship_address,
            'email' => $m->email,
            'member_code' => $m->member_code,
            'phone' => $m->phone,
            'whatsapp' => $m->whatsapp,
            'instagram' => $m->instagram,
            'broadcast_contact' => $m->broadcast_contact,
            'address' => $m->address,
            'district' => $m->district,
            'city' => $m->city,
            'company' => $m->company,
            'businesses' => $m->businesses ?? [],
            'industry' => $m->industry,
            'business_fields' => $m->business_fields,
            'business_address' => $m->business_address,
            'business_district' => $m->business_district,
            'business_city' => $m->business_city,
            'avatar_url' => $m->avatarUrl(),
            'membership_started_at' => $m->membership?->started_at?->toDateString(),
            'membership_expires_at' => $m->membership?->expires_at?->toDateString(),
            'created_at' => $m->created_at?->translatedFormat('d M Y'),
            'last_transfer_at' => $this->lastTransferAt($m),
            'approval_status' => $m->approval_status ?? 'approved',
            'membership_status' => $m->hasActiveMembership() ? 'active' : 'inactive',
            'expires_at' => $m->membership?->expires_at?->translatedFormat('d M Y'),
        ];
    }

    private function lastTransferAt(User $member): ?string
    {
        $dates = array_filter([
            $member->getAttribute('last_transfer_at'),
            $member->getAttribute('last_history_paid_at'),
        ]);
        $paidAt = $dates ? max($dates) : null;

        return $paidAt ? \Illuminate\Support\Carbon::parse($paidAt)->translatedFormat('d M Y') : null;
    }
}
