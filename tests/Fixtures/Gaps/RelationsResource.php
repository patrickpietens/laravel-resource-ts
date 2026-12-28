<?php

namespace ResourceTs\Tests\Fixtures\Gaps;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use ResourceTs\Attributes\Typescript;
use ResourceTs\Tests\Fixtures\App\AccountResource;
use ResourceTs\Tests\Fixtures\Models\Account;

#[Typescript(model: Account::class, overrides: ['fixed' => 'CustomAccount'])]
class RelationsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'owner' => AccountResource::make($this->owner),
            'new_owner' => new AccountResource($this->owner),
            'loaded_owner' => $this->whenLoaded('owner', fn () => AccountResource::make($this->owner)),
            'loaded_accounts' => $this->whenLoaded('accounts', fn () => AccountResource::collection($this->accounts)),
            'accounts' => AccountResource::collection($this->accounts),
            'same' => new AccountResource($this->resource),
            'fixed' => AccountResource::make($this->owner),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
