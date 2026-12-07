<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Partage d'un seul élément : sa clé propre (IK) chiffrée avec la clé publique
 * du destinataire. Le destinataire ne reçoit jamais la clé du coffre.
 */
class PartageElement extends Model
{
    protected $table = 'partages_elements';

    protected $fillable = [
        'element_id',
        'proprietaire_id',
        'destinataire_id',
        'item_key_encrypted',
        'permission',
        'expire_le',
        'invitation_id',
    ];

    protected $hidden = ['item_key_encrypted'];

    protected function casts(): array
    {
        return ['expire_le' => 'datetime'];
    }

    public function element(): BelongsTo
    {
        return $this->belongsTo(ElementCoffre::class, 'element_id');
    }

    public function proprietaire(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proprietaire_id');
    }

    public function destinataire(): BelongsTo
    {
        return $this->belongsTo(User::class, 'destinataire_id');
    }

    public function scopeActifs(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('expire_le')->orWhere('expire_le', '>', now()));
    }
}
