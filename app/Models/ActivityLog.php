<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    use MassPrunable;

    /** Durée annoncée dans la politique de confidentialité. */
    public const int RETENTION_JOURS = 90;

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'action',
        'description',
        'ip_address',
        'user_agent',
        'metadata',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'metadata'   => 'array',
    ];

    public function prunable(): Builder
    {
        return static::where('created_at', '<=', now()->subDays(self::RETENTION_JOURS));
    }

    /** Efface une adresse courriel du texte des anciennes entrées (suppression de compte). */
    public static function oublierAdresse(string $email): void
    {
        static::where('description', 'like', '%'.$email.'%')->get()
            ->each(fn (self $log) => $log->update(['description' => str_ireplace($email, '[adresse supprimée]', $log->description)]));
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
