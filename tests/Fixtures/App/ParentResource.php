<?php

namespace ResourceTs\Tests\Fixtures\App;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ParentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['parent' => 1];
    }
}
