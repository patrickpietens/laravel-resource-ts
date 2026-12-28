<?php

namespace ResourceTs\Tests\Fixtures\Gaps;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VariableResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = ['id' => 1];

        return $data;
    }
}
