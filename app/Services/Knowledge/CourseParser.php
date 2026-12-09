<?php

namespace App\Services\Knowledge;

use Illuminate\Support\Str;

/**
 * Transforme un fichier de cours (déjà converti en texte) en fiche. Ne touche pas à la base.
 *
 * Arborescence attendue (copie de ~/hesso_save) : <Module>/<fichier> et <Module>/docs/…
 * Le premier dossier donne le module, qui devient un tag : on peut chercher « dans CloudSys ».
 *
 * Type choisi d'après le nom du fichier :
 * - synthese*, fiche*, study_notes*, notes_synthese*  → course   (tag « synthese »)
 * - AAAA-MM-JJ_notes, AA-MM-JJ_note                   → note     (tag « notes-de-cours »)
 * - examen, corrigé, série, exercice, quiz, énoncé…   → exercise
 * - texte > 200 000 caractères                        → doc      (livre ou manuel de référence)
 * - le reste (slides, polycopiés)                     → course   (tag « support »)
 */
class CourseParser
{
    /** Au-delà, ce n'est plus un support de cours mais un livre de référence. */
    public const REFERENCE_CHARS = 200_000;

    private const EXERCISE = '~(exam|corr|serie|exo|exercice|exercise|quiz|enonce|solution|questions)~';

    private const SYNTHESIS = '~^(synthese|fiche|study_notes|notes_synthese)~';

    private const DATED_NOTES = '~^\d{2,4}-\d{2}-\d{2}_notes?$~';

    /**
     * @param  string  $relativePath  chemin depuis la racine de la copie, ex. « CloudSys/docs/k8s.pdf »
     * @param  string  $text  contenu en texte (Markdown pour un .md)
     * @return array{source:string, type:string, title:string, excerpt:?string, body:string, tags:list<string>, metadata:array}
     */
    public function parse(string $relativePath, string $text, array $metadata = []): array
    {
        $parts = explode('/', $relativePath);
        $module = $parts[0];
        $extension = Str::lower(pathinfo($relativePath, PATHINFO_EXTENSION));
        $name = pathinfo($relativePath, PATHINFO_FILENAME);
        // Comparaison sans accents ni majuscules : « Série », « serie » et « SERIE » se valent.
        $key = Str::lower(Str::ascii($name));

        [$type, $kind] = match (true) {
            $extension === 'md' && (bool) preg_match(self::SYNTHESIS, $key) => ['course', 'synthese'],
            $extension === 'md' && (bool) preg_match(self::DATED_NOTES, $key) => ['note', 'notes-de-cours'],
            (bool) preg_match(self::EXERCISE, $key) => ['exercise', 'exercice'],
            $extension === 'md' => ['note', 'notes-de-cours'],
            mb_strlen($text) > self::REFERENCE_CHARS => ['doc', 'reference'],
            default => ['course', 'support'],
        };

        $body = $extension === 'md' ? trim($text) : $this->clean($text);

        return [
            // Préfixe « hesso/ » : ne peut pas entrer en collision avec les sources de la megadoc.
            'source' => 'hesso/'.$relativePath,
            'type' => $type,
            'title' => Str::limit($this->title($body, $name, $module, $extension), 250, '…'),
            'excerpt' => $this->excerpt($body, $extension),
            'body' => $body,
            'tags' => ['cours', $module, $kind],
            'metadata' => ['module' => $module, 'path' => $relativePath, 'format' => $extension] + $metadata,
        ];
    }

    /** Texte brut extrait d'un PDF : sauts de page, espaces en fin de ligne, lignes vides en série. */
    public function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');               // octets invalides → remplacés (sinon refus de MariaDB)
        $text = str_replace(["\f", "\r\n", "\r"], ["\n\n", "\n", "\n"], $text);
        $text = preg_replace('~[ \t]+$~m', '', $text);
        $text = preg_replace("~\n{3,}~", "\n\n", $text);

        return trim($text);
    }

    private function title(string $body, string $name, string $module, string $extension): string
    {
        if ($extension === 'md' && preg_match('~^# (.+)$~m', $body, $m)) {
            return trim($m[1]);
        }

        // Le titre interne des PDF est souvent inutilisable (« Microsoft PowerPoint - Pres1 ») : le nom de fichier est plus fiable.
        $readable = trim(preg_replace('~[_\s]+~', ' ', $name));

        return "{$module} · {$readable}";
    }

    private function excerpt(string $body, string $extension): ?string
    {
        foreach (preg_split("~\n\s*\n~", $body) as $paragraph) {
            $line = trim(preg_replace('~\s+~', ' ', $paragraph));
            // Les titres Markdown et les lignes trop courtes (numéros de page, en-têtes de slide) ne résument rien.
            if (mb_strlen($line) < 40 || ($extension === 'md' && preg_match('~^(#|\||```|>|---)~', $line))) {
                continue;
            }

            return Str::limit(str_replace(['**', '`'], '', $line), 280);
        }

        return null;
    }
}
