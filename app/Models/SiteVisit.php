<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/** Page vue anonyme (voir App\Http\Middleware\RecordSiteVisit). */
class SiteVisit extends Model
{
    use MassPrunable;

    /** Durée annoncée dans la politique de confidentialité. */
    public const int RETENTION_MOIS = 25;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['created_at' => 'datetime', 'is_member' => 'boolean'];

    public function prunable(): Builder
    {
        return static::where('created_at', '<=', now()->subMonths(self::RETENTION_MOIS));
    }
}
