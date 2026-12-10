<?php

namespace App\Console\Commands;

use App\Models\Content;
use App\Services\AuditLogger;
use Illuminate\Console\Command;

/**
 * Rend des fiches publiques (lisibles par l'agent du portfolio) ou privées.
 *
 *   php artisan hub:content:visibility public projet-spark projet-monalisa
 *   php artisan hub:content:visibility private projet-spark
 */
class SetContentVisibility extends Command
{
    protected $signature = 'hub:content:visibility
        {visibility : public ou private}
        {slugs* : Slugs des fiches}';

    protected $description = 'Change la visibilité de fiches (public = lisible par un agent public)';

    public function handle(AuditLogger $audit): int
    {
        $visibility = $this->argument('visibility');
        if (! in_array($visibility, ['public', 'private'], true)) {
            $this->error('Visibilité : public ou private.');

            return self::FAILURE;
        }

        $slugs = array_unique($this->argument('slugs'));
        $contents = Content::query()->whereIn('slug', $slugs)->get();
        // Tout ou rien : un slug mal tapé arrête la commande avant toute modification.
        $missing = array_diff($slugs, $contents->pluck('slug')->all());
        if ($missing) {
            $this->error('Introuvable : '.implode(', ', $missing).' — rien n\'a été modifié.');

            return self::FAILURE;
        }

        foreach ($contents as $content) {
            $content->forceFill(['visibility' => $visibility])->save();
            $audit->record('content.visibility', $content, ['slug' => $content->slug, 'visibility' => $visibility], false);
            $this->line("  {$content->slug} → {$visibility}");
        }

        return self::SUCCESS;
    }
}
