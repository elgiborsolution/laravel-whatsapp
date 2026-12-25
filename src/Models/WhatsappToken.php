<?php

namespace ESolution\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class WhatsappToken extends Model
{
    protected $fillable = [
        'phone',
        'token',
        'type',
        'metadata',
        'expires_at',
        'verified_at',
        'attempts',
    ];

    // `token` holds an HMAC of the code, never the code itself.
    protected $hidden = ['token'];

    /** Plain code, only set on the instance returned by WhatsAppService::createToken(). */
    public ?string $plainToken = null;

    public static function hashCode(string $code): string
    {
        return hash_hmac('sha256', strtoupper(trim($code)), (string) config('app.key'));
    }

    protected $casts = [
        'metadata' => 'array',
        'expires_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    /**
     * Scope a query to only include active tokens.
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('verified_at')
            ->where('attempts', '<', (int) config('whatsapp.tokens.max_attempts', 5))
            ->where('expires_at', '>', now());
    }

    /**
     * Mark token as verified.
     */
    public function markAsVerified(): bool
    {
        // Atomic: of two concurrent verifications only one wins (single use).
        $won = static::whereKey($this->getKey())->whereNull('verified_at')->update(['verified_at' => now()]) === 1;
        if ($won) {
            $this->refresh();
        }
        return $won;
    }
}
