<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Révoque un token d'outil (effet immédiat : il est supprimé de la base).
 *
 *   php artisan hub:token:revoke 3                      (id donné par hub:token:list)
 *   php artisan hub:token:revoke --user=a@b.fr --all    (tous les tokens d'un compte)
 */
class RevokeToolToken extends Command
{
    protected $signature = 'hub:token:revoke
        {id? : Id du token (hub:token:list)}
        {--user= : Email du compte (avec --all)}
        {--all : Tous les tokens du compte --user}
        {--force : Sans demande de confirmation}';

    protected $description = 'Révoque un token d\'outil ou tous ceux d\'un compte';

    public function handle(AuditLogger $audit): int
    {
        $tokens = $this->targets();
        if ($tokens === null) {
            return self::FAILURE;
        }
        if ($tokens->isEmpty()) {
            $this->error('Aucun token correspondant.');

            return self::FAILURE;
        }

        foreach ($tokens as $token) {
            $this->line("  #{$token->id} {$token->name} ({$token->tokenable?->email})");
        }
        // Sans terminal (script), confirm() renvoie false : rien n'est supprimé sans --force.
        if (! $this->option('force') && ! $this->confirm('Révoquer ces tokens ? Les outils qui les utilisent perdront l\'accès.')) {
            $this->warn('Annulé, rien n\'a été révoqué.');

            return self::FAILURE;
        }

        foreach ($tokens as $token) {
            $token->delete();
            $audit->record('token.revoked', $token, ['name' => $token->name, 'owner_id' => $token->tokenable_id], false);
        }
        $this->info(count($tokens).' token(s) révoqué(s).');

        return self::SUCCESS;
    }

    /** null = erreur d'usage déjà affichée. */
    private function targets()
    {
        $id = $this->argument('id');
        $email = $this->option('user');

        if ($id !== null && ($email || $this->option('all'))) {
            $this->error('Donner soit un id, soit --user=… --all, pas les deux.');

            return null;
        }
        if ($id !== null) {
            return PersonalAccessToken::query()->with('tokenable')->whereKey((int) $id)->get();
        }
        if (! $email || ! $this->option('all')) {
            $this->error('Usage : hub:token:revoke <id>  ou  hub:token:revoke --user=<email> --all');

            return null;
        }
        $user = User::query()->where('email', $email)->first();
        if (! $user) {
            $this->error('Compte introuvable.');

            return null;
        }

        return $user->tokens()->with('tokenable')->get();
    }
}
