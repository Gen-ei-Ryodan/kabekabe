<?php

namespace App\Services\Import;

use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentImporter
{
    public function __construct(
        private readonly SpreadsheetRowReader $rows,
        private readonly MembershipService $memberships,
    ) {}

    /**
     * @return array{imported: int, failed: int, errors: list<string>}
     */
    public function import(User $admin, string $path): array
    {
        $result = ['imported' => 0, 'failed' => 0, 'errors' => []];

        foreach ($this->rows->rows($path) as $index => $row) {
            $line = $index + 2; // +1 header, +1 human numbering

            try {
                if (trim((string) ($row['member_code'] ?? $row['member_id'] ?? $row['nama_lengkap'] ?? '')) === ''
                    && trim((string) ($row['nama_lengkap'] ?? '')) === '') {
                    continue;
                }

                if (array_key_exists('nama_lengkap', $row) || array_key_exists('nominal_transfer', $row)) {
                    $this->importUpdateRow($admin, $row);
                    $result['imported']++;
                    continue;
                }

                $this->importRow($admin, $row);
                $result['imported']++;
            } catch (\Throwable $e) {
                $result['failed']++;
                $identifier = $row['member_code'] ?? $row['member_id'] ?? $row['nama_lengkap'] ?? '?';
                $result['errors'][] = "Row {$line} ({$identifier}): ".$e->getMessage();
            }
        }

        return $result;
    }

    private function importUpdateRow(User $admin, array $row): void
    {
        DB::transaction(function () use ($admin, $row): void {
            $memberId = trim((string) ($row['member_id'] ?? ''));
            $memberCode = trim((string) ($row['member_code'] ?? ''));
            $name = trim((string) ($row['nama_lengkap'] ?? $row['name'] ?? ''));

            $member = null;
            if ($memberCode !== '') {
                $member = User::query()->where('role', User::ROLE_MEMBER)->where('member_code', strtoupper($memberCode))->first();
            } elseif ($memberId !== '') {
                $member = User::query()->where('role', User::ROLE_MEMBER)->where('member_code', strtoupper($memberId))->first();
                if (! $member && ctype_digit($memberId)) {
                    $member = User::query()->where('role', User::ROLE_MEMBER)->find((int) $memberId);
                }
            }

            if (! $member && $name !== '') {
                $matches = User::query()->where('role', User::ROLE_MEMBER)
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                    ->limit(2)->get();
                if ($matches->count() > 1) {
                    throw new \InvalidArgumentException("Nama member {$name} duplikat; isi Member ID atau kode member.");
                }
                $member = $matches->first();
            }

            if (! $member) {
                throw new \InvalidArgumentException('Member ID/kode/nama tidak ditemukan.');
            }

            $amount = $this->parseAmount($row['nominal_transfer'] ?? $row['amount'] ?? 0);
            $paidAtValue = $this->firstColumn($row, ['tanggal_transfer', 'paid_at']);
            $paidAt = $this->parseDate($paidAtValue);
            $daysValue = $this->firstColumn($row, ['masa_aktif', 'period_days']);
            $days = is_numeric($daysValue) ? (int) $daysValue : (intdiv($amount, 100000) * 30);
            $expiryValue = $this->firstColumn($row, ['aktif_sampai', 'expires_at']);
            $expiresAt = $this->parseDate($expiryValue);

            if (! $expiresAt && $amount > 0 && $paidAt && $days > 0) {
                $expiresAt = $paidAt->copy()->addDays($days - 1);
            }

            $statusValue = strtoupper(trim((string) ($row['status'] ?? '')));
            $status = str_starts_with($statusValue, '=') || $statusValue === ''
                ? ($amount > 0 ? 'active' : 'inactive')
                : (str_contains($statusValue, 'NON') || str_contains($statusValue, 'TIDAK') ? 'inactive' : 'active');

            if ($amount > 0 && ! $paidAt && ! $expiresAt) {
                throw new \InvalidArgumentException('Tanggal transfer diperlukan untuk menghitung masa aktif.');
            }

            $membership = $this->memberships->ensureMembership($member);
            $previousExpiry = $membership->expires_at;
            $startedAt = $amount > 0 ? ($paidAt?->copy()->startOfDay() ?? $membership->started_at) : null;
            $expiresAt = $amount > 0 ? $expiresAt : null;
            $membership->forceFill([
                'status' => $status,
                'started_at' => $startedAt,
                'expires_at' => $expiresAt?->copy()->endOfDay(),
            ])->save();

            if ($amount > 0 && $paidAt) {
                $periodMonths = max(1, intdiv(max(1, $days), 30));
                $plan = MembershipPlan::query()->where('duration_months', $periodMonths)->first()
                    ?? MembershipPlan::query()->orderBy('duration_months')->first();
                if (! $plan) {
                    throw new \InvalidArgumentException('Paket membership belum tersedia.');
                }

                $payment = Payment::query()->where('member_id', $member->id)->where('status', Payment::STATUS_APPROVED)
                    ->whereDate('paid_at', $paidAt->toDateString())->where('amount', $amount)
                    ->where('notes', 'like', 'Imported payment update%')->first();
                $payment ??= new Payment;
                $payment->forceFill([
                    'invoice_number' => $payment->invoice_number ?: 'INV-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
                    'member_id' => $member->id,
                    'plan_id' => $plan->id,
                    'period_months' => $periodMonths,
                    'amount' => $amount,
                    'status' => Payment::STATUS_APPROVED,
                    'paid_at' => $paidAt,
                    'approved_by' => $admin->id,
                    'approved_at' => now(),
                    'previous_expires_at' => $previousExpiry,
                    'new_expires_at' => $expiresAt?->copy()->endOfDay(),
                    'notes' => 'Imported payment update from Excel',
                ])->save();
            }
        });
    }

    private function firstColumn(array $row, array $prefixes): ?string
    {
        foreach ($row as $key => $value) {
            foreach ($prefixes as $prefix) {
                if ($key === $prefix || str_starts_with($key, $prefix.'_')) {
                    $value = trim((string) $value);
                    return $value === '' || str_starts_with($value, '=') || strtoupper($value) === 'N/A' ? null : $value;
                }
            }
        }

        return null;
    }

    private function parseAmount(mixed $value): int
    {
        if (is_numeric($value)) {
            return max(0, (int) round((float) $value));
        }

        return max(0, (int) preg_replace('/\D+/', '', (string) $value));
    }

    private function parseDate(?string $value): ?Carbon
    {
        if (! $value || in_array(strtolower(trim($value)), ['-', 'n/a', 'na'], true) || str_starts_with(trim($value), '=')) {
            return null;
        }

        foreach (['Y-m-d', 'm/d/y', 'm/d/Y', 'd/m/Y'] as $format) {
            try {
                $date = Carbon::createFromFormat($format, trim($value));
                if ($date !== false) {
                    return $date->startOfDay();
                }
            } catch (\Throwable) {
                // Try the next recognized spreadsheet date format.
            }
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function importRow(User $admin, array $row): void
    {
        DB::transaction(function () use ($admin, $row): void {
            $code = strtoupper(trim((string) ($row['member_code'] ?? '')));

            if ($code === '') {
                throw new \InvalidArgumentException('Member code is required.');
            }

            /** @var User|null $member */
            $member = User::query()->where('role', User::ROLE_MEMBER)->where('member_code', $code)->first();

            if (! $member) {
                throw new \InvalidArgumentException("Member with code {$code} not found.");
            }

            $plan = $this->resolvePlan($row);

            $periodMonths = isset($row['period_months']) && $row['period_months'] !== ''
                ? (int) $row['period_months']
                : $plan->duration_months;

            if ($periodMonths < 1) {
                throw new \InvalidArgumentException('Period months must be at least 1.');
            }

            $amount = isset($row['amount']) && $row['amount'] !== ''
                ? (int) round((float) str_replace([',', '.00'], '', $row['amount']))
                : $plan->price;

            $paidAt = isset($row['paid_at']) && $row['paid_at'] !== ''
                ? Carbon::parse($row['paid_at'])
                : Carbon::now();

            $membership = $this->memberships->ensureMembership($member);
            $previous = $membership->expires_at;

            $payment = $member->payments()->create([
                'invoice_number' => 'INV-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
                'plan_id' => $plan->id,
                'period_months' => $periodMonths,
                'amount' => $amount,
                'status' => Payment::STATUS_APPROVED,
                'paid_at' => $paidAt,
                'approved_by' => $admin->id,
                'approved_at' => Carbon::now(),
                'notes' => 'Imported',
            ]);

            $updated = $this->memberships->extend($member, $periodMonths);

            $payment->forceFill([
                'previous_expires_at' => $previous,
                'new_expires_at' => $updated->expires_at,
            ])->save();
        });
    }

    private function resolvePlan(array $row): MembershipPlan
    {
        $name = trim((string) ($row['plan'] ?? ''));

        if ($name !== '') {
            /** @var MembershipPlan|null $plan */
            $plan = MembershipPlan::query()
                ->whereRaw('LOWER(name) = ?', [strtolower($name)])
                ->first();

            if (! $plan) {
                throw new \InvalidArgumentException("Plan \"{$name}\" not found.");
            }

            return $plan;
        }

        if (isset($row['period_months']) && $row['period_months'] !== '') {
            /** @var MembershipPlan|null $plan */
            $plan = MembershipPlan::query()
                ->where('duration_months', (int) $row['period_months'])
                ->first();

            if ($plan) {
                return $plan;
            }
        }

        /** @var MembershipPlan|null $plan */
        $plan = MembershipPlan::query()->orderBy('duration_months')->first();

        if (! $plan) {
            throw new \InvalidArgumentException('No membership plan exists yet.');
        }

        return $plan;
    }
}
