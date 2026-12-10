<?php

namespace App\Http\Controllers;

use App\Models\Content;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD commun aux contenus (docs, cours, exercices) : une seule implémentation des règles d'accès.
 * Les permissions sont vérifiées par les routes (permission:content.*) ; ici on applique en plus
 * la visibilité par fiche : brouillons et archives réservés à qui peut modifier le contenu.
 */
abstract class ContentController extends Controller
{
    /** Valeur de contents.type gérée par ce contrôleur. */
    abstract protected function type(): string;

    /** Clés JSON des réponses : [liste, élément], ex. ['docs', 'doc']. */
    abstract protected function keys(): array;

    // Jamais l'email de l'auteur : seul son nom est utile au lecteur.
    private const AUTHOR = 'author:id,name';

    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->query('per_page', 10)));

        // La liste n'envoie pas le corps des fiches (jusqu'à 1 Mo chacune) : GET /{slug} pour le lire.
        $query = $this->visible($request)
            ->select(['id', 'type', 'title', 'slug', 'excerpt', 'url', 'status', 'visibility', 'author_id', 'published_at', 'created_at', 'updated_at'])
            ->with(self::AUTHOR)
            ->latest('published_at')
            ->latest('id');

        return response()->json([$this->keys()[0] => $query->paginate($perPage)]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $content = $this->visible($request)
            ->where('slug', $slug)
            ->with([self::AUTHOR, 'attachments:id,content_id,filename,mime_type,size,created_at'])
            ->firstOrFail();

        return response()->json([$this->keys()[1] => $content]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', Rule::unique('contents', 'slug')],
            'excerpt' => ['nullable', 'string'],
            'body' => ['nullable', 'string'],
            'url' => ['nullable', 'url', 'max:2048'],
            'status' => ['required', Rule::in(['draft', 'published', 'archived'])],
            'visibility' => ['sometimes', Rule::in(['private', 'public'])],
        ]);

        $content = Content::query()->create([
            ...$validated,
            'type' => $this->type(),
            'author_id' => $request->user()->id,
            'published_at' => $validated['status'] === 'published' ? now() : null,
        ]);

        $this->audit($request, 'created', $content, ['slug' => $content->slug]);

        return response()->json([$this->keys()[1] => $content], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $content = Content::query()->where('type', $this->type())->findOrFail($id);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', 'alpha_dash', Rule::unique('contents', 'slug')->ignore($content->id)],
            'excerpt' => ['nullable', 'string'],
            'body' => ['nullable', 'string'],
            'url' => ['nullable', 'url', 'max:2048'],
            'status' => ['sometimes', 'required', Rule::in(['draft', 'published', 'archived'])],
            'visibility' => ['sometimes', Rule::in(['private', 'public'])],
        ]);

        if (($validated['status'] ?? null) === 'published' && ! $content->published_at) {
            $validated['published_at'] = now();
        }

        $content->update($validated);

        // Seuls les noms des champs changés (pas le texte) ; la visibilité, elle, est notée en clair.
        $this->audit($request, 'updated', $content, ['changes' => array_keys($validated), 'visibility' => $validated['visibility'] ?? null]);

        return response()->json([$this->keys()[1] => $content->fresh()]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $content = Content::query()->where('type', $this->type())->findOrFail($id);
        $content->delete();

        $this->audit($request, 'deleted', $content, ['slug' => $content->slug]);

        return response()->json(['message' => ucfirst($this->type()).' deleted']);
    }

    /** Fiches de ce type que l'appelant a le droit de voir. */
    private function visible(Request $request): Builder
    {
        $query = Content::query()->where('type', $this->type());

        // Un lecteur ne voit que le publié ; un éditeur voit aussi brouillons et archives.
        if (! $request->user()->can('content.update')) {
            $query->where('status', 'published');
        }

        return $query;
    }

    private function audit(Request $request, string $verb, Content $content, array $meta = []): void
    {
        app(AuditLogger::class)->record($this->type().'.'.$verb, $content, $meta);
    }
}
