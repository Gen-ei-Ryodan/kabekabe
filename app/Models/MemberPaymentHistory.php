<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['member_id', 'covered_month', 'paid_at', 'entry_type', 'notes'])]
class MemberPaymentHistory extends Model
{
    protected function casts(): array
    {
        return [
            'covered_month' => 'date',
            'paid_at' => 'date',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }
}
