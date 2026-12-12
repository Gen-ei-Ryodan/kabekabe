<?php

namespace App\Services\Import;

use App\Models\MasterIdentity;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MemberImporter
{
    public function __construct(
        private readonly SpreadsheetRowReader $rows,
    ) {}

    /** @return array{imported: int, failed: int, errors: list<string>} */
    public function import(string $path): array
    {
        $result = ['imported' => 0, 'failed' => 0, 'errors' => []];

        foreach ($this->rows->rows($path) as $index => $row) {
            $line = $index + 2;

            try {
                $this->importRow($row);
                $result['imported']++;
            } catch (\Throwable $e) {
                $result['failed']++;
                $identifier = $row['email_address'] ?? $row['email'] ?? '?';
                $result['errors'][] = "Baris {$line} ({$identifier}): ".$e->getMessage();
            }
        }

        return $result;
    }

    private function importRow(array $row): void
    {
        // Tetap terima format impor lama sebagai alias, sekaligus format Excel resmi terbaru.
        $name = $this->value($row, 'nama_lengkap', 'name');
        $nickname = $this->value($row, 'nama_panggilan', 'nickname');
        $email = strtolower($this->value($row, 'email_address', 'email'));
        $whatsapp = $this->value($row, 'no_whatsapp', 'whatsapp', 'phone');
        if (preg_match('/^8\d{8,12}$/', $whatsapp)) {
            $whatsapp = '0'.$whatsapp;
        }
        $joinedAt = $this->date($this->value($row, 'timestamp_bergabung_sejak', 'timestamp', 'bergabung_sejak'), 'Timestamp/Bergabung Sejak');
        $activeSince = $this->date($this->value($row, 'aktif_sejak', 'started_at'), 'Aktif Sejak');
        $activeUntil = $this->date($this->value($row, 'aktif_sampai', 'expires_at'), 'Aktif Sampai');

        if (($activeSince === null) !== ($activeUntil === null)) {
            throw new \InvalidArgumentException('Aktif Sejak dan Aktif Sampai harus diisi berpasangan.');
        }
        if ($joinedAt?->isFuture()) {
            throw new \InvalidArgumentException('Timestamp/Bergabung Sejak tidak boleh di masa depan.');
        }
        if ($activeSince && $activeUntil && $activeUntil->lt($activeSince)) {
            throw new \InvalidArgumentException('Aktif Sampai tidak boleh lebih awal dari Aktif Sejak.');
        }

        if ($name === '' || $email === '') {
            throw new \InvalidArgumentException('Nama Lengkap dan Email Address wajib diisi.');
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Format Email Address tidak valid.');
        }
        if (User::query()->where('email', $email)->exists()) {
            throw new \InvalidArgumentException('Email sudah terdaftar.');
        }

        $gender = $this->gender($this->value($row, 'jenis_kelamin', 'gender'));
        $birthDate = $this->birthDate($this->value($row, 'tanggal_lahir', 'birth_date'));
        $jabatan = $this->position($this->value($row, 'jabatan', 'position'));
        $businessNames = $this->splitList($this->value($row, 'nama_usaha_tempat_kerja', 'company'));
        $industry = $this->value($row, 'bidang_usaha', 'industry');
        $jobPosition = $this->value($row, 'jabatan_posisi');
        $hobbies = $this->splitList($this->value($row, 'hobi_kesukaan', 'hobbies'));
        $district = $this->value($row, 'kecamatan_kota_kab_tempat_tinggal', 'kecamatan_kota_kab', 'district');
        $city = $this->value($row, 'tempat_tinggal', 'city');
        $address = $this->value($row, 'alamat_tempat_tinggal', 'address');
        $maritalStatus = $this->value($row, 'status_pernikahan', 'marital_status');
        $religion = $this->religion($this->value($row, 'agama', 'religion'));
        $birthPlace = $this->value($row, 'kota_lahiran', 'birth_place');
        $worshipAddress = $this->value($row, 'alamat_tempat_ibadah', 'place_of_worship_address');
        $company = implode(', ', $businessNames);
        $businesses = array_map(fn (string $business) => [
            'company' => $business,
            'industry' => $industry,
            'position' => $jobPosition,
            'address' => '',
        ], $businessNames);

        DB::transaction(function () use ($name, $nickname, $email, $whatsapp, $gender, $birthDate, $jabatan, $businessNames, $industry, $hobbies, $district, $city, $address, $maritalStatus, $religion, $birthPlace, $worshipAddress, $company, $businesses, $joinedAt, $activeSince, $activeUntil): void {
            $identity = MasterIdentity::forEmail($email, [
                'name' => $name,
                'phone' => $whatsapp ?: null,
                'whatsapp' => $whatsapp ?: null,
                'birth_date' => $birthDate,
                'birth_place' => $birthPlace ?: null,
                'gender' => $gender,
                'religion' => $religion ?: null,
                'marital_status' => $maritalStatus ?: null,
                'address' => $address ?: null,
                'city' => $city ?: null,
                'district' => $district ?: null,
                'hobbies' => $hobbies ?: null,
            ]);

            $member = User::create([
                'name' => $name,
                'nickname' => $nickname ?: null,
                'email' => $email,
                'password' => 'password',
                'must_change_password' => true,
                'role' => User::ROLE_MEMBER,
                'approval_status' => User::APPROVAL_APPROVED,
                'phone' => $whatsapp ?: null,
                'whatsapp' => $whatsapp ?: null,
                'gender' => $gender,
                'birth_date' => $birthDate,
                'birth_place' => $birthPlace ?: null,
                'marital_status' => $maritalStatus ?: null,
                'religion' => $religion ?: null,
                'place_of_worship_address' => $worshipAddress ?: null,
                'address' => $address ?: null,
                'district' => $district ?: null,
                'city' => $city ?: null,
                'company' => $company ?: null,
                'industry' => $industry ?: null,
                'business_fields' => $businessNames ?: null,
                'businesses' => $businesses ?: null,
                'hobbies' => $hobbies ?: null,
                'is_pengurus' => $jabatan === 'pengurus',
                'jabatan' => $jabatan,
                'master_identity_id' => $identity?->id,
            ]);

            if ($joinedAt) {
                $member->forceFill(['created_at' => $joinedAt])->saveQuietly();
            }

            if ($activeSince && $activeUntil) {
                if (! $activeUntil->isLastOfMonth()) {
                    throw new \InvalidArgumentException('Aktif Sampai harus tanggal terakhir bulan tersebut.');
                }
                $startedAt = $activeSince->copy()->startOfMonth()->startOfDay();
                $expiresAt = $activeUntil->copy()->endOfDay();
                $member->membership()->create([
                    'status' => $expiresAt->isFuture() && $startedAt->isPast() ? Membership::STATUS_ACTIVE : Membership::STATUS_INACTIVE,
                    'started_at' => $startedAt,
                    'expires_at' => $expiresAt,
                ]);
            }
        });
    }

    private function value(array $row, string ...$keys): string
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && trim((string) $row[$key]) !== '') {
                return trim((string) $row[$key]);
            }
        }

        return '';
    }

    private function splitList(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), fn ($item) => $item !== '')));
    }

    private function date(string $value, string $label): ?Carbon
    {
        if ($value === '' || $value === '-') {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            throw new \InvalidArgumentException("{$label} '{$value}' tidak valid.");
        }
    }

    private function gender(string $value): ?string
    {
        if ($value === '') return null;
        return match (Str::lower($value)) {
            'pria', 'laki-laki', 'laki laki', 'male' => 'male',
            'wanita', 'perempuan', 'female' => 'female',
            default => throw new \InvalidArgumentException("Jenis Kelamin '{$value}' tidak dikenali; gunakan Pria atau Wanita."),
        };
    }

    private function position(string $value): string
    {
        if ($value === '') return 'anggota';
        $key = Str::of($value)->lower()->replace(['-', '_'], ' ')->squish()->toString();
        return match ($key) {
            'pembina' => 'pembina',
            'ketua' => 'ketua',
            'wakil ketua' => 'wakil_ketua',
            'pengurus' => 'pengurus',
            'penasehat', 'penasihat' => 'penasehat',
            'anggota' => 'anggota',
            default => throw new \InvalidArgumentException("Jabatan '{$value}' tidak dikenali."),
        };
    }

    private function religion(string $value): ?string
    {
        if ($value === '') return null;
        return match (Str::lower($value)) {
            'katolik', 'catholic' => 'katolik',
            'kristen', 'protestan', 'christian' => 'kristen',
            'islam', 'muslim' => 'islam',
            'buddha', 'budha', 'buddhist' => 'buddha',
            'hindu' => 'hindu',
            'konghucu', 'confucian' => 'konghucu',
            'lainnya', 'other' => 'lainnya',
            default => throw new \InvalidArgumentException("Agama '{$value}' tidak dikenali."),
        };
    }

    private function birthDate(string $value): ?string
    {
        if ($value === '') return null;
        try {
            $date = Carbon::parse($value);
        } catch (\Throwable) {
            throw new \InvalidArgumentException("Tanggal Lahir '{$value}' tidak valid.");
        }
        if ($date->isFuture()) {
            throw new \InvalidArgumentException("Tanggal Lahir '{$value}' tidak boleh di masa depan.");
        }

        return $date->toDateString();
    }
}
