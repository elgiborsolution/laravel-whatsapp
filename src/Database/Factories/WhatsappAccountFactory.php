<?php

namespace ESolution\WhatsApp\Database\Factories;

use ESolution\WhatsApp\Models\WhatsappAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<WhatsappAccount> */
class WhatsappAccountFactory extends Factory
{
    protected $model = WhatsappAccount::class;

    public function definition(): array
    {
        return [
            'name' => 'Test account',
            'waba_id' => (string) random_int(100000000000000, 999999999999999),
            'phone_number_id' => (string) random_int(100000000000000, 999999999999999),
            'access_token' => 'EAAG' . Str::random(40),
            'is_default' => false,
        ];
    }

    public function default(): static
    {
        return $this->state(['is_default' => true]);
    }

    public function forTenant(string|int $tenantId): static
    {
        return $this->state(['tenant_id' => (string) $tenantId]);
    }
}
