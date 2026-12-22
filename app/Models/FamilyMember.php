<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class FamilyMember extends Model
{
    protected $fillable = ['family_group_id', 'user_id', 'role', 'joined_at'];

    protected $casts = [
        'joined_at' => 'datetime',
    ];

    /**
     * Membres qui ont donné leur accord. Une invitation sans réponse est un membre dont le
     * partage du coffre Famille porte encore le statut « en_entente » (orthographe de la base).
     */
    public function scopeAcceptes(Builder $query): Builder
    {
        return $query->whereNotExists(self::partageEnAttente(...));
    }

    public function scopeInvites(Builder $query): Builder
    {
        return $query->whereExists(self::partageEnAttente(...));
    }

    public function estInvite(): bool
    {
        return static::whereKey($this->getKey())->invites()->exists();
    }

    private static function partageEnAttente(\Illuminate\Database\Query\Builder $q): void
    {
        $q->select(DB::raw('1'))->from('shares_coffre')
            ->whereColumn('shares_coffre.family_group_id', 'family_members.family_group_id')
            ->whereColumn('shares_coffre.destinataire_id', 'family_members.user_id')
            ->where('shares_coffre.statut', 'en_entente');
    }

    public function group()
    {
        return $this->belongsTo(FamilyGroup::class, 'family_group_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
