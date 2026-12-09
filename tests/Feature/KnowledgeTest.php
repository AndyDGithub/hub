<?php

namespace Tests\Feature;

use App\Models\Content;
use App\Models\User;
use App\Services\JwtService;
use App\Services\PasswordService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KnowledgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $role): array
    {
        $user = User::query()->create([
            'name' => $role, 'email' => "{$role}@example.test",
            'password' => app(PasswordService::class)->hash('correct-horse-battery'),
        ]);
        $user->assignRole($role);

        return ['Authorization' => 'Bearer '.app(JwtService::class)->issueToken($user)];
    }

    private function fiche(string $title, string $body, string $type = 'concept'): Content
    {
        return Content::query()->create([
            'type' => $type, 'title' => $title, 'slug' => str($title)->slug(), 'body' => $body, 'status' => 'published',
        ]);
    }

    public function test_knowledge_requires_an_account(): void
    {
        $this->getJson('/api/knowledge/search?q=docker')->assertUnauthorized();
        $this->postJson('/api/knowledge/resolutions', ['error_message' => 'x'])->assertUnauthorized();
    }

    public function test_reader_can_search_but_not_record(): void
    {
        $this->postJson('/api/knowledge/resolutions', ['error_message' => 'boom'], $this->as('reader'))->assertForbidden();
    }

    public function test_error_lifecycle_unknown_then_created_then_known(): void
    {
        $headers = $this->as('maintainer');
        $error = "File \"/home/a/app.py\", line 3\nModuleNotFoundError: No module named 'flask_cors'";

        // 1. Inconnue, sans solution : rien n'est écrit.
        $this->postJson('/api/knowledge/resolutions', ['error_message' => $error], $headers)
            ->assertOk()->assertJson(['status' => 'unknown']);
        $this->assertDatabaseCount('resolutions', 0);

        // 2. On fournit la solution : fiche créée.
        $this->postJson('/api/knowledge/resolutions', [
            'error_message' => $error,
            'context' => ['language' => 'python', 'version' => '3.12'],
            'cause' => 'Dépendance absente du venv Passenger.',
            'solution' => 'pip install flask-cors dans le venv de l\'app, puis restart.',
            'tags' => ['python', 'passenger'],
        ], $headers)->assertCreated()->assertJson(['status' => 'created']);

        // 3. Même erreur, autre chemin et autre ligne : reconnue, compteur incrémenté.
        $this->postJson('/api/knowledge/resolutions', [
            'error_message' => "File \"/srv/x/main.py\", line 88\nModuleNotFoundError: No module named 'flask_cors'",
        ], $headers)->assertOk()->assertJson(['status' => 'known'])
            ->assertJsonPath('content.resolution.occurrences', 2);
    }

    public function test_import_is_idempotent_and_skips_secrets(): void
    {
        $dir = sys_get_temp_dir().'/megadoc-test-'.uniqid();
        mkdir($dir);
        file_put_contents("$dir/projet.md", "# Projet X\n\n**Source :** `/x`\n\n".str_repeat('Texte utile. ', 30));
        file_put_contents("$dir/claude-config-summary.md", "# Claude Configuration Summary\n\n".str_repeat('tout ', 100));
        file_put_contents("$dir/fuite.md", "# Notes\n\nOPENAI_API_KEY=sk-proj-abcdefghijklmnopqrstuvwxyz123456\n".str_repeat('a ', 120));

        try {
            $this->artisan('hub:knowledge:import', ['paths' => [$dir]])->assertSuccessful();
            $this->assertDatabaseCount('contents', 0);   // simulation par défaut

            $this->artisan('hub:knowledge:import', ['paths' => [$dir], '--write' => true])->assertSuccessful();
            $this->artisan('hub:knowledge:import', ['paths' => [$dir], '--write' => true])->assertSuccessful();

            $this->assertSame(1, Content::query()->count());
            $this->assertSame('project', Content::query()->first()->type);
            $this->assertDatabaseMissing('contents', ['title' => 'Notes']);
            $this->assertDatabaseMissing('contents', ['title' => 'Claude Configuration Summary']);
        } finally {
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    public function test_import_stops_on_missing_path(): void
    {
        $this->artisan('hub:knowledge:import', ['paths' => ['/nonexistent/megadoc'], '--write' => true])->assertFailed();
    }

    public function test_course_import_tags_module_dedupes_and_honours_reviewed_sources(): void
    {
        $root = sys_get_temp_dir().'/courses-test-'.uniqid();
        mkdir("$root/CloudSys/docs", 0777, true);
        $notes = "# Séance 1\n\n".str_repeat('Les conteneurs isolent les processus avec les namespaces. ', 15);
        file_put_contents("$root/CloudSys/synthese_CloudSys.md", "# Synthèse Cloud\n\n".str_repeat('Kubernetes planifie les pods sur les nœuds. ', 15));
        file_put_contents("$root/CloudSys/2026-03-01_notes.md", $notes);
        file_put_contents("$root/CloudSys/26-03-01_note.md", $notes);   // même texte sous un autre nom
        file_put_contents("$root/CloudSys/docs/demo.html", '<html><script>x()</script><p>'.str_repeat('Exemple de lab : password: mininet123 sur la VM. ', 15).'</p></html>');

        try {
            $this->artisan('hub:courses:import', ['root' => $root, '--write' => true])->assertSuccessful();
            $this->assertSame(2, Content::query()->count());   // doublon ignoré, page HTML sautée (secret)

            config()->set('hub.knowledge.secret_scan_allow', ['hesso/CloudSys/docs/demo.html']);
            $this->artisan('hub:courses:import', ['root' => $root, '--write' => true])->assertSuccessful();

            $this->assertSame(3, Content::query()->count());
            $synthese = Content::query()->where('source', 'hesso/CloudSys/synthese_CloudSys.md')->firstOrFail();
            $this->assertSame('course', $synthese->type);
            $this->assertEqualsCanonicalizing(['cours', 'cloudsys', 'synthese'], $synthese->tags->pluck('name')->all());
            $this->assertSame('CloudSys', $synthese->metadata['module']);
            $this->assertStringNotContainsString('x()', Content::query()->where('source', 'hesso/CloudSys/docs/demo.html')->value('body'));
        } finally {
            (new Filesystem)->deleteDirectory($root);
        }
    }

    public function test_course_import_stops_on_missing_root(): void
    {
        $this->artisan('hub:courses:import', ['root' => '/nonexistent/courses', '--write' => true])->assertFailed();
    }
}
