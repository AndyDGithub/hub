<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Bannir / débannir un compte. Utilisé par l'API (POST /api/users/{id}/ban) et la console (hub:user:ban).
 * Un ban coupe tout de suite : sessions JWT (session_version) ET tokens d'outil (supprimés).
 */
class AccountModeration
{
    public function __construct(
        private readonly UserProvisioner $provisioner,
        private readonly AuditLogger $audit,
    ) {}

    /** $actor null = console (droits complets). Sinon : jamais soi-même, ni un rôle qu'on ne peut pas attribuer. */
    public function assertCanModerate(?User $actor, User $target): void
    {
        if ($actor === null) {
            return;
        }
        if ($actor->is($target)) {
            throw new InvalidArgumentException('Impossible de modifier son propre bannissement.');
        }
        // Ex. un maintainer ne peut pas bannir un admin ni un autre maintainer.
        $allowed = $this->provisioner->assignableRoles($actor);
        if ($target->getRoleNames()->diff($allowed)->isNotEmpty()) {
            throw new InvalidArgumentException('Ce compte a un rôle que vous ne pouvez pas gérer.');
        }
    }

    public function ban(User $target, ?User $actor, ?string $reason = null): int
    {
        $this->assertCanModerate($actor, $target);

        // Transaction : pas de ban sans trace, pas de trace sans ban.
        return DB::transaction(function () use ($target, $actor, $reason) {
            $target->forceFill(['is_banned' => true, 'session_version' => $target->session_version + 1])->save();
            $revoked = $target->tokens()->delete();
            $this->audit->record('user.banned', $target, ['reason' => $reason, 'tool_tokens_revoked' => $revoked], $actor ?? false);

            return $revoked;
        });
    }

    public function unban(User $target, ?User $actor): void
    {
        $this->assertCanModerate($actor, $target);

        DB::transaction(function () use ($target, $actor) {
            // Les anciennes sessions restent invalides (session_version inchangée) : il faut se reconnecter.
            $target->forceFill(['is_banned' => false])->save();
            $this->audit->record('user.unbanned', $target, [], $actor ?? false);
        });
    }
}
