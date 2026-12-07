<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Mfa extends Model
{
    protected $table = 'mfa';

    protected $fillable = [
        'user_id',
        'type',
        'actif',
        'code_hash',
        'code_expire_le',
        'tentatives',
        'totp_secret_chiffre',
        'totp_secret_serveur',
        'codes_recuperation',
        'last_totp_step',
        'active_le',
    ];

    protected $hidden = [
        'code_hash',
        'totp_secret_chiffre',
        'totp_secret_serveur',
        'codes_recuperation',
    ];

    protected $casts = [
        'actif' => 'boolean',
        'code_expire_le' => 'datetime',
        'tentatives' => 'integer',
        'codes_recuperation' => 'array',
        'last_totp_step' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
