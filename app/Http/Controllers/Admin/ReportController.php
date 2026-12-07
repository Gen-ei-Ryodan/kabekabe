<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\Partner;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    private const INDONESIAN_MONTHS = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    public function __invoke(Request $request): Response
    {
        $from = $request->string('from')->toString() ?: now()->startOfMonth()->toDateString();
        $to = $request->string('to')->toString() ?: now()->toDateString();
        $birthdayFrom = $request->string('birthday_from')->toString();
        $birthdayTo = $request->string('birthday_to')->toString();
        $birthdayMonth = $request->string('birthday_month')->toString();

        $summary = Transaction::query()
            ->whereDate('transacted_at', '>=', $from)
            ->whereDate('transacted_at', '<=', $to)
            ->selectRaw('COALESCE(SUM(total_amount),0) as total_amount')
            ->selectRaw('COALESCE(SUM(discount_amount),0) as discount_amount')
            ->selectRaw('COALESCE(SUM(net_amount),0) as net_amount')
            ->selectRaw('COUNT(*) as total_transactions')
            ->first();

        $months = $this->monthsBetween($from, $to);

        $byPartner = $this->transactionsByVendor($from, $to);
        $byMember = $this->transactionsByMember($from, $to);
        $memberStats = $this->memberStatistics($months, $from, $to);
        $partnerStats = $this->partnerStatistics($from, $to);
        $birthdays = $this->birthdays($birthdayFrom, $birthdayTo, $birthdayMonth);

        $transactions = Transaction::query()
            ->with(['partner:id,name', 'member:id,name,member_code'])
            ->whereDate('transacted_at', '>=', $from)
            ->whereDate('transacted_at', '<=', $to)
            ->orderByDesc('transacted_at')
            ->get();

        return Inertia::render('Admin/Reports/Index', [
            'summary' => $summary,
            'by_partner' => $byPartner,
            'by_member' => $byMember,
            'transactions' => $transactions,
            'member_stats' => $memberStats,
            'partner_stats' => $partnerStats,
            'birthdays' => $birthdays,
            'filters' => [
                'from' => $from,
                'to' => $to,
                'birthday_from' => $birthdayFrom,
                'birthday_to' => $birthdayTo,
                'birthday_month' => $birthdayMonth,
            ],
        ]);
    }

    private function monthsBetween(string $from, string $to): array
    {
        $start = Carbon::parse($from)->startOfMonth();
        $end = Carbon::parse($to)->startOfMonth();
        $months = [];

        while ($start->lessThanOrEqualTo($end)) {
            $months[] = $start->format('Y-m');
            $start->addMonth();
        }

        return $months;
    }

    private function monthLabel(string $month): string
    {
        $carbon = Carbon::createFromFormat('Y-m', $month);

        return self::INDONESIAN_MONTHS[(int) $carbon->format('n')].' '.$carbon->format('Y');
    }

    private function transactionsByVendor(string $from, string $to): array
    {
        $rows = DB::table('transactions')
            ->join('partners', 'transactions.partner_id', '=', 'partners.id')
            ->whereDate('transactions.transacted_at', '>=', $from)
            ->whereDate('transactions.transacted_at', '<=', $to)
            ->selectRaw($this->monthExpr('transactions.transacted_at').' as month')
            ->selectRaw('partners.name as partner')
            ->selectRaw('COUNT(*) as total_transactions')
            ->selectRaw('COALESCE(SUM(transactions.discount_amount),0) as net_discount')
            ->selectRaw('COALESCE(SUM(transactions.net_amount),0) as net_sales')
            ->groupBy('month', 'partners.name')
            ->orderBy('month')
            ->orderByDesc('total_transactions')
            ->orderByDesc('net_discount')
            ->get();

        return $this->groupByMonth($rows, fn ($row) => [
            'partner' => $row->partner,
            'total_transactions' => (int) $row->total_transactions,
            'net_discount' => (int) $row->net_discount,
            'net_sales' => (int) $row->net_sales,
        ]);
    }

    private function transactionsByMember(string $from, string $to): array
    {
        $rows = DB::table('transactions')
            ->join('users', 'transactions.member_id', '=', 'users.id')
            ->whereDate('transactions.transacted_at', '>=', $from)
            ->whereDate('transactions.transacted_at', '<=', $to)
            ->selectRaw($this->monthExpr('transactions.transacted_at').' as month')
            ->selectRaw('users.name as member')
            ->selectRaw('users.member_code as member_code')
            ->selectRaw('COUNT(*) as total_transactions')
            ->selectRaw('COALESCE(SUM(transactions.discount_amount),0) as total_discount')
            ->selectRaw('COALESCE(SUM(transactions.net_amount),0) as net_sales')
            ->groupBy('month', 'users.name', 'users.member_code')
            ->orderBy('month')
            ->orderByDesc('total_transactions')
            ->orderByDesc('net_sales')
            ->get();

        return $this->groupByMonth($rows, fn ($row) => [
            'member' => $row->member,
            'member_code' => $row->member_code,
            'total_transactions' => (int) $row->total_transactions,
            'total_discount' => (int) $row->total_discount,
            'net_sales' => (int) $row->net_sales,
        ]);
    }

    private function groupByMonth($rows, callable $mapper): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $month = $row->month;
            if (! isset($grouped[$month])) {
                $grouped[$month] = [
                    'month' => $month,
                    'label' => $this->monthLabel($month),
                    'rows' => [],
                ];
            }
            $grouped[$month]['rows'][] = $mapper($row);
        }

        return array_values($grouped);
    }

    private function memberStatistics(array $months, string $from, string $to): array
    {
        $monthLabels = array_map(fn ($m) => $this->monthLabel($m), $months);

        $registered = $this->countsPerMonth(
            User::query()->where('role', User::ROLE_MEMBER)
                ->whereDate('created_at', '>=', $from)
                ->whereDate('created_at', '<=', $to),
            'created_at',
            $months
        );

        $activeToInactive = $this->membershipChangeCounts($months, 'active', 'inactive', $from, $to);
        $inactiveToActive = $this->membershipChangeCounts($months, 'inactive', 'active', $from, $to);
        $memberTotals = $this->memberTotalsPerMonth($months, $to);

        $religions = $this->demographicCountsPerMonth('religion', [
            'katolik', 'kristen', 'buddha', 'hindu', 'islam', 'konghucu', 'lainnya',
        ], $months, $to);

        $genders = $this->demographicCountsPerMonth('gender', ['male', 'female'], $months, $to);

        $ageBuckets = $this->ageBucketCountsPerMonth($months, $to);

        $attendance = $this->attendanceCountsPerMonth($months, $from, $to);
        $totalMembers = User::query()->where('role', User::ROLE_MEMBER)->count();
        $activeMembers = User::query()
            ->where('role', User::ROLE_MEMBER)
            ->whereHas('membership', fn ($membership) => $membership
                ->where('status', 'active')
                ->where('expires_at', '>', now()))
            ->count();
        $profileBreakdown = $this->memberProfileBreakdown();

        return [
            'months' => $months,
            'month_labels' => $monthLabels,
            'total_members' => $totalMembers,
            'active_members_current' => $activeMembers,
            'inactive_members_current' => $totalMembers - $activeMembers,
            'profile_breakdown' => $profileBreakdown,
            'rows' => [
                ['key' => 'total_members', 'label' => 'Total Member s/d Akhir Bulan', 'values' => $memberTotals],
                ['key' => 'registered', 'label' => 'Member Baru Terdaftar', 'values' => $registered],
                ['key' => 'active_to_inactive', 'label' => 'Aktif → Non Aktif', 'values' => $activeToInactive],
                ['key' => 'inactive_to_active', 'label' => 'Non Aktif → Aktif', 'values' => $inactiveToActive],
                ['key' => 'religion_katolik', 'label' => 'Agama - Katolik', 'values' => $religions['katolik']],
                ['key' => 'religion_kristen', 'label' => 'Agama - Kristen', 'values' => $religions['kristen']],
                ['key' => 'religion_buddha', 'label' => 'Agama - Buddha', 'values' => $religions['buddha']],
                ['key' => 'religion_hindu', 'label' => 'Agama - Hindu', 'values' => $religions['hindu']],
                ['key' => 'religion_islam', 'label' => 'Agama - Islam', 'values' => $religions['islam']],
                ['key' => 'religion_konghucu', 'label' => 'Agama - Konghucu', 'values' => $religions['konghucu']],
                ['key' => 'religion_lainnya', 'label' => 'Agama - Lainnya', 'values' => $religions['lainnya']],
                ['key' => 'male', 'label' => 'Pria', 'values' => $genders['male']],
                ['key' => 'female', 'label' => 'Wanita', 'values' => $genders['female']],
                ['key' => 'age_under_21', 'label' => 'Umur - Di bawah 21', 'values' => $ageBuckets['<21']],
                ['key' => 'age_21_30', 'label' => 'Umur - 21–30', 'values' => $ageBuckets['21-30']],
                ['key' => 'age_30_40', 'label' => 'Umur - 30–40', 'values' => $ageBuckets['30-40']],
                ['key' => 'age_40_50', 'label' => 'Umur - 40–50', 'values' => $ageBuckets['40-50']],
                ['key' => 'age_over_50', 'label' => 'Umur - Di atas 50', 'values' => $ageBuckets['>50']],
                ['key' => 'attendance', 'label' => 'Jumlah Kehadiran Acara', 'values' => $attendance],
            ],
        ];
    }

    private function memberProfileBreakdown(): array
    {
        $members = User::query()->where('role', User::ROLE_MEMBER)
            ->with('membership:id,member_id,status,expires_at')
            ->get(['id', 'gender', 'birth_date', 'marital_status', 'religion', 'city', 'industry', 'hobbies', 'jabatan']);
        $dimensions = [
            'Jenis kelamin' => fn (User $member) => [$member->gender ?: 'Belum diisi'],
            'Usia' => fn (User $member) => [$member->birth_date ? match (true) {
                $member->birth_date->age < 21 => '<21',
                $member->birth_date->age <= 30 => '21–30',
                $member->birth_date->age <= 40 => '31–40',
                $member->birth_date->age <= 50 => '41–50',
                default => '>50',
            } : 'Belum diisi'],
            'Status pernikahan' => fn (User $member) => [$member->marital_status ?: 'Belum diisi'],
            'Agama' => fn (User $member) => [$member->religion ?: 'Belum diisi'],
            'Tempat tinggal' => fn (User $member) => [$member->city ?: 'Belum diisi'],
            'Bidang usaha' => fn (User $member) => $member->industry ? array_map('trim', explode(',', $member->industry)) : ['Belum diisi'],
            'Hobi' => fn (User $member) => is_array($member->hobbies) && $member->hobbies ? $member->hobbies : ['Belum diisi'],
        ];
        $result = [];

        foreach ($dimensions as $label => $valuesFor) {
            $counts = [];
            foreach ($members as $member) {
                foreach (array_unique($valuesFor($member)) as $value) {
                    $key = trim((string) $value) ?: 'Belum diisi';
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            }
            arsort($counts);
            $result[$label] = $counts;
        }

        $positions = ['pembina' => ['aktif' => 0, 'tidak_aktif' => 0], 'ketua' => ['aktif' => 0, 'tidak_aktif' => 0], 'wakil_ketua' => ['aktif' => 0, 'tidak_aktif' => 0], 'pengurus' => ['aktif' => 0, 'tidak_aktif' => 0], 'penasehat' => ['aktif' => 0, 'tidak_aktif' => 0], 'anggota' => ['aktif' => 0, 'tidak_aktif' => 0]];
        foreach ($members as $member) {
            $position = $member->jabatan ?: ($member->is_pengurus ? 'pengurus' : 'anggota');
            $position = array_key_exists($position, $positions) ? $position : 'anggota';
            $isActive = $member->membership?->isActive() ?? false;
            $positions[$position][$isActive ? 'aktif' : 'tidak_aktif']++;
        }

        return ['demographics' => $result, 'positions' => $positions];
    }

    private function partnerStatistics(string $from, string $to): array
    {
        $total = Partner::query()->count();
        $active = Partner::query()->active()->count();
        $linked = Partner::query()->whereNotNull('member_user_id')->count();
        $rankings = DB::table('transactions')->join('partners', 'transactions.partner_id', '=', 'partners.id')
            ->whereDate('transactions.transacted_at', '>=', $from)
            ->whereDate('transactions.transacted_at', '<=', $to)
            ->select('partners.id', 'partners.name')
            ->selectRaw('COUNT(*) as transaction_count, COALESCE(SUM(transactions.total_amount),0) as nominal_total')
            ->groupBy('partners.id', 'partners.name')->get();

        return [
            'total' => $total,
            'active' => $active,
            'inactive' => $total - $active,
            'linked' => $linked,
            'unlinked' => $total - $linked,
            'top_by_transactions' => $rankings->sortByDesc('transaction_count')->take(10)->values()->map(fn ($row) => ['name' => $row->name, 'value' => (int) $row->transaction_count])->all(),
            'top_by_nominal' => $rankings->sortByDesc('nominal_total')->take(10)->values()->map(fn ($row) => ['name' => $row->name, 'value' => (int) $row->nominal_total])->all(),
        ];
    }

    private function countsPerMonth($query, string $dateColumn, array $months): array
    {
        $counts = $query
            ->selectRaw($this->monthExpr($dateColumn).' as month, COUNT(*) as total')
            ->groupBy('month')
            ->pluck('total', 'month')
            ->toArray();

        return array_map(fn ($month) => (int) ($counts[$month] ?? 0), $months);
    }

    /** Count only recorded status transitions, never unrelated membership edits. */
    private function membershipChangeCounts(array $months, string $fromStatus, string $toStatus, string $from, string $to): array
    {
        $counts = DB::table('membership_status_changes')
            ->join('users', 'membership_status_changes.member_id', '=', 'users.id')
            ->where('users.role', User::ROLE_MEMBER)
            ->where('membership_status_changes.from_status', $fromStatus)
            ->where('membership_status_changes.to_status', $toStatus)
            ->whereDate('membership_status_changes.changed_at', '>=', $from)
            ->whereDate('membership_status_changes.changed_at', '<=', $to)
            ->selectRaw($this->monthExpr('membership_status_changes.changed_at').' as month, COUNT(*) as total')
            ->groupBy('month')
            ->pluck('total', 'month')
            ->toArray();

        return array_map(fn ($month) => (int) ($counts[$month] ?? 0), $months);
    }

    private function memberTotalsPerMonth(array $months, string $to): array
    {
        $counts = User::query()
            ->where('role', User::ROLE_MEMBER)
            ->whereDate('created_at', '<=', $to)
            ->selectRaw($this->monthExpr('created_at').' as month, COUNT(*) as total')
            ->groupBy('month')
            ->pluck('total', 'month')
            ->toArray();

        return $this->cumulativeMonthlyValues($months, $counts);
    }

    private function demographicCountsPerMonth(string $column, array $keys, array $months, string $to): array
    {
        $result = [];

        foreach ($keys as $key) {
            $variants = match ([$column, $key]) {
                ['gender', 'male'] => ['male', 'pria', 'laki-laki'],
                ['gender', 'female'] => ['female', 'wanita', 'perempuan'],
                default => [strtolower($key)],
            };

            $counts = User::query()
                ->where('role', User::ROLE_MEMBER)
                ->whereIn(DB::raw('LOWER(TRIM('.$column.'))'), $variants)
                ->whereDate('created_at', '<=', $to)
                ->selectRaw($this->monthExpr('created_at').' as month, COUNT(*) as total')
                ->groupBy('month')
                ->pluck('total', 'month')
                ->toArray();

            $result[$key] = $this->cumulativeMonthlyValues($months, $counts);
        }

        return $result;
    }

    private function cumulativeMonthlyValues(array $months, array $counts): array
    {
        ksort($counts);
        $countedMonths = array_keys($counts);
        $values = [];
        $total = 0;
        $index = 0;

        foreach ($months as $month) {
            while (isset($countedMonths[$index]) && $countedMonths[$index] <= $month) {
                $total += (int) $counts[$countedMonths[$index]];
                $index++;
            }

            $values[] = $total;
        }

        return $values;
    }

    private function ageBucketCountsPerMonth(array $months, string $to): array
    {
        $buckets = ['<21' => [], '21-30' => [], '30-40' => [], '40-50' => [], '>50' => []];
        $counts = [];

        foreach ($months as $month) {
            $endOfMonth = Carbon::createFromFormat('Y-m', $month)->endOfMonth();
            $periodEnd = Carbon::parse($to)->endOfDay();
            if ($endOfMonth->greaterThan($periodEnd)) {
                $endOfMonth = $periodEnd;
            }

            $members = User::query()
                ->where('role', User::ROLE_MEMBER)
                ->whereNotNull('birth_date')
                ->whereDate('created_at', '<=', $endOfMonth)
                ->whereDate('birth_date', '<=', $endOfMonth)
                ->get(['birth_date']);

            $monthBuckets = ['<21' => 0, '21-30' => 0, '30-40' => 0, '40-50' => 0, '>50' => 0];

            foreach ($members as $member) {
                $age = Carbon::parse($member->birth_date)->diffInYears($endOfMonth);

                if ($age < 21) {
                    $bucket = '<21';
                } elseif ($age <= 30) {
                    $bucket = '21-30';
                } elseif ($age <= 40) {
                    $bucket = '30-40';
                } elseif ($age <= 50) {
                    $bucket = '40-50';
                } else {
                    $bucket = '>50';
                }

                $monthBuckets[$bucket]++;
            }

            foreach ($monthBuckets as $bucket => $count) {
                $counts[$bucket][] = $count;
            }
        }

        return $counts;
    }

    private function attendanceCountsPerMonth(array $months, string $from, string $to): array
    {
        $counts = DB::table('event_attendances')
            ->join('users', 'event_attendances.member_id', '=', 'users.id')
            ->where('users.role', User::ROLE_MEMBER)
            ->whereDate('event_attendances.scanned_at', '>=', $from)
            ->whereDate('event_attendances.scanned_at', '<=', $to)
            ->selectRaw($this->monthExpr('event_attendances.scanned_at').' as month, COUNT(*) as total')
            ->groupBy('month')
            ->pluck('total', 'month')
            ->toArray();

        return array_map(fn ($month) => (int) ($counts[$month] ?? 0), $months);
    }

    private function birthdays(?string $birthdayFrom = null, ?string $birthdayTo = null, ?string $birthdayMonth = null): array
    {
        $monthExpr = $this->datePartExpr('birth_date', 'month');
        $dayExpr = $this->datePartExpr('birth_date', 'day');

        $query = User::query()
            ->where('role', User::ROLE_MEMBER)
            ->whereNotNull('birth_date');

        if ($birthdayMonth) {
            $query->whereRaw("{$monthExpr} = ?", [(int) $birthdayMonth]);
        }

        if ($birthdayFrom) {
            $query->whereDate('birth_date', '>=', $birthdayFrom);
        }

        if ($birthdayTo) {
            $query->whereDate('birth_date', '<=', $birthdayTo);
        }

        $members = $query->orderByRaw($monthExpr)
            ->orderByRaw($dayExpr)
            ->get(['id', 'name', 'member_code', 'birth_date']);

        $grouped = $members->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'member_code' => $u->member_code,
            'birth_date' => $u->birth_date?->toDateString(),
            'age' => $u->birth_date ? Carbon::parse($u->birth_date)->age : null,
            'month' => $u->birth_date ? (int) $u->birth_date->format('n') : null,
            'day' => $u->birth_date ? (int) $u->birth_date->format('j') : null,
        ])->groupBy('month')->sortKeys();

        return $grouped->map(fn ($group, $month) => [
            'month' => (int) $month,
            'month_label' => self::INDONESIAN_MONTHS[(int) $month] ?? 'Bulan '.$month,
            'members' => $group->sortBy('day')->values(),
        ])->values()->toArray();
    }

    public function export(Request $request): StreamedResponse
    {
        $type = $request->string('type')->toString() ?: 'transaction';
        $from = $request->string('from')->toString() ?: now()->startOfMonth()->toDateString();
        $to = $request->string('to')->toString() ?: now()->toDateString();

        if ($type === 'birthday') {
            return $this->exportBirthdays($request);
        }

        if ($type === 'member_stats') {
            return $this->exportMemberStats($from, $to);
        }

        if ($type === 'partner_stats') {
            return $this->exportPartnerStats($from, $to);
        }

        return $this->exportTransactions($from, $to);
    }

    private function exportTransactions(string $from, string $to): StreamedResponse
    {
        $transactions = Transaction::query()
            ->with(['partner:id,name', 'member:id,name,member_code'])
            ->whereDate('transacted_at', '>=', $from)
            ->whereDate('transacted_at', '<=', $to)
            ->orderBy('transacted_at')
            ->get();

        $filename = "laporan-transaksi-{$from}-sd-{$to}.xlsx";

        return response()->streamDownload(function () use ($transactions): void {
            $writer = new XlsxWriter;
            $writer->openToFile('php://output');
            $writer->getCurrentSheet()->setName('Transaksi');

            $writer->addRow(Row::fromValues([
                'No',
                'Tanggal',
                'No. Transaksi',
                'Nama Member',
                'Kode Member',
                'Partner / Vendor',
                'Total Belanja (Rp)',
                'Diskon (Rp)',
                'Penjualan Bersih (Rp)',
            ]));

            $totalAmount = 0;
            $totalDiscount = 0;
            $totalNet = 0;

            foreach ($transactions as $i => $t) {
                $totalAmount += $t->total_amount;
                $totalDiscount += $t->discount_amount;
                $totalNet += $t->net_amount;

                $writer->addRow(Row::fromValues([
                    $i + 1,
                    $t->transacted_at?->format('Y-m-d H:i') ?? '-',
                    $t->transaction_number,
                    $t->member?->name ?? '-',
                    $t->member?->member_code ?? '-',
                    $t->partner?->name ?? '-',
                    $t->total_amount,
                    $t->discount_amount,
                    $t->net_amount,
                ]));
            }

            // Summary Row
            $writer->addRow(Row::fromValues([
                'TOTAL',
                '',
                '',
                '',
                '',
                count($transactions).' Transaksi',
                $totalAmount,
                $totalDiscount,
                $totalNet,
            ]));

            $writer->close();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function exportMemberStats(string $from, string $to): StreamedResponse
    {
        $months = $this->monthsBetween($from, $to);
        $stats = $this->memberStatistics($months, $from, $to);
        $filename = "laporan-statistik-member-{$from}-sd-{$to}.xlsx";

        return response()->streamDownload(function () use ($stats): void {
            $writer = new XlsxWriter;
            $writer->openToFile('php://output');
            $writer->getCurrentSheet()->setName('Statistik Member');

            $writer->addRow(Row::fromValues(['Total member saat ini', $stats['total_members']]));
            $writer->addRow(Row::fromValues(array_merge(['Metrik'], $stats['month_labels'])));
            foreach ($stats['rows'] as $row) {
                $writer->addRow(Row::fromValues(array_merge(
                    [$row['label']],
                    array_map('intval', $row['values']),
                )));
            }

            foreach ($stats['profile_breakdown']['demographics'] as $dimension => $counts) {
                $writer->addRow(Row::fromValues([$dimension]));
                foreach ($counts as $label => $count) {
                    $writer->addRow(Row::fromValues([$label, $count]));
                }
            }
            $writer->addRow(Row::fromValues(['Jabatan', 'Aktif', 'Tidak Aktif']));
            foreach ($stats['profile_breakdown']['positions'] as $position => $counts) {
                $writer->addRow(Row::fromValues([$position, $counts['aktif'], $counts['tidak_aktif']]));
            }

            $writer->close();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function exportPartnerStats(string $from, string $to): StreamedResponse
    {
        $stats = $this->partnerStatistics($from, $to);
        $filename = "laporan-statistik-partner-{$from}-sd-{$to}.xlsx";

        return response()->streamDownload(function () use ($stats): void {
            $writer = new XlsxWriter;
            $writer->openToFile('php://output');
            $writer->getCurrentSheet()->setName('Statistik Partner');
            $writer->addRow(Row::fromValues(['Metrik', 'Jumlah']));
            foreach (['total' => 'Total partner', 'active' => 'Aktif', 'inactive' => 'Tidak aktif', 'linked' => 'Terhubung ke member', 'unlinked' => 'Tidak terhubung'] as $key => $label) {
                $writer->addRow(Row::fromValues([$label, $stats[$key]]));
            }
            foreach ([['top_by_transactions', 'Ranking transaksi terbanyak'], ['top_by_nominal', 'Ranking nominal transaksi terbesar']] as [$key, $label]) {
                $writer->addRow(Row::fromValues([$label]));
                $writer->addRow(Row::fromValues(['Partner', $key === 'top_by_transactions' ? 'Jumlah transaksi' : 'Nominal transaksi (Rp)']));
                foreach ($stats[$key] as $row) {
                    $writer->addRow(Row::fromValues([$row['name'], $row['value']]));
                }
            }
            $writer->close();
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function exportBirthdays(Request $request): StreamedResponse
    {
        $bFrom = $request->string('birthday_from')->toString() ?: null;
        $bTo = $request->string('birthday_to')->toString() ?: null;
        $bMonth = $request->string('birthday_month')->toString() ?: null;

        $monthExpr = $this->datePartExpr('birth_date', 'month');
        $dayExpr = $this->datePartExpr('birth_date', 'day');

        $query = User::query()
            ->where('role', User::ROLE_MEMBER)
            ->whereNotNull('birth_date');

        if ($bMonth) {
            $query->whereRaw("{$monthExpr} = ?", [(int) $bMonth]);
        }
        if ($bFrom) {
            $query->whereDate('birth_date', '>=', $bFrom);
        }
        if ($bTo) {
            $query->whereDate('birth_date', '<=', $bTo);
        }

        $members = $query->orderByRaw($monthExpr)
            ->orderByRaw($dayExpr)
            ->get(['id', 'name', 'member_code', 'birth_date', 'phone']);

        $filename = 'laporan-ulang-tahun-member.xlsx';

        return response()->streamDownload(function () use ($members): void {
            $writer = new XlsxWriter;
            $writer->openToFile('php://output');
            $writer->getCurrentSheet()->setName('Ulang Tahun Member');

            $writer->addRow(Row::fromValues([
                'No',
                'Nama Member',
                'ID / Kode Member',
                'No. Telepon / WA',
                'Tanggal Lahir',
                'Bulan Lahir',
                'Usia (Tahun)',
            ]));

            foreach ($members as $i => $m) {
                $monthNum = $m->birth_date ? (int) $m->birth_date->format('n') : 0;
                $writer->addRow(Row::fromValues([
                    $i + 1,
                    $m->name,
                    $m->member_code ?? '-',
                    $m->phone ?? '-',
                    $m->birth_date?->format('d/m/Y') ?? '-',
                    self::INDONESIAN_MONTHS[$monthNum] ?? '-',
                    $m->birth_date ? Carbon::parse($m->birth_date)->age : '-',
                ]));
            }

            $writer->close();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function monthExpr(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', {$column})"
            : "DATE_FORMAT({$column}, '%Y-%m')";
    }

    private function datePartExpr(string $column, string $part): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return "strftime('%".($part === 'month' ? 'm' : 'd')."', {$column})";
        }

        return ($part === 'month' ? 'MONTH' : 'DAY')."({$column})";
    }
}
