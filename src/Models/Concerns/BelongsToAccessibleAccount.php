<?php

namespace ESolution\WhatsApp\Models\Concerns;

use ESolution\WhatsApp\Models\WhatsappAccount;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;

/** Rows whose whatsapp_account_id is an account $user may use (null = the .env single account). */
trait BelongsToAccessibleAccount
{
    public function scopeAccessibleBy(Builder $q, ?Authenticatable $user): Builder
    {
        return $q->where(fn (Builder $q) => $q
            ->whereIn('whatsapp_account_id', WhatsappAccount::accessibleBy($user)->select('id'))
            ->when(config('whatsapp.single_account.enabled'), fn (Builder $q) => $q->orWhereNull('whatsapp_account_id')));
    }
}
