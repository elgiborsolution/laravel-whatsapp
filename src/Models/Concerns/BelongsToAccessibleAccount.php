<?php

namespace ESolution\WhatsApp\Models\Concerns;

use ESolution\WhatsApp\Models\WhatsappAccount;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;

/** Rows of accounts $user may use (whatsapp_account_id is NOT NULL on these tables, so single-account mode adds nothing). */
trait BelongsToAccessibleAccount
{
    public function scopeAccessibleBy(Builder $q, ?Authenticatable $user): Builder
    {
        return $q->whereIn('whatsapp_account_id', WhatsappAccount::accessibleBy($user)->select('id'));
    }
}
