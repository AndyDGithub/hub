<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccountModeration;
use App\Services\UserProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'users' => User::query()
                ->select('id', 'name', 'username', 'email', 'is_banned', 'must_change_password', 'last_login_at', 'created_at')
                ->with('roles:id,name')
                ->orderByDesc('id')
                ->paginate(min(100, max(1, (int) $request->query('per_page', 10)))),
        ]);
    }

    /** Crée un compte avec un mot de passe temporaire (remplace l'ancienne inscription publique). */
    public function store(Request $request, UserProvisioner $provisioner): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['nullable', 'string', 'max:100', 'alpha_dash', 'unique:users,username'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'unique:users,email'],
            // Seuls les rôles que l'appelant peut attribuer passent la validation.
            'role' => ['required', 'string', Rule::in($provisioner->assignableRoles($request->user()))],
        ]);

        [$user, $temporaryPassword] = $provisioner->create($validated, $request->user());

        return response()->json([
            'message' => 'User created. Send the temporary password to the person; it is shown only once.',
            'user' => $user->load('roles:id,name'),
            'temporary_password' => $temporaryPassword,
            'temporary_password_expires_at' => $user->temporary_password_expires_at,
        ], 201);
    }

    /** Bannit un compte : sessions coupées et tokens d'outil supprimés immédiatement. */
    public function ban(Request $request, AccountModeration $moderation, string $id): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $target = User::query()->findOrFail($id);

        try {
            $revoked = $moderation->ban($target, $request->user(), $validated['reason'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['message' => 'User banned', 'tool_tokens_revoked' => $revoked]);
    }

    public function unban(Request $request, AccountModeration $moderation, string $id): JsonResponse
    {
        $target = User::query()->findOrFail($id);

        try {
            $moderation->unban($target, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['message' => 'User unbanned (previous sessions stay revoked)']);
    }
}
