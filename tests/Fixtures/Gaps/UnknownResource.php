<?php

namespace ResourceTs\Tests\Fixtures\Gaps;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use ResourceTs\Attributes\Typescript;

#[Typescript(overrides: ['known' => 'unknown'], exclude: ['hidden'])]
class UnknownResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => 1,
            'name' => $this->name,
            'known' => $this->known,
            'hidden' => $this->hidden,
        ];
    }
}
