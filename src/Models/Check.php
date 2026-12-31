<?php

namespace PeterSowah\Heimdall\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Check extends Model
{
    protected $table = 'heimdall_checks';

    protected $fillable = [
        'domain_id',
        'type',
        'status',
        'checked_at',
        'value',
        'message',
        'raw_data',
    ];

    protected function casts(): array
    {
        return [
            'checked_at' => 'datetime',
            'raw_data' => 'array',
        ];
    }

    protected function message(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => $value === null ? null : Str::limit($value, 250),
        );
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
