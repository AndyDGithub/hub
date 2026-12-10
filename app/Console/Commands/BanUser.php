<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AccountModeration;
use Illuminate\Console\Command;

/**
 *   php artisan hub:user:ban alice@example.fr --reason="partage de compte"
 *   php artisan hub:user:ban alice@example.fr --unban
 */
class BanUser extends Command
{
    protected $signature = 'hub:user:ban
        {email : Compte visé}
        {--unban : Lever le bannissement}
        {--reason= : Motif (gardé dans le journal d\'audit)}';

    protected $description = 'Bannit un compte (coupe ses sessions et supprime ses tokens d\'outil) ou lève le ban';

    public function handle(AccountModeration $moderation): int
    {
        $user = User::query()->where('email', $this->argument('email'))->first();
        if (! $user) {
            $this->error('Compte introuvable.');

            return self::FAILURE;
        }

        if ($this->option('unban')) {
            $moderation->unban($user, actor: null);
            $this->info("Ban levé pour {$user->email} (il doit se reconnecter).");

            return self::SUCCESS;
        }

        $revoked = $moderation->ban($user, actor: null, reason: $this->option('reason'));
        $this->info("{$user->email} banni : sessions coupées, {$revoked} token(s) d'outil supprimé(s).");

        return self::SUCCESS;
    }
}
