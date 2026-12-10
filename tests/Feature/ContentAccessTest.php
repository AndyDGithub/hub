<?php

namespace Tests\Feature;

use App\Models\Content;
use App\Models\User;
use App\Services\JwtService;
use App\Services\PasswordService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ContentAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function user(string $role): User
    {
        $user = User::query()->create([
            'name' => ucfirst($role),
            'email' => "{$role}@example.test",
            'password' => app(PasswordService::class)->hash('correct-horse-battery'),
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function auth(User $user): array
    {
        return ['Authorization' => 'Bearer '.app(JwtService::class)->issueToken($user)];
    }

    private function course(string $slug, string $status = 'published', ?User $author = null): Content
    {
        return Content::query()->create([
            'type' => 'course', 'title' => $slug, 'slug' => $slug, 'body' => 'corps '.$slug,
            'status' => $status, 'author_id' => $author?->id,
        ]);
    }

    // --- Rien n'est public ------------------------------------------------------

    public function test_contents_require_a_token(): void
    {
        $this->course('cours-public');

        foreach (['docs', 'courses', 'exercices'] as $prefix) {
            $this->getJson("/api/{$prefix}")->assertUnauthorized();
        }
        $this->getJson('/api/courses/cours-public')->assertUnauthorized();
        $this->getJson('/api/attachments/1/download')->assertUnauthorized();
    }

    /**
     * Filet de sécurité : toute route de l'API (sauf login/refresh) doit exiger une authentification,
     * et toute route hors compte personnel doit exiger une permission précise. Une nouvelle route
     * oubliée fait échouer ce test au lieu d'être publique en production.
     */
    public function test_every_api_route_requires_authentication_and_a_permission(): void
    {
        $public = ['api/auth/login', 'api/auth/refresh'];
        // Routes du compte lui-même : authentifiées, sans permission métier.
        $self = ['api/auth/me', 'api/auth/logout', 'api/auth/password', 'api/me'];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/') || in_array($uri, $public, true)) {
                continue;
            }
            $middleware = $route->gatherMiddleware();

            $this->assertContains('jwt.auth', $middleware, "{$uri} n'exige pas de token.");
            $this->assertContains('not_banned', $middleware, "{$uri} ne vérifie pas le bannissement.");
            if (! in_array($uri, $self, true)) {
                $this->assertNotEmpty(
                    array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'permission:')),
                    "{$uri} n'exige aucune permission."
                );
            }
        }
    }

    // --- Lecture ------------------------------------------------------------------

    public function test_reader_sees_published_only_and_never_the_author_email(): void
    {
        $admin = $this->user('admin');
        $this->course('publie', 'published', $admin);
        $this->course('brouillon', 'draft', $admin);
        $reader = $this->user('reader');

        $list = $this->getJson('/api/courses', $this->auth($reader))->assertOk();
        $this->assertSame(['publie'], array_column($list->json('courses.data'), 'slug'));
        $this->assertArrayNotHasKey('body', $list->json('courses.data.0'));

        $show = $this->getJson('/api/courses/publie', $this->auth($reader))->assertOk();
        $this->assertSame('Admin', $show->json('course.author.name'));
        $this->assertStringNotContainsString('@', $show->getContent(), 'Une adresse email fuit dans la réponse.');

        $this->getJson('/api/courses/brouillon', $this->auth($reader))->assertNotFound();
    }

    public function test_editor_sees_drafts(): void
    {
        $this->course('brouillon', 'draft');

        $this->getJson('/api/courses/brouillon', $this->auth($this->user('maintainer')))->assertOk();
    }

    public function test_page_size_is_capped(): void
    {
        $response = $this->getJson('/api/courses?per_page=100000', $this->auth($this->user('reader')));

        $response->assertOk()->assertJsonPath('courses.per_page', 100);
    }

    // --- Écriture : la permission, pas le rôle --------------------------------------

    public function test_reader_cannot_write(): void
    {
        $course = $this->course('cours');
        $reader = $this->auth($this->user('reader'));

        $this->postJson('/api/courses', ['title' => 'x', 'slug' => 'x', 'status' => 'draft'], $reader)->assertForbidden();
        $this->patchJson("/api/courses/{$course->id}", ['title' => 'y'], $reader)->assertForbidden();
        $this->deleteJson("/api/courses/{$course->id}", [], $reader)->assertForbidden();
    }

    public function test_maintainer_edits_but_cannot_delete(): void
    {
        $course = $this->course('cours');
        $maintainer = $this->user('maintainer');

        $this->patchJson("/api/courses/{$course->id}", ['title' => 'Nouveau'], $this->auth($maintainer))->assertOk();
        // content.delete est réservé à l'admin (avant : la route acceptait le rôle maintainer).
        $this->deleteJson("/api/courses/{$course->id}", [], $this->auth($maintainer))->assertForbidden();
        $this->assertNotSoftDeleted($course);
    }

    public function test_admin_deletes_and_it_is_audited(): void
    {
        $course = $this->course('cours');
        $admin = $this->user('admin');

        $this->deleteJson("/api/courses/{$course->id}", [], $this->auth($admin))->assertOk();

        $this->assertSoftDeleted($course);
        $this->assertDatabaseHas('audit_logs', ['action' => 'course.deleted', 'auditable_id' => $course->id, 'user_id' => $admin->id]);
    }

    // --- Bannissement ------------------------------------------------------------------

    public function test_banned_user_is_refused_everywhere_including_refresh(): void
    {
        $user = $this->user('reader');
        $headers = $this->auth($user);
        $user->forceFill(['is_banned' => true])->save();

        $this->getJson('/api/courses', $headers)->assertForbidden();
        $this->postJson('/api/auth/refresh', [], $headers)->assertForbidden();
        // Le token présenté au refresh est révoqué : même débanni, il ne sert plus.
        $user->forceFill(['is_banned' => false])->save();
        $this->postJson('/api/auth/refresh', [], $headers)->assertUnauthorized();
    }
}
