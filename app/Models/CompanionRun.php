<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanionRun extends Model
{
    use HasUuids;

    protected $fillable = [
        'id',
        'user_id',
        'assignment_id',
        'attempt_id',
        'edition',
        'series',
        'current_step',
        'current_page',
        'phase',
        'state_json',
        'version',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'state_json' => 'array',
            'finished_at' => 'datetime',
            'current_step' => 'integer',
            'current_page' => 'integer',
            'version' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(Assignment::class);
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(Attempt::class);
    }
}
