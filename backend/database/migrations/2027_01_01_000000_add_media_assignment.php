<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Médias à modérer : attribution (« Prendre ») avec verrou de décision, comme pour les signalements (add_report_assignment).
 * `assigned_to` : membre du personnel qui l'a pris (nul si libre ou si ce membre est supprimé) ; `assigned_at` : début du verrou,
 * qui expire (`admin.assignment_ttl_minutes`). Index partiel : seuls les médias pris y figurent.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
alter table media
  add column if not exists assigned_to uuid references staff_users(id) on delete set null,
  add column if not exists assigned_at timestamptz;
create index if not exists media_assigned_to_idx on media (assigned_to) where assigned_to is not null;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
drop index if exists media_assigned_to_idx;
alter table media drop column if exists assigned_at, drop column if exists assigned_to;
SQL);
    }
};
