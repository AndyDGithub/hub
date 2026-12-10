<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

/** Liste les tokens d'outil (jamais leur valeur : la base n'en garde que le hash). */
class ListToolTokens extends Command
{
    protected $signature = 'hub:token:list {email? : Seulement les tokens de ce compte}';

    protected $description = 'Liste les tokens d\'outil (id, compte, nom, abilities, dernier usage, expiration)';

    public function handle(): int
    {
        $tokens = PersonalAccessToken::query()
            ->with('tokenable')
            ->when($this->argument('email'), fn ($q, $email) => $q->whereHasMorph('tokenable', '*', fn ($u) => $u->where('email', $email)))
            ->orderBy('id')
            ->get();

        if ($tokens->isEmpty()) {
            $this->info('Aucun token.');

            return self::SUCCESS;
        }

        $this->table(['id', 'compte', 'nom', 'abilities', 'dernier usage', 'expire'], $tokens->map(fn ($t) => [
            $t->id,
            $t->tokenable?->email ?? '(supprimé)',
            $t->name,
            implode(', ', $t->abilities ?? []),
            $t->last_used_at?->toDateTimeString() ?? 'jamais',
            $t->expires_at?->toDateTimeString() ?? 'jamais',
        ]));

        return self::SUCCESS;
    }
}
