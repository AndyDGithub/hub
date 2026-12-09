<?php

namespace App\Console\Commands;

use App\Services\Knowledge\CourseParser;
use App\Services\Knowledge\KnowledgeImporter;
use App\Services\Knowledge\TextExtractor;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Finder\Finder;

/**
 * Importe les cours HES-SO (copie locale de ~/hesso_save). Simulation par défaut.
 *
 *   php artisan hub:courses:import ~/hesso_courses
 *   php artisan hub:courses:import ~/hesso_courses --write
 *
 * Fichiers pris : <Module>/*.{md,pdf} (synthèses, notes) et <Module>/docs/**.{pdf,html,md} (supports).
 * Le reste (code, builds, données) n'est pas du cours et n'est pas parcouru.
 */
class ImportCourses extends Command
{
    protected $signature = 'hub:courses:import
        {root : Dossier contenant un sous-dossier par module}
        {--write : Écrire en base (sinon simulation)}
        {--module=* : Limiter à ces modules}
        {--max-chars=1000000 : Ignorer les textes plus longs}';

    protected $description = 'Importe les cours (synthèses Markdown, PDF, pages HTML) de façon idempotente';

    /** Moins que ça après extraction : PDF scanné (image), il faudrait de l\'OCR. */
    private const MIN_CHARS = 500;

    public function handle(CourseParser $parser, TextExtractor $extractor, KnowledgeImporter $importer): int
    {
        $root = realpath($this->argument('root'));
        if ($root === false || ! is_dir($root)) {
            $this->error('Dossier introuvable : '.$this->argument('root'));

            return self::FAILURE;
        }
        $files = $this->files($root);
        try {
            // pdftotext n'est exigé que s'il y a des PDF à lire.
            if (array_filter($files, fn ($f) => str_ends_with(strtolower($f), '.pdf'))) {
                $extractor->assertAvailable();
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;   // avant toute écriture
        }

        $fiches = [];
        $ignored = [];
        $seen = [];   // empreinte du texte => source : un même fichier copié deux fois n'est importé qu'une fois

        foreach ($files as $relative) {
            $text = $extractor->extract($root.'/'.$relative);
            $length = mb_strlen(trim($text));

            $reason = match (true) {
                $length < self::MIN_CHARS => str_ends_with(strtolower($relative), '.pdf') ? 'pas de texte (scan ? OCR à prévoir)' : 'presque vide',
                $length > (int) $this->option('max-chars') => 'trop long ('.round($length / 1000).' k caractères)',
                default => null,
            };
            if ($reason) {
                $ignored[] = [$relative, $reason];

                continue;
            }

            // pdftotext sépare les pages par un saut de page : leur nombre donne le nombre de pages.
            $pages = str_ends_with(strtolower($relative), '.pdf') ? ['pages' => max(1, substr_count($text, "\f"))] : [];
            $fiche = $parser->parse($relative, $text, $pages);
            $digest = hash('sha256', $fiche['body']);
            if (isset($seen[$digest])) {
                $ignored[] = [$relative, 'doublon de '.$seen[$digest]];

                continue;
            }
            $seen[$digest] = $relative;
            $fiches[] = $fiche;
        }

        $write = (bool) $this->option('write');
        $report = $importer->sync($fiches, $write);

        $byType = array_count_values(array_column($fiches, 'type'));
        ksort($byType);
        $counts = array_count_values(array_column($report, 'action'));

        $this->table(['Action', 'Source', 'Titre'], array_map(
            fn ($r) => [$r['action'].(isset($r['reason']) ? " ({$r['reason']})" : ''), $r['source'], $r['title']],
            array_filter($report, fn ($r) => $r['action'] !== 'unchanged')
        ));
        foreach ($ignored as [$file, $reason]) {
            $this->line("<comment>ignoré</comment> {$file} — {$reason}");
        }
        $this->newLine();
        $this->line('Par type : '.implode(', ', array_map(fn ($t, $n) => "{$t} {$n}", array_keys($byType), $byType)));
        $this->info(sprintf(
            '%s : %d à créer, %d à mettre à jour, %d inchangées, %d sautées (secret possible), %d fichiers ignorés.',
            $write ? 'Import terminé' : 'SIMULATION (ajouter --write pour écrire)',
            $counts['create'] ?? 0, $counts['update'] ?? 0, $counts['unchanged'] ?? 0, $counts['skipped'] ?? 0, count($ignored),
        ));

        return self::SUCCESS;
    }

    /** @return list<string> chemins relatifs à $root, triés (même ordre à chaque exécution → doublons départagés pareil) */
    private function files(string $root): array
    {
        $modules = $this->option('module');
        $files = [];

        foreach ((new Finder)->directories()->in($root)->depth(0)->ignoreDotFiles(true)->sortByName() as $dir) {
            if ($modules && ! in_array($dir->getFilename(), $modules, true)) {
                continue;
            }
            $finder = (new Finder)->files()->in($dir->getPathname())->ignoreDotFiles(true)
                ->name('/\.('.implode('|', TextExtractor::FORMATS).')$/i')
                // Racine du module, ou n'importe où sous docs/ (pas le code des projets ni les builds).
                ->filter(fn ($f) => $f->getRelativePath() === '' || preg_match('~^docs(/|$)~', $f->getRelativePath()))
                ->notName('README.md');

            foreach ($finder as $file) {
                $files[] = $dir->getFilename().'/'.str_replace('\\', '/', $file->getRelativePathname());
            }
        }
        sort($files);

        return $files;
    }
}
