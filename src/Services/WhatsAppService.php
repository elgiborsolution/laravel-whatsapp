<?php

namespace ESolution\WhatsApp\Services;

use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappMessage, WhatsappToken};
use ESolution\WhatsApp\Events\TokenVerified;
use ESolution\WhatsApp\Traits\NormalizesPhoneNumbers;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ESolution\WhatsApp\Exceptions\WhatsAppApiException;

class WhatsAppService
{
    use NormalizesPhoneNumbers;

    public function __construct(protected array $config) {}

    protected function endpoint(WhatsappAccount $acc, string $path): string
    {
        $base = rtrim($this->config['base_url'] ?? 'https://graph.facebook.com/v23.0', '/');
        return "{$base}/{$acc->phone_number_id}/{$path}";
    }

    public function client(WhatsappAccount $acc)
    {
        return Http::withToken($acc->access_token)
            ->acceptJson()
            ->asJson()
            ->timeout(30);
    }

    public function sendRaw(WhatsappAccount $acc, array $body): array
    {
        $res = $this->client($acc)->post($this->endpoint($acc, 'messages'), $body);
        if (!$res->successful()) {
            $code = $res->json('error.code');
            throw new WhatsAppApiException('WA send failed: ' . $res->body(), $res->status(), is_numeric($code) ? (int) $code : null);
        }
        return $res->json();
    }

    public function sendText(WhatsappAccount $acc, string $to, string $text, ?bool $previewUrl = null): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhone($to),
            'type' => 'text',
            'text' => ['body' => $text, 'preview_url' => (bool)$previewUrl],
        ];
        return $this->sendRaw($acc, $payload);
    }

    public function sendTemplate(WhatsappAccount $acc, string $to, string $templateName, string $lang = 'id_ID', array $components = []): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhone($to),
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $lang],
                'components' => $components,
            ],
        ];
        return $this->sendRaw($acc, $payload);
    }

    public function sendMedia(WhatsappAccount $acc, string $to, string $mediaType, array $mediaPayload): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhone($to),
            'type' => $mediaType,
            $mediaType => $mediaPayload,
        ];
        return $this->sendRaw($acc, $payload);
    }

    public function sendLocation(WhatsappAccount $acc, string $to, float $lat, float $lng, ?string $name = null, ?string $address = null): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhone($to),
            'type' => 'location',
            'location' => [
                'latitude' => $lat,
                'longitude' => $lng,
                'name' => $name,
                'address' => $address,
            ],
        ];
        return $this->sendRaw($acc, $payload);
    }

    public function sendInteractive(WhatsappAccount $acc, string $to, array $interactive): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhone($to),
            'type' => 'interactive',
            'interactive' => $interactive,
        ];
        return $this->sendRaw($acc, $payload);
    }

    public function markAsRead(WhatsappAccount $acc, string $messageId): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
        ];

        $res = $this->client($acc)->post($this->endpoint($acc, 'messages'), $payload);
        if (!$res->successful()) {
            throw new \RuntimeException('WA markAsRead failed: ' . $res->body());
        }
        return $res->json();
    }

    public function sendReaction(WhatsappAccount $acc, string $to, string $messageId, string $emoji): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhone($to),
            'type' => 'reaction',
            'reaction' => [
                'message_id' => $messageId,
                'emoji' => $emoji,
            ],
        ];
        return $this->sendRaw($acc, $payload);
    }

    public function listTemplates(WhatsappAccount $acc, int $limit = 100, ?string $after = null): array
    {
        $url = rtrim($this->config['base_url'], '/') . "/{$acc->waba_id}/message_templates";
        $q = array_filter(['limit' => $limit, 'after' => $after]);
        $res = $this->client($acc)->get($url, $q);
        if (!$res->successful()) throw new \RuntimeException($res->body());
        return $res->json();
    }

    public function createTemplate(WhatsappAccount $acc, array $data): array
    {
        $url = rtrim($this->config['base_url'], '/') . "/{$acc->waba_id}/message_templates";
        $res = $this->client($acc)->post($url, $data);
        if (!$res->successful()) throw new \RuntimeException($res->body());
        return $res->json();
    }

    public function getTemplate(WhatsappAccount $acc, string $templateId): array
    {
        $url = rtrim($this->config['base_url'], '/') . "/{$templateId}";
        $res = $this->client($acc)->get($url);
        if (!$res->successful()) throw new \RuntimeException($res->body());
        return $res->json();
    }

    public function deleteTemplate(WhatsappAccount $acc, string $name, string $language): bool
    {
        $url = rtrim($this->config['base_url'], '/') . "/{$acc->waba_id}/message_templates";
        $res = $this->client($acc)->delete($url, ['name' => $name, 'language' => $language]);
        return $res->successful();
    }

    /**
     * Create a new inbound token (OTP/Voucher/etc).
     * Only a hash is stored; the plain code is on the returned model's `plainToken`.
     *
     * @param array $options [expires_in (min, default 10), length, format (alphanumeric|numeric|uuid)]
     */
    public function createToken(string $phone, string $type = 'otp', array $metadata = [], array $options = []): WhatsappToken
    {
        $phone = $this->normalizePhone($phone);
        $format = $options['format'] ?? 'alphanumeric';
        $length = (int) ($options['length'] ?? ($format === 'numeric' ? 6 : 8));
        $expiresIn = (int) ($options['expires_in'] ?? 10);

        $code = match ($format) {
            'uuid' => (string) Str::uuid(),
            'numeric' => $this->generateNumericToken($length),
            default => $this->generateAlphanumericToken($length),
        };

        // One open token per phone: guesses can only ever be tested against a single code.
        $tenant = isset($options['tenant_id']) ? (string) $options['tenant_id'] : null;
        WhatsappToken::active()->where('phone', $phone)->where(fn ($q) => $tenant === null ? $q->whereNull('tenant_id') : $q->where('tenant_id', $tenant))
            ->update(['expires_at' => now()]);

        $token = WhatsappToken::create([
            'tenant_id' => $tenant,
            'phone' => $phone,
            'token' => WhatsappToken::hashCode($code),
            'type' => $type,
            'metadata' => $metadata,
            'expires_at' => now()->addMinutes($expiresIn),
        ]);
        $token->plainToken = $code;

        return $token;
    }

    /**
     * Verify an inbound message against the phone's open token.
     *
     * Every generated code contains a digit, so only words with a digit can be guesses.
     * Candidates are the whole trimmed message and each word. A message with more than
     * one code-like word never verifies. Any message carrying a code-like word that
     * matches nothing is one failed attempt for the phone; after `tokens.max_attempts`
     * the phone is locked for `tokens.lockout_minutes` (across new tokens too).
     */
    public function consumeToken(string $phone, string $text, ?string $tenantId = null): ?WhatsappToken
    {
        $phone = $this->normalizePhone($phone);
        // A tenant only reaches its own tokens and tenant-less (app-level) ones; never another tenant's.
        $tokens = WhatsappToken::active()->where('phone', $phone)
            ->where(fn ($q) => $q->whereNull('tenant_id')->when($tenantId !== null, fn ($q) => $q->orWhere('tenant_id', $tenantId)))
            ->get();
        if ($tokens->isEmpty()) {
            return null;
        }

        $failKey = "whatsapp:token-failures:{$tenantId}:{$phone}";
        if ((int) Cache::get($failKey, 0) >= (int) config('whatsapp.tokens.max_attempts', 5)) {
            return null;
        }

        $words = array_values(array_unique(array_map('strtoupper',
            preg_split('/[^A-Za-z0-9-]+/', $text, -1, PREG_SPLIT_NO_EMPTY))));
        $codeLike = array_filter($words, fn ($w) => preg_match('/\d/', $w));

        if (count($codeLike) <= 1) {
            $hashes = array_map([WhatsappToken::class, 'hashCode'], array_unique([trim($text), ...$words]));
            foreach ($tokens as $token) {
                foreach ($hashes as $hash) {
                    if (hash_equals($token->token, $hash)) {
                        if (!$token->markAsVerified()) {
                            return null;
                        }
                        Cache::forget($failKey);

                        TokenVerified::dispatch($token);

                        return $token;
                    }
                }
            }
        }

        if ($codeLike) {
            Cache::add($failKey, 0, now()->addMinutes((int) config('whatsapp.tokens.lockout_minutes', 15)));
            Cache::increment($failKey);
        }

        return null;
    }

    protected function generateAlphanumericToken(int $length): string
    {
        // Always include a digit so letter-only words can never be a guess (see consumeToken).
        do {
            $code = Str::upper(Str::random($length)); // random_bytes-backed
        } while (!preg_match('/\d/', $code));

        return $code;
    }

    protected function generateNumericToken(int $length): string
    {
        return str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
    }

    public function getConfig(): array
    {
        return $this->config;
    }
}
