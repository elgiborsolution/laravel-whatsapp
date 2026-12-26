<?php

namespace ESolution\WhatsApp\Testing;

use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappMessage};
use Illuminate\Support\Str;

/**
 * Builds Meta WhatsApp webhook requests (POST <routes.prefix>/webhook) signed with
 * X-Hub-Signature-256 = sha256=HMAC-SHA256(raw body, whatsapp.app_secret), exactly as Meta does.
 *
 *   WhatsAppWebhook::delivered($message)->send($this)->assertOk();
 *   WhatsAppWebhook::inboundText('628123', 'OTP 123456', $account)->send($this);   // TokenVerified when it matches
 *   WhatsAppWebhook::callPermissionReply('628123', true, $account)->send($this);   // CallPermissionUpdated
 */
class WhatsAppWebhook
{
    protected ?string $secret = null;

    protected bool $signed = true;

    final protected function __construct(protected array $value, protected ?string $phoneNumberId = null) {}

    // ---- delivery statuses ------------------------------------------------------------------

    /** A status update for an outbound message (model with wa_message_id, or a wamid string). */
    public static function status(WhatsappMessage|string $message, string $status, array $extra = []): static
    {
        $isModel = $message instanceof WhatsappMessage;
        $wamid = $isModel ? $message->wa_message_id : $message;
        if (!$wamid) {
            throw new \InvalidArgumentException('Message has no wa_message_id: send it first (e.g. through WhatsAppFake) or use the factory sent() state.');
        }

        $st = ['id' => $wamid, 'status' => $status, 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => $isModel ? $message->to : '6281200000000'];
        if ($status !== 'failed') {
            $st['conversation'] = ['id' => Str::random(32), 'origin' => ['type' => 'utility']];
            $st['pricing'] = ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'utility'];
        }

        $phoneId = $isModel ? WhatsappAccount::whereKey($message->whatsapp_account_id)->value('phone_number_id') : null;

        return new static(['statuses' => [array_replace_recursive($st, $extra)]], $phoneId);
    }

    public static function sent(WhatsappMessage|string $message, array $extra = []): static
    {
        return static::status($message, 'sent', $extra);
    }

    public static function delivered(WhatsappMessage|string $message, array $extra = []): static
    {
        return static::status($message, 'delivered', $extra);
    }

    public static function read(WhatsappMessage|string $message, array $extra = []): static
    {
        return static::status($message, 'read', $extra);
    }

    /** Meta's failed status: errors[0] = {code, title, message, error_data.details}. */
    public static function failed(WhatsappMessage|string $message, int $code = 131026, string $title = 'Message undeliverable', ?string $details = null): static
    {
        return static::status($message, 'failed', ['errors' => [[
            'code' => $code,
            'title' => $title,
            'message' => $title,
            'error_data' => ['details' => $details ?? $title],
        ]]]);
    }

    // ---- inbound messages -------------------------------------------------------------------

    /** An inbound text from $from to $to (account / phone_number_id; default: the app's default account). */
    public static function inboundText(string $from, string $text, WhatsappAccount|string|null $to = null, string $name = 'Test User'): static
    {
        return static::inbound($from, ['type' => 'text', 'text' => ['body' => $text]], $to, $name);
    }

    /** Any inbound message; $message is the type-specific part, e.g. ['type' => 'image', 'image' => [...]]. */
    public static function inbound(string $from, array $message, WhatsappAccount|string|null $to = null, string $name = 'Test User'): static
    {
        $msg = ['from' => $from, 'id' => WhatsAppFake::wamid(), 'timestamp' => (string) now()->getTimestamp()] + $message;

        return new static([
            'contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]],
            'messages' => [$msg],
        ], $to instanceof WhatsappAccount ? $to->phone_number_id : $to);
    }

    /** A reply to a call-permission request (interactive call_permission_reply); dispatches CallPermissionUpdated. */
    public static function callPermissionReply(string $from, bool $accept = true, WhatsappAccount|string|null $to = null, ?int $expiresAt = null, string $source = 'user_action'): static
    {
        return static::inbound($from, ['type' => 'interactive', 'interactive' => ['type' => 'call_permission_reply', 'call_permission_reply' => array_filter([
            'response' => $accept ? 'accept' : 'reject',
            'expiration_timestamp' => $expiresAt === null ? null : (string) $expiresAt,
            'response_source' => $source,
        ], fn ($v) => $v !== null)]], $to);
    }

    // ---- options ----------------------------------------------------------------------------

    /** Sign with this secret instead of config('whatsapp.app_secret') (e.g. a wrong one). */
    public function withSecret(string $secret): static
    {
        $this->secret = $secret;

        return $this;
    }

    /** Send without X-Hub-Signature-256. */
    public function unsigned(): static
    {
        $this->signed = false;

        return $this;
    }

    // ---- output -----------------------------------------------------------------------------

    /** The webhook body as Meta posts it. */
    public function payload(): array
    {
        $phoneId = $this->phoneNumberId
            ?? config('whatsapp.single_account.phone_number_id')
            ?? WhatsappAccount::orderByDesc('is_default')->orderBy('id')->value('phone_number_id')
            ?? '100000000000000';

        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => (string) (WhatsappAccount::where('phone_number_id', $phoneId)->value('waba_id') ?? '100000000000001'),
                'changes' => [[
                    'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => (string) $phoneId]] + $this->value,
                    'field' => 'messages',
                ]],
            ]],
        ];
    }

    /** @return array{method: string, uri: string, body: string, headers: array<string, string>} */
    public function toRequest(): array
    {
        $body = json_encode($this->payload(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        if ($this->signed) {
            $headers['X-Hub-Signature-256'] = 'sha256=' . hash_hmac('sha256', $body, $this->secret ?? (string) config('whatsapp.app_secret'));
        }

        return ['method' => 'POST', 'uri' => '/' . trim((string) config('whatsapp.routes.prefix', 'whatsapp'), '/') . '/webhook', 'body' => $body, 'headers' => $headers];
    }

    /**
     * Post through a Laravel TestCase with the exact signed raw body.
     *
     * @param \Illuminate\Foundation\Testing\TestCase $testCase
     * @return \Illuminate\Testing\TestResponse
     */
    public function send(object $testCase)
    {
        $req = $this->toRequest();
        $server = [];
        foreach ($req['headers'] as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_' . $key] = $value;
        }

        return $testCase->call($req['method'], $req['uri'], [], [], [], $server, $req['body']);
    }
}
