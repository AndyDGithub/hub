<?php

namespace App\Services\Knowledge;

use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Lit le texte d'un fichier de cours. PDF : pdftotext (paquet poppler), absent de l'hébergement
 * mutualisé : l'import des cours se lance donc sur un poste qui a le paquet, pas sur o2switch.
 */
class TextExtractor
{
    public const FORMATS = ['md', 'pdf', 'html'];

    public function assertAvailable(): void
    {
        if ((new ExecutableFinder)->find('pdftotext') === null) {
            throw new RuntimeException('pdftotext introuvable : installer poppler (Arch : pacman -S poppler, Debian : apt install poppler-utils).');
        }
    }

    public function extract(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'md' => (string) file_get_contents($path),
            'pdf' => $this->pdf($path),
            'html' => $this->html((string) file_get_contents($path)),
            default => throw new RuntimeException("Format non géré : {$path}"),
        };
    }

    private function pdf(string $path): string
    {
        // Arguments en tableau : aucun shell, un nom de fichier avec espaces ou « ; » ne peut rien injecter.
        $process = new Process(['pdftotext', '-q', '-enc', 'UTF-8', $path, '-']);
        $process->setTimeout(120);   // un PDF corrompu ne bloque pas tout l'import
        $process->run();

        // Code 0 = OK. Sinon le fichier est illisible (chiffré, corrompu) : on renvoie vide, la commande le signalera.
        return $process->isSuccessful() ? $process->getOutput() : '';
    }

    /** Pages Moodle enregistrées : on enlève scripts et styles, puis les balises. */
    private function html(string $html): string
    {
        $html = preg_replace('~<(script|style|noscript)\b.*?</\1>~is', ' ', $html);
        $html = preg_replace('~<(br|/p|/div|/li|/h\d|/tr)\b[^>]*>~i', "\n", $html);

        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
