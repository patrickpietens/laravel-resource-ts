<?php

namespace ResourceTs\Tests\Fixtures\App;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use ResourceTs\Attributes\Typescript;
use ResourceTs\Tests\Fixtures\Models\Account;

/**
 * Base class for accounts.
 *
 * @mixin Account
 */
#[Typescript(name: 'CustomAccount')]
class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $ignored = array_map(function ($item) {
            return ['leaked' => $item];
        }, []);

        if ($request->has('compact')) {
            return ['flag' => $this->flag, 'compact' => 1];
        }

        return [
            'flag' => $this->flag,
            'price' => $this->price,
            'secret' => $this->secret,
            'status' => $this->status,
            'status_value' => $this->status?->value,
            'statuses' => $this->statuses,
            'closed_at' => $this->closed_at,
        ];
    }
}
