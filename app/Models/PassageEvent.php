<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PassageEvent extends Model
{
    use HasFactory;

    public const TYPE_ENTRY = 'entry';
    public const TYPE_YARD = 'yard';
    public const TYPE_EXIT = 'exit';

    /** @var array<int, string> */
    public const TYPES = [self::TYPE_ENTRY, self::TYPE_YARD, self::TYPE_EXIT];

    protected $fillable = [
        'demande_rdv_id',
        'demande_camion_id',
        'actor_id',
        'terminal_id',
        'type',
        'from_status',
        'to_status',
        'occurred_at',
        'is_derogation',
        'derogation_reason',
        'meta',
        'prev_hash',
        'hash',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
        'is_derogation' => 'boolean',
        'meta' => 'array',
    ];

    public function demande(): BelongsTo
    {
        return $this->belongsTo(DemandeRdv::class, 'demande_rdv_id');
    }

    public function camion(): BelongsTo
    {
        return $this->belongsTo(DemandeCamion::class, 'demande_camion_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function terminal(): BelongsTo
    {
        return $this->belongsTo(Terminal::class);
    }
}
