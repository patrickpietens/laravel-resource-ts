<?php

namespace ResourceTs\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Model;
use ResourceTs\Tests\Fixtures\Enums\Status;

class Account extends Model
{
    public function getNicknameAttribute(?string $value): array
    {
        return explode(' ', (string) $value);
    }

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'secret' => 'encrypted:array',
            'status' => Status::class,
            'statuses' => AsEnumCollection::of(Status::class),
            'flag' => 'boolean',
            'closed_at' => 'datetime',
        ];
    }
}
