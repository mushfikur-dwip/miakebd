<?php

namespace App\Http\Resources;

use App\Enums\Ask;
use Illuminate\Http\Resources\Json\JsonResource;

class SteadfastResource extends JsonResource
{
    public $info;

    public function __construct($info)
    {
        parent::__construct($info);
        $this->info = $info;
    }

    /** Whether each key is saved - never the keys themselves. */
    public function toArray($request): array
    {
        return [
            'steadfast_status' => (int) ($this->info['steadfast_status'] ?? Ask::NO),
            'has_api_key'      => (bool) ($this->info['has_api_key'] ?? false),
            'has_secret_key'   => (bool) ($this->info['has_secret_key'] ?? false),
            'webhook_url'      => (string) ($this->info['webhook_url'] ?? ''),
            'webhook_token'    => (string) ($this->info['webhook_token'] ?? ''),
        ];
    }
}
