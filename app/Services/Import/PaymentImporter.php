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
        $rows = iterator_to_array($this->rows->rows($path), true);
        $duplicateCounts = [];

        foreach ($rows as $row) {
            if ($this->isBlankRow($row)) {
                continue;
            }

            $key = $this->duplicateKey($row);
            if ($key !== null) {
                $duplicateCounts[$key] = ($duplicateCounts[$key] ?? 0) + 1;
            }
        }

        foreach ($rows as $index => $row) {
            $line = $index + 2; // +1 header, +1 human numbering

            try {
                if ($this->isBlankRow($row)) {
                    continue;
                }

                $duplicateKey = $this->duplicateKey($row);
                if ($duplicateKey !== null && ($duplicateCounts[$duplicateKey] ?? 0) > 1) {
                    throw new \InvalidArgumentException('Member/transaksi muncul lebih dari sekali di file; hapus baris duplikat dan sisakan satu baris yang benar.');
                }

                if ($this->isUpdateFormat($row)) {
                    $this->importUpdateRow($admin, $row);
                    $result['imported']++;
                    continue;
                }

                $this->importRow($admin, $row);
                $result['imported']++;
            } catch (\Throwable $e) {
                $result['failed']++;
                $identifier = trim((string) ($row['member_code'] ?? ''))
                    ?: trim((string) ($row['member_id'] ?? ''))
                    ?: trim((string) ($row['nama_lengkap'] ?? $row['name'] ?? '?'));
                if (count($result['errors']) < 50) {
                    $result['errors'][] = "Baris {$line} ({$identifier}): ".$e->getMessage();
                }
            }
        }

        if ($result['failed'] > count($result['errors'])) {
            $result['errors'][] = 'Masih ada '.($result['failed'] - count($result['errors'])).' baris error lainnya.';
        }

        return $result;
    }

    private function isBlankRow(array $row): bool
    {
        $identifier = $row['member_code'] ?? $row['member_id'] ?? $row['nama_lengkap'] ?? $row['name'] ?? '';

        return trim((string) $identifier) === ''
            && trim((string) ($row['nama_lengkap'] ?? $row['name'] ?? '')) === '';
    }

    private function isUpdateFormat(array $row): bool
    {
        return array_key_exists('nama_lengkap', $row)
            || array_key_exists('nominal_transfer', $row)
            || (array_key_exists('name', $row) && array_key_exists('amount', $row));
    }

    private function duplicateKey(array $row): ?string
    {
        if ($this->isUpdateFormat($row)) {
            $id = trim((string) ($row['member_code'] ?? $row['member_id'] ?? ''));
            $name = mb_strtolower(trim((string) ($row['nama_lengkap'] ?? $row['name'] ?? '')));

            return $id !== '' ? 'snapshot:id:'.strtoupper($id) : ($name !== '' ? 'snapshot:name:'.$name : null);
        }

        $code = strtoupper(trim((string) ($row['member_code'] ?? '')));
        if ($code === '') {
            return null;
        }

        return 'payment:'.$code.':'.trim((string) ($row['paid_at'] ?? '')).':'.trim((string) ($row['amount'] ?? '')).':'.trim((string) ($row['plan'] ?? '')).':'.trim((string) ($row['period_months'] ?? ''));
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
                if (! $member) {
                    throw new \InvalidArgumentException("Kode member {$memberCode} tidak ditemukan.");
                }
            } elseif ($memberId !== '') {
                $member = User::query()->where('role', User::ROLE_MEMBER)->where('member_code', strtoupper($memberId))->first();
                if (! $member && ctype_digit($memberId)) {
                    $member = User::query()->where('role', User::ROLE_MEMBER)->find((int) $memberId);
                }
                if (! $member) {
                    throw new \InvalidArgumentException("Member ID {$memberId} tidak ditemukan. Periksa ID atau kode member.");
                }
            }

            if (! $member && $name !== '' && $memberCode === '' && $memberId === '') {
                $matches = User::query()->where('role', User::ROLE_MEMBER)
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                    ->limit(2)->get();
                if ($matches->count() > 1) {
                    throw new \InvalidArgumentException("Nama member {$name} duplikat; isi Member ID atau kode member.");
                }
                $member = $matches->first();
            }

            if (! $member) {
                throw new \InvalidArgumentException("Member '{$name}' tidak ditemukan. Periksa ejaan nama atau isi Member ID/kode member.");
            }

            $amountValue = $this->firstColumn($row, ['nominal_transfer', 'amount']);
            if ($amountValue === null || trim((string) $amountValue) === '') {
                throw new \InvalidArgumentException('Nominal transfer wajib diisi; masukkan 0 bila tidak ada pembayaran.');
            }
            $amount = $this->parseAmount($amountValue);
            if ($amount > 0 && $amount % 100000 !== 0) {
                throw new \InvalidArgumentException('Nominal tidak sesuai kelipatan Rp100.000 pada format ini. Periksa harga/nominal transfer.');
            }

            $paidAtValue = $this->firstColumn($row, ['tanggal_transfer', 'paid_at']);
            $paidAt = $this->parseDate($paidAtValue);
            if ($paidAtValue !== null && ! $paidAt) {
                throw new \InvalidArgumentException('Tanggal transfer tidak valid. Gunakan format tanggal Excel atau MM/DD/YY.');
            }
            if ($paidAt?->isFuture()) {
                throw new \InvalidArgumentException('Tanggal transfer tidak boleh di masa depan.');
            }

            $daysValue = $this->firstColumn($row, ['masa_aktif', 'period_days']);
            $expectedDays = intdiv($amount, 100000) * 30;
            $days = is_numeric($daysValue) ? (int) $daysValue : $expectedDays;
            if ($amount > 0 && ($days !== $expectedDays || $days < 1)) {
                throw new \InvalidArgumentException("Masa aktif {$days} hari tidak sesuai nominal; seharusnya {$expectedDays} hari.");
            }

            $expiryValue = $this->firstColumn($row, ['aktif_sampai', 'expires_at']);
            $expiresAt = $this->parseDate($expiryValue);
            if ($expiryValue !== null && ! $expiresAt) {
                throw new \InvalidArgumentException('Tanggal aktif sampai tidak valid. Gunakan format tanggal Excel atau MM/DD/YY.');
            }

            if (! $expiresAt && $amount > 0 && $paidAt && $days > 0) {
                $expiresAt = $paidAt->copy()->addDays($days - 1);
            }

            if ($amount > 0 && ! $paidAt) {
                throw new \InvalidArgumentException('Tanggal transfer wajib diisi untuk nominal di atas 0.');
            }
            if ($amount > 0 && $paidAt && $expiresAt && $expiresAt->toDateString() !== $paidAt->copy()->addDays($days - 1)->toDateString()) {
                throw new \InvalidArgumentException('Tanggal aktif sampai tidak cocok dengan tanggal transfer dan masa aktif. Periksa rumus/tanggalnya.');
            }
            if ($amount === 0 && ($paidAt || $expiresAt)) {
                throw new \InvalidArgumentException('Nominal 0 tidak boleh memiliki tanggal transfer atau tanggal aktif sampai.');
            }

            $statusValue = strtoupper(trim((string) ($row['status'] ?? '')));
            $status = str_starts_with($statusValue, '=') || $statusValue === ''
                ? ($amount > 0 ? 'active' : 'inactive')
                : (str_contains($statusValue, 'NON') || str_contains($statusValue, 'TIDAK') || $statusValue === 'INACTIVE' ? 'inactive' : ($statusValue === 'AKTIF' || $statusValue === 'ACTIVE' ? 'active' : null));

            if ($status === null) {
                throw new \InvalidArgumentException('Status tidak dikenali. Gunakan AKTIF atau NON AKTIF.');
            }
            if (($amount > 0) !== ($status === 'active')) {
                throw new \InvalidArgumentException('Status tidak sesuai nominal transfer. Periksa status atau nominalnya.');
            }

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
                    ->whereDate('paid_at', $paidAt->toDateString())
                    ->where('amount', $amount)
                    ->where('period_months', $periodMonths)
                    ->first();
                $payment ??= new Payment;
                $payment->forceFill([
                    'invoice_number' => $payment->invoice_number ?: 'INV-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
                    'member_id' => $member->id,
                    'plan_id' => $plan->id,
                    'period_months' => $periodMonths,
                    'amount' => $amount,
                    'status' => Payment::STATUS_APPROVED,
                    'paid_at' => $paidAt,
                    'approved_by' => $payment->approved_by ?? $admin->id,
                    'approved_at' => $payment->approved_at ?? now(),
                    'previous_expires_at' => $payment->previous_expires_at ?? $previousExpiry,
                    'new_expires_at' => $expiresAt?->copy()->endOfDay(),
                    'notes' => $payment->notes ?: 'Imported payment update from Excel',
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
                    return $value === '' || $value === '-' || str_starts_with($value, '=') || strtoupper($value) === 'N/A' ? null : $value;
                }
            }
        }

        return null;
    }

    private function parseAmount(mixed $value): int
    {
        if (is_numeric($value)) {
            $amount = (float) $value;
            if ($amount < 0 || floor($amount) !== $amount) {
                throw new \InvalidArgumentException('Nominal harus berupa angka bulat positif atau 0.');
            }

            return (int) $amount;
        }

        $raw = preg_replace('/^Rp\s*/i', '', trim((string) $value));
        $raw = str_replace(' ', '', $raw);
        if (preg_match('/^\d{1,3}(?:[.,]\d{3})+(?:[.,]00)?$/', $raw)) {
            $raw = preg_replace('/[.,]00$/', '', $raw);
            return (int) preg_replace('/[.,]/', '', $raw);
        }

        if (preg_match('/^\d+(?:[.,]0+)?$/', $raw)) {
            return (int) preg_replace('/[.,]0+$/', '', $raw);
        }

        throw new \InvalidArgumentException('Nominal transfer berisi karakter yang tidak valid.');
    }

    private function parseDate(?string $value): ?Carbon
    {
        if (! $value || in_array(strtolower(trim($value)), ['-', 'n/a', 'na'], true) || str_starts_with(trim($value), '=')) {
            return null;
        }

        foreach (['Y-m-d', 'm/d/y', 'm/d/Y', 'd/m/Y'] as $format) {
            try {
                $date = Carbon::createFromFormat($format, trim($value));
                if ($date !== false && $date->format($format) === trim($value)) {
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

            if (empty($row['paid_at'])) {
                throw new \InvalidArgumentException('Tanggal transfer wajib diisi agar data pembayaran tidak terduplikasi saat diimpor ulang.');
            }
            $paidAt = Carbon::parse($row['paid_at']);

            if ($member->payments()->where('status', Payment::STATUS_APPROVED)
                ->whereDate('paid_at', $paidAt->toDateString())
                ->where('amount', $amount)
                ->where('period_months', $periodMonths)
                ->exists()) {
                return;
            }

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
