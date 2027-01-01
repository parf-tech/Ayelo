<?php

namespace App\Filament\Models;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Les migrations sont en SQL brut : les colonnes sont déclarées ici pour l'analyse statique.
 *
 * @property string $id
 * @property string $kind
 * @property string $status
 * @property string $mime_type
 * @property string|null $assigned_to
 * @property Carbon|null $assigned_at
 * @property-read StaffUser|null $assignee
 */
class MediaItem extends AdminRecord
{
    protected $table = 'media';

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'assigned_at' => 'datetime'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'user_id');
    }

    /**
     * Membre du personnel qui a pris le média (verrou : voir MediaAssignment::lockedByOther).
     *
     * @return BelongsTo<StaffUser, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'assigned_to');
    }
}
