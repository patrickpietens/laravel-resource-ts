<?php

namespace ResourceTs\Tests\Fixtures\App;

use Illuminate\Http\Request;

class ChildResource extends ParentResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'child' => true,
        ];
    }
}
