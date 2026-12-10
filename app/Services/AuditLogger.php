<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Point unique d'écriture du journal d'audit (qui, quoi, sur quoi, résultat, d'où).
 * Ne journalise jamais de secret : les clés sensibles sont masquées et les textes tronqués
 * (OWASP Logging Cheat Sheet : pas de mots de passe, tokens ni identifiants de session).
 */
class AuditLogger
{
    private const SENSITIVE = '~pass|token|secret|authorization|cookie|api[_-]?key|pepper~i';

    private const MAX_STRING = 300;

    /**
     * @param  string  $outcome  success | denied | failed
     * @param  User|null|false  $user  false = anonyme explicite ; null = utilisateur de la requête
     */
    public function record(string $action, ?Model $subject = null, array $meta = [], User|null|false $user = null, string $outcome = 'success'): AuditLog
    {
        // Requête lue à l'appel (pas à la construction) : toujours celle en cours.
        $request = request();
        $user = $user === false ? null : ($user ?? $request->user());
        $console = app()->runningInConsole() && ! app()->runningUnitTests();

        return AuditLog::query()->create([
            'user_id' => $user?->id,
            'action' => $action,
            'outcome' => $outcome,
            'auditable_type' => $subject ? $subject::class : null,
            'auditable_id' => $subject?->getKey(),
            'meta' => $this->clean($meta + ($console ? ['via' => 'console'] : [])) ?: null,
            'ip_address' => $console ? null : $request->ip(),
            'user_agent' => $console ? null : mb_substr((string) $request->userAgent(), 0, 1024),
        ]);
    }

    /** Masque les clés sensibles et tronque les longues valeurs, récursivement. */
    private function clean(array $meta, int $depth = 0): array
    {
        $out = [];
        foreach ($meta as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE, $key)) {
                $out[$key] = '[masqué]';
            } elseif (is_array($value)) {
                $out[$key] = $depth < 3 ? $this->clean($value, $depth + 1) : '[…]';
            } elseif (is_string($value)) {
                $out[$key] = mb_strlen($value) > self::MAX_STRING ? mb_substr($value, 0, self::MAX_STRING).'…' : $value;
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
