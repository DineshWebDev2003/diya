<?php

namespace App\Services;

use App\Models\SiteSetting;
use Razorpay\Api\Api;

class RazorpayConfigService
{
    public function keyId(): ?string
    {
        $db = SiteSetting::where('key', 'razorpay_key_id')->value('value');
        if (!empty($db)) {
            return $db;
        }

        return env('RAZORPAY_KEY_ID') ?: null;
    }

    public function keySecret(): ?string
    {
        $db = SiteSetting::where('key', 'razorpay_key_secret')->value('value');
        if (!empty($db)) {
            return $db;
        }

        return env('RAZORPAY_KEY_SECRET') ?: null;
    }

    public function source(): string
    {
        $db = SiteSetting::where('key', 'razorpay_key_id')->value('value');
        return !empty($db) ? 'database' : (!empty(env('RAZORPAY_KEY_ID')) ? 'env' : 'none');
    }

    public function isConfigured(): bool
    {
        return !empty($this->keyId()) && !empty($this->keySecret());
    }

    public function publicConfig(): array
    {
        return [
            'key_id' => $this->keyId(),
            'source' => $this->source(),
            'configured' => $this->isConfigured(),
        ];
    }

    public function api(): Api
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('Razorpay is not configured. Set RAZORPAY_KEY_ID and RAZORPAY_KEY_SECRET in .env or admin settings.');
        }

        return new Api($this->keyId(), $this->keySecret());
    }
}
