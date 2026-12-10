<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Création de comptes par un admin/maintainer (pas d'inscription publique, cf. ADR-4).
 * Utilisé par l'API (POST /api/users) et par la commande `php artisan hub:user:create`.
 */
class UserProvisioner
{
    public function __construct(
        private readonly PasswordService $passwords,
        private readonly AuditLogger $audit,
    ) {}

    /** Rôles que $creator a le droit d'attribuer (vide si aucun). null = console (tous). */
    public function assignableRoles(?User $creator): array
    {
        $matrix = config('hub.assignable_roles');

        if ($creator === null) {
            return array_values(array_unique(array_merge(...array_values($matrix))));
        }

        $roles = [];
        foreach ($creator->getRoleNames() as $role) {
            $roles = array_merge($roles, $matrix[$role] ?? []);
        }

        return array_values(array_unique($roles));
    }

    /**
     * Crée le compte avec un mot de passe temporaire et renvoie [User, mot de passe en clair].
     * Le mot de passe en clair n'est stocké nulle part : il faut le transmettre tout de suite.
     *
     * Compte de service ($service = true, console seulement) : pour un outil (agent du portfolio, atodo).
     * Son mot de passe est aléatoire et jamais affiché : il ne peut pas se connecter, seulement
     * utiliser les tokens d'outil qu'on lui crée (hub:token:create).
     *
     * @param  array{name: string, email: string, username?: ?string, role: string}  $data
     * @return array{0: User, 1: ?string}
     */
    public function create(array $data, ?User $creator, bool $service = false): array
    {
        // Vérifié ici aussi (pas seulement dans la validation HTTP) pour couvrir la console.
        if (! in_array($data['role'], $this->assignableRoles($creator), true)) {
            throw new InvalidArgumentException("Rôle « {$data['role']} » non attribuable.");
        }

        if ($service && $creator !== null) {
            throw new InvalidArgumentException('Les comptes de service se créent depuis la console.');
        }

        $temporary = $this->passwords->generateTemporary();
        // Service : 64 caractères aléatoires jetés aussitôt, personne ne les connaît.
        $password = $service ? bin2hex(random_bytes(32)) : $temporary;

        // Transaction : pas de compte sans rôle ni sans trace dans le journal d'audit.
        $user = DB::transaction(function () use ($data, $creator, $service, $password) {
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => $data['email'],
                'username' => $data['username'] ?? null,
                'password' => $this->passwords->hash($password),
            ]);
            if (! $service) {
                $user->forceFill([
                    'must_change_password' => true,
                    'temporary_password_expires_at' => now()->addHours((int) config('hub.passwords.temporary_ttl_hours')),
                ])->save();
            }
            $user->assignRole($data['role']);

            $this->audit->record('user.created', $user, ['role' => $data['role'], 'service' => $service], $creator ?? false);

            return $user;
        });

        return [$user, $service ? null : $temporary];
    }
}
