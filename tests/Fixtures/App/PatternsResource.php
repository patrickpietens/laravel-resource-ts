<?php

namespace ResourceTs\Tests\Fixtures\App;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use ResourceTs\Attributes\Typescript;
use ResourceTs\Tests\Fixtures\Models\Account;

#[Typescript(
    model: Account::class,
    overrides: [
        'overridden' => 'string',
        'overridden_list' => 'Array<string | null>',
        'overridden_null' => 'string|null',
    ],
)]
class PatternsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'kebab-key' => 1,
            'overridden' => $this->when(true, 1),
            'coalesce_null' => $this->flag ?? null,
            'coalesce_value' => $this->flag ?? 'none',
            'when_default' => $this->when($this->flag, 1, 'none'),
            'when_null' => $this->when($this->flag, fn () => null),
            'when_has' => $this->whenHas('flag'),
            'when_counted' => $this->whenCounted('posts'),
            'when_pivot' => $this->whenPivotLoaded('members', fn () => 1),
            'unless' => $this->unless($this->flag, 'a'),
            'loaded_new' => new AccountResource($this->whenLoaded('account')),
            'loaded_list' => AccountResource::collection($this->whenLoaded('accounts')),
            'nested' => ['id' => 1, 'tags' => ['a', 'b'], 'extra' => $this->when($this->flag, 1)],
            'mixed_list' => ['a', null],
            ...['spread' => 1],
            $this->merge(['merged' => 1]),
            $this->mergeWhen($this->flag, fn () => ['merged_when' => 1]),
            $this->attributes(['closed_at']),
        ];
    }
}
