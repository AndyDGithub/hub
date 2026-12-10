<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Journalise chaque appel à l'API et au MCP : lectures comprises, refus (401/403) compris.
 * Une ligne par requête : route, paramètres utiles (jamais le corps ni les en-têtes), statut, durée.
 * Les événements métier (connexion, ban, token…) sont journalisés en plus, là où ils ont lieu.
 */
class AuditRequest
{
    /** Paramètres de requête conservés (les autres : seulement leur nom). */
    private const KEPT_QUERY = ['q', 'type', 'limit', 'page', 'per_page'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);
        $response = $next($request);

        try {
            $status = $response->getStatusCode();
            $this->audit->record(
                $this->action($request),
                meta: array_filter([
                    'route' => $request->route()?->uri() ?? $request->path(),
                    'params' => $request->route()?->parameters() ?: null,
                    'query' => $this->query($request) ?: null,
                    'mcp' => $request->is('mcp/*') ? $this->mcp($request) : null,
                    'status' => $status,
                    'ms' => (int) round((microtime(true) - $start) * 1000),
                ], fn ($v) => $v !== null),
                outcome: match (true) {
                    $status === 401, $status === 403 => 'denied',
                    $status >= 400 => 'failed',
                    default => 'success',
                },
            );
        } catch (Throwable $e) {
            // Le journal ne doit pas casser une réponse déjà calculée, mais l'échec ne passe pas inaperçu.
            Log::error('Audit log write failed', ['action' => $request->method().' '.$request->path(), 'error' => $e->getMessage()]);
        }

        return $response;
    }

    /** ex. « GET api/courses/{slug} » → « http.get.api/courses/{slug} ». */
    private function action(Request $request): string
    {
        return 'http.'.strtolower($request->method()).'.'.($request->route()?->uri() ?? 'unmatched');
    }

    private function query(Request $request): array
    {
        $out = [];
        foreach ($request->query() as $key => $value) {
            $out[$key] = in_array($key, self::KEPT_QUERY, true) && is_scalar($value) ? $value : '…';
        }

        return $out;
    }

    /** Méthode JSON-RPC et outil appelé ; des arguments, seuls query et slug sont gardés. */
    private function mcp(Request $request): array
    {
        $params = (array) $request->input('params', []);
        $arguments = (array) ($params['arguments'] ?? []);

        return array_filter([
            'method' => $request->input('method'),
            'tool' => $params['name'] ?? null,
            'query' => $arguments['query'] ?? null,
            'slug' => $arguments['slug'] ?? null,
            'arguments' => $arguments ? array_keys($arguments) : null,
        ], fn ($v) => $v !== null && $v !== []);
    }
}
