<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'partner_id', 'title', 'description', 'discount_type', 'discount_value',
    'min_purchase', 'start_date', 'end_date', 'terms', 'status',
    'rejection_reason', 'is_active', 'sort_number', 'submitted_at', 'reviewed_at', 'reviewed_by',
    'logo', 'promo_image', 'product_image',
])]
#[Appends(['logo_url', 'promo_image_url', 'product_image_url'])]
class Promo extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saved(function (Promo $promo) {
            $partner = Partner::query()->find($promo->partner_id);
            if (! $partner) {
                return;
            }

            $limit = $partner->isActive()
                ? $partner->expires_at?->toDateString()
                : ($partner->expires_at && $partner->expires_at->isPast()
                    ? $partner->expires_at->toDateString()
                    : now()->subDay()->toDateString());

            if ($limit && $promo->end_date && $promo->end_date->toDateString() > $limit) {
                $promo->forceFill(['end_date' => $limit])->saveQuietly();
                $promo->ads()->whereDate('end_date', '>', $limit)->update(['end_date' => $limit]);
            }
        });
    }

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const TYPE_PERCENT = 'percent';

    public const TYPE_NOMINAL = 'nominal';

    public const TYPE_FREE_ITEM = 'free_item';

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'is_active' => 'boolean',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function ads(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PartnerAd::class, 'promo_id');
    }

    public function latestAd(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(PartnerAd::class, 'promo_id')->latestOfMany();
    }

    public function isActive(): bool
    {
        // end_date disimpan sebagai tanggal (cast 'date' → pukul 00:00), jadi
        // promo harus dianggap berlaku sampai akhir hari terakhirnya (23:59:59),
        // konsisten dengan scopeVisibleToMembers() yang memakai end_date >= hari ini.
        return $this->status === self::STATUS_APPROVED
            && $this->is_active
            && $this->start_date?->isPast()
            && $this->end_date?->copy()->endOfDay()->isFuture()
            && ($this->partner?->isActive() ?? false);
    }

    public function scopeVisibleToMembers(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_APPROVED)
            ->where('is_active', true)
            ->where('start_date', '<=', now()->toDateString())
            ->where('end_date', '>=', now()->toDateString())
            ->whereHas('partner', fn ($partner) => $partner->active())
            ->with('partner:id,name,category,logo,slug');
    }

    public function discountLabel(): string
    {
        return $this->discount_type === self::TYPE_PERCENT
            ? $this->discount_value.'%'
            : 'Rp'.number_format($this->discount_value, 0, ',', '.');
    }

    public function logoUrl(): ?string
    {
        return self::storageUrl($this->logo);
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logoUrl();
    }

    public function promoImageUrl(): ?string
    {
        return self::storageUrl($this->promo_image);
    }

    public function getPromoImageUrlAttribute(): ?string
    {
        return $this->promoImageUrl();
    }

    public function productImageUrl(): ?string
    {
        return self::storageUrl($this->product_image);
    }

    public function getProductImageUrlAttribute(): ?string
    {
        return $this->productImageUrl();
    }

    private static function storageUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '/')) {
            return $path;
        }

        return '/storage/'.$path;
    }

    public function discountAmountFor(int $total): int
    {
        return $this->discount_type === self::TYPE_PERCENT
            ? (int) round($total * $this->discount_value / 100)
            : min($this->discount_value, $total);
    }
}
