<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Services\AuditLogger;
use Illuminate\Console\Command;

/**
 * Supprime les entrées du journal plus anciennes que N jours (planifié chaque jour, routes/console.php).
 * Les événements de sécurité (auth.*, user.*, token.*, refus) sont gardés plus longtemps que les lectures.
 */
class PruneAuditLogs extends Command
{
    protected $signature = 'hub:audit:prune
        {--days=90 : Durée de conservation des lectures et appels ordinaires}
        {--security-days=365 : Durée de conservation des événements de sécurité}';

    protected $description = 'Purge les anciennes entrées du journal d\'audit';

    public function handle(AuditLogger $audit): int
    {
        $days = (int) $this->option('days');
        $securityDays = (int) $this->option('security-days');
        // Garde-fou : une valeur absurde (0, négative) effacerait tout le journal.
        if ($days < 7 || $securityDays < $days) {
            $this->error('--days doit valoir au moins 7 et --security-days au moins --days.');

            return self::FAILURE;
        }

        $security = fn ($q) => $q->where('outcome', '!=', 'success')
            ->orWhere('action', 'like', 'auth.%')->orWhere('action', 'like', 'user.%')->orWhere('action', 'like', 'token.%');

        $ordinary = AuditLog::query()->where('created_at', '<', now()->subDays($days))->whereNot($security)->delete();
        $old = AuditLog::query()->where('created_at', '<', now()->subDays($securityDays))->delete();

        // La purge elle-même laisse une trace.
        $audit->record('audit.pruned', meta: ['deleted' => $ordinary + $old, 'days' => $days, 'security_days' => $securityDays], user: false);
        $this->info(($ordinary + $old).' entrée(s) supprimée(s).');

        return self::SUCCESS;
    }
}
