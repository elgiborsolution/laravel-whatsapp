<?php

namespace ESolution\WhatsApp\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use ESolution\WhatsApp\Database\Factories\WhatsappAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class WhatsappAccount extends Model
{
    use HasFactory;

    protected static function newFactory(): WhatsappAccountFactory
    {
        return WhatsappAccountFactory::new();
    }

    protected $fillable = ['name', 'waba_id', 'phone_number_id', 'access_token', 'is_default', 'meta', 'webhook_forward_url', 'tenant_id'];
    protected $casts = ['meta' => 'array', 'is_default' => 'boolean'];
    protected $hidden = ['access_token'];

    public static function resolve(?int $id = null): self
    {
        if ($id) return static::findOrFail($id);

        return static::singleAccount()
            ?? static::where('is_default', true)->first()
            ?? static::query()->firstOrFail();
    }

    /** Like resolve(), but only among accounts $user may use (404 otherwise). */
    public static function resolveFor(?Authenticatable $user, ?int $id = null): self
    {
        if ($id) return static::accessibleBy($user)->findOrFail($id);

        return static::singleAccount()
            ?? static::accessibleBy($user)->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    }

    /**
     * Accounts of the user's tenant; unowned accounts (tenant_id null) only with the accounts_manage
     * permission. Manage never crosses tenants.
     */
    public function scopeAccessibleBy(Builder $q, ?Authenticatable $user): Builder
    {
        $tenant = static::tenantOf($user);
        $manage = $user && Gate::forUser($user)->allows(config('whatsapp.permissions.accounts_manage', 'WhatsApp.Accounts.Manage'));

        return $q->where(function (Builder $q) use ($tenant, $manage) {
            $q->whereRaw('1 = 0');
            if ($tenant !== null) $q->orWhere('tenant_id', $tenant);
            if ($manage) $q->orWhereNull('tenant_id');
        });
    }

    /** {account} route parameters only resolve to accounts the authenticated user may use. */
    public function resolveRouteBinding($value, $field = null)
    {
        return static::accessibleBy(auth()->user())->where($field ?? $this->getRouteKeyName(), $value)->first();
    }

    /** Phone-number routes only act on the account's own number (a shared provider token could reach others). */
    public function ownsPhoneNumber(string $phoneNumberId): bool
    {
        return $this->phone_number_id !== null && hash_equals((string) $this->phone_number_id, $phoneNumberId);
    }

    public static function tenantOf(?Authenticatable $user): ?string
    {
        $tenant = $user ? data_get($user, config('whatsapp.tenant_attribute', 'tenant_id')) : null;

        // Cast: tenant_id is a string column; an int binding fails on pgsql.
        return $tenant === null || $tenant === '' ? null : (string) $tenant;
    }

    /** The .env single account: the app's only account, usable by anyone holding the route permission. */
    protected static function singleAccount(): ?self
    {
        $cfg = config('whatsapp.single_account');
        if (!($cfg['enabled'] ?? false) || !($cfg['phone_number_id'] ?? null)) return null;

        $m = new static([
            'name' => $cfg['name'] ?? 'default',
            'phone_number_id' => $cfg['phone_number_id'],
            'access_token' => $cfg['access_token'],
            'waba_id' => $cfg['waba_id'] ?? null,
            'is_default' => true,
        ]);
        $m->id = 0;
        $m->exists = false;
        return $m;
    }
}
