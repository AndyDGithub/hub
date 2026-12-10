<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;

/**
 * Un outil MCP n'est utilisable que si les DEUX conditions sont vraies :
 * - le compte a une des permissions (rôle Spatie), ex. content.read ;
 * - le token utilisé a l'ability correspondante, ex. knowledge:read.
 * Ainsi un token créé pour lire seulement ne peut jamais écrire, même si le compte est admin.
 */
trait AuthorizesTool
{
    /** Permissions acceptées (le compte doit en avoir au moins une). */
    abstract protected function permissions(): array;

    abstract protected function ability(): string;

    /** Agent public : ne voit que les fiches visibility=public. */
    protected function publicOnly(Request $request): bool
    {
        return ! $request->user()->can('content.read');
    }

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && $user->hasAnyPermission($this->permissions()) && $user->tokenCan($this->ability());
    }
}
