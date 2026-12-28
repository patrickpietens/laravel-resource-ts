<?php

namespace ResourceTs\Tests\Fixtures\Database;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use ResourceTs\Tests\Fixtures\Models\Account;

/** @mixin Account */
class ColumnsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->name,
            'bio' => $this->bio,
            'visits' => $this->visits,
            'nickname' => $this->nickname,
            'avatar' => $this->avatar,
            'missing' => $this->missing,
            'has_bio' => $this->whenHas('bio'),
            'created_at' => $this->created_at,
        ];
    }
}
