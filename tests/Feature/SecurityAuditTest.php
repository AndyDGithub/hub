<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Content;
use App\Models\User;
use App\Services\JwtService;
use App\Services\PasswordService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function user(string $role, ?string $email = null): User
    {
        $user = User::query()->create([
            'name' => ucfirst($role),
            'email' => $email ?? "{$role}@example.test",
            'password' => app(PasswordService::class)->hash(self::PASSWORD),
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function jwt(User $user): array
    {
        return ['Authorization' => 'Bearer '.app(JwtService::class)->issueToken($user)];
    }

    /** Requête « neuve » : le guard ne garde pas l'utilisateur de la requête précédente. */
    private function fresh(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    private function fiche(string $slug, string $visibility = 'private'): Content
    {
        return Content::query()->create([
            'type' => 'concept', 'title' => "Kubernetes {$slug}", 'slug' => $slug,
            'body' => "Kubernetes orchestre des conteneurs ({$slug}).", 'status' => 'published', 'visibility' => $visibility,
        ]);
    }

    private function mcp(string $token, string $tool, array $arguments)
    {
        return $this->fresh()->postJson('/mcp/hub', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments],
        ], ['Authorization' => "Bearer {$token}"]);
    }

    // --- Sessions -----------------------------------------------------------------

    public function test_password_change_revokes_every_other_session(): void
    {
        $user = $this->user('reader');
        $stolen = $this->jwt($user);
        $current = $this->jwt($user);

        $this->fresh()->postJson('/api/auth/password', [
            'current_password' => self::PASSWORD, 'new_password' => 'another-long-password', 'new_password_confirmation' => 'another-long-password',
        ], $current)->assertOk();

        // Le token « volé » avant le changement ne sert plus, ni pour lire ni pour se renouveler.
        $this->fresh()->getJson('/api/auth/me', $stolen)->assertUnauthorized();
        $this->fresh()->postJson('/api/auth/refresh', [], $stolen)->assertUnauthorized();
        // Une nouvelle connexion fonctionne.
        $this->fresh()->getJson('/api/auth/me', $this->jwt($user->fresh()))->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.password_changed', 'user_id' => $user->id, 'outcome' => 'success']);
    }

    // --- Bannissement ----------------------------------------------------------------

    public function test_admin_ban_cuts_sessions_and_tool_tokens(): void
    {
        $admin = $this->user('admin');
        $target = $this->user('reader');
        $session = $this->jwt($target);
        $tool = $target->createToken('outil', ['knowledge:read'])->plainTextToken;

        $this->fresh()->postJson("/api/users/{$target->id}/ban", ['reason' => 'test'], $this->jwt($admin))
            ->assertOk()->assertJsonPath('tool_tokens_revoked', 1);

        $this->fresh()->getJson('/api/courses', $session)->assertStatus(401);
        $this->mcp($tool, 'search-knowledge', ['query' => 'kubernetes'])->assertUnauthorized();
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.banned', 'auditable_id' => $target->id, 'user_id' => $admin->id]);

        // Débanni : les anciennes sessions restent mortes, il faut se reconnecter.
        $this->fresh()->postJson("/api/users/{$target->id}/unban", [], $this->jwt($admin))->assertOk();
        $this->fresh()->getJson('/api/courses', $session)->assertUnauthorized();
    }

    public function test_maintainer_cannot_ban_an_admin_or_himself(): void
    {
        $maintainer = $this->user('maintainer');
        $admin = $this->user('admin');

        $this->fresh()->postJson("/api/users/{$admin->id}/ban", [], $this->jwt($maintainer))->assertForbidden();
        $this->fresh()->postJson("/api/users/{$maintainer->id}/ban", [], $this->jwt($maintainer))->assertForbidden();
        $this->assertFalse($admin->fresh()->is_banned);
        $this->fresh()->postJson("/api/users/{$admin->id}/ban", [], $this->jwt($this->user('reader')))->assertForbidden();
    }

    // --- Journal d'audit -----------------------------------------------------------------

    public function test_login_attempts_are_logged_without_secrets(): void
    {
        $user = $this->user('reader');

        $this->postJson('/api/auth/login', ['email' => 'inconnu@example.test', 'password' => 'Secret-Tape-Ici'])->assertStatus(422);
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'mauvais-mot-de-passe'])->assertStatus(422);
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertOk();

        $logins = AuditLog::query()->where('action', 'auth.login')->orderBy('id')->get();
        $this->assertSame(['failed', 'failed', 'success'], $logins->pluck('outcome')->all());
        $this->assertSame('unknown_email', $logins[0]->meta['reason']);
        $this->assertSame($user->id, $logins[2]->user_id);

        // Ni mot de passe, ni email inconnu en clair, ni token nulle part dans le journal.
        $dump = AuditLog::query()->get()->toJson();
        foreach (['Secret-Tape-Ici', 'mauvais-mot-de-passe', self::PASSWORD, 'inconnu@example.test', 'Bearer'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    public function test_every_api_call_is_logged_including_reads_and_denials(): void
    {
        $reader = $this->user('reader');

        $this->fresh()->getJson('/api/courses?per_page=5', $this->jwt($reader))->assertOk();
        $this->fresh()->getJson('/api/courses')->assertUnauthorized();
        $this->fresh()->postJson('/api/courses', ['title' => 'x'], $this->jwt($reader))->assertForbidden();

        $read = AuditLog::query()->where('action', 'http.get.api/courses')->where('outcome', 'success')->firstOrFail();
        $this->assertSame($reader->id, $read->user_id);
        $this->assertSame(5, $read->meta['query']['per_page'] + 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'http.get.api/courses', 'outcome' => 'denied', 'user_id' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'http.post.api/courses', 'outcome' => 'denied', 'user_id' => $reader->id]);
    }

    public function test_mcp_calls_are_logged_with_the_tool_name(): void
    {
        $user = $this->user('reader');
        $token = $user->createToken('claude-code', ['knowledge:read'])->plainTextToken;

        $this->mcp($token, 'search-knowledge', ['query' => 'kubernetes'])->assertOk();

        $log = AuditLog::query()->where('action', 'http.post.mcp/hub')->firstOrFail();
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('search-knowledge', $log->meta['mcp']['tool']);
        $this->assertSame('kubernetes', $log->meta['mcp']['query']);
    }

    public function test_only_admin_reads_the_audit_log(): void
    {
        $this->fresh()->getJson('/api/audit-logs', $this->jwt($this->user('maintainer')))->assertForbidden();
        $this->fresh()->getJson('/api/audit-logs?action=http.', $this->jwt($this->user('admin')))
            ->assertOk()->assertJsonStructure(['audit_logs' => ['data']]);
    }

    public function test_prune_keeps_security_events_longer(): void
    {
        $old = now()->subDays(200);
        foreach (['http.get.api/courses' => 'success', 'auth.login' => 'failed', 'http.get.api/docs' => 'denied'] as $action => $outcome) {
            AuditLog::query()->create(['action' => $action, 'outcome' => $outcome])->forceFill(['created_at' => $old])->save();
        }
        AuditLog::query()->create(['action' => 'auth.login'])->forceFill(['created_at' => now()->subDays(400)])->save();

        $this->artisan('hub:audit:prune')->assertSuccessful();

        $this->assertDatabaseMissing('audit_logs', ['action' => 'http.get.api/courses']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'outcome' => 'failed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'http.get.api/docs', 'outcome' => 'denied']);
        $this->assertSame(1, AuditLog::query()->where('action', 'auth.login')->count());
        $this->artisan('hub:audit:prune', ['--days' => 0])->assertFailed();
    }

    // --- Tokens d'outil -------------------------------------------------------------------

    public function test_token_revoke_needs_confirmation_and_is_logged(): void
    {
        $user = $this->user('reader');
        $token = $user->createToken('outil', ['knowledge:read']);
        $id = $token->accessToken->id;

        $this->artisan('hub:token:list')->expectsOutputToContain('outil')->assertSuccessful();
        $this->artisan('hub:token:revoke', ['id' => $id])->expectsConfirmation(
            'Révoquer ces tokens ? Les outils qui les utilisent perdront l\'accès.', 'no'
        )->assertFailed();
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $id]);

        $this->artisan('hub:token:revoke', ['id' => $id, '--force' => true])->assertSuccessful();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'token.revoked', 'auditable_id' => $id]);
        $this->mcp($token->plainTextToken, 'search-knowledge', ['query' => 'x'])->assertUnauthorized();
    }

    // --- Agent public (portfolio) -----------------------------------------------------------

    public function test_public_agent_sees_public_fiches_only(): void
    {
        $this->fiche('prive');
        $this->fiche('publique', 'public');
        $this->artisan('hub:user:create', ['email' => 'portfolio@hub.invalid', '--role' => 'public-agent', '--service' => true])
            ->assertSuccessful();
        $agent = User::query()->where('email', 'portfolio@hub.invalid')->firstOrFail();
        $this->assertFalse($agent->must_change_password);
        $token = $agent->createToken('portfolio', ['knowledge:read'])->plainTextToken;

        // MCP : la fiche privée est introuvable (le filtre de la recherche : KnowledgeSearchTest).
        $this->mcp($token, 'get-fiche', ['slug' => 'prive'])->assertOk()->assertSee('Aucune fiche');
        $this->mcp($token, 'get-fiche', ['slug' => 'publique'])->assertOk()->assertSee('orchestre');

        // Le compte de service ne peut pas se connecter avec un mot de passe.
        $this->postJson('/api/auth/login', ['email' => 'portfolio@hub.invalid', 'password' => self::PASSWORD])->assertStatus(422);
    }

    public function test_agent_role_can_only_read_and_add_fiches(): void
    {
        $fiche = $this->fiche('a');
        $agent = $this->user('agent');
        $token = $agent->createToken('atodo', ['knowledge:read', 'knowledge:write'])->plainTextToken;

        $this->mcp($token, 'get-fiche', ['slug' => 'a'])->assertOk()->assertSee('orchestre');
        $this->mcp($token, 'record-resolution', ['error_message' => 'foo: command not found', 'solution' => 'installer foo'])
            ->assertOk()->assertSee('created');

        $this->fresh()->patchJson("/api/docs/{$fiche->id}", ['title' => 'x'], $this->jwt($agent))->assertForbidden();
        $this->fresh()->deleteJson("/api/docs/{$fiche->id}", [], $this->jwt($agent))->assertForbidden();
        $this->fresh()->getJson('/api/users', $this->jwt($agent))->assertForbidden();
        $this->fresh()->getJson('/api/audit-logs', $this->jwt($agent))->assertForbidden();
    }

    public function test_visibility_command_is_all_or_nothing(): void
    {
        $fiche = $this->fiche('a');

        $this->artisan('hub:content:visibility', ['visibility' => 'public', 'slugs' => ['a', 'faute-de-frappe']])->assertFailed();
        $this->assertSame('private', $fiche->fresh()->visibility);

        $this->artisan('hub:content:visibility', ['visibility' => 'public', 'slugs' => ['a']])->assertSuccessful();
        $this->assertSame('public', $fiche->fresh()->visibility);
        $this->assertDatabaseHas('audit_logs', ['action' => 'content.visibility', 'auditable_id' => $fiche->id]);
    }
}
