<?php

namespace ResourceTs\Tests\Fixtures\Conflicts\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => 1];
    }
}
