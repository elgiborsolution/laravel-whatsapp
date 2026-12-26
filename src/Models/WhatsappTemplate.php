<?php

namespace ESolution\WhatsApp\Models;

use ESolution\WhatsApp\Models\Concerns\BelongsToAccessibleAccount;
use Illuminate\Database\Eloquent\Model;

class WhatsappTemplate extends Model
{
    use BelongsToAccessibleAccount;

    protected $fillable = ['whatsapp_account_id','name','language','category','status','components'];
    protected $casts = ['components' => 'array'];
}
