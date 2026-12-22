<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Hidden(['phone', 'identity_key', 'added_by', 'added_at', 'issued_by', 'checked_in_by', 'revoked_by', 'deleted_at', 'deleted_by'])]
class CapodannoGuest extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }
}
