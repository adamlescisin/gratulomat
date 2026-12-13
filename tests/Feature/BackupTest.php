<?php

namespace Tests\Feature;

use App\Domain\Backup\BackupService;
use App\Models\Event;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    private array $auth = ['Authorization' => 'Bearer wt'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/gm-test-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/app/media/e1/m1');
        File::ensureDirectoryExists($this->storage.'/app/renders/e1');
        $this->app->useStoragePath($this->storage);
        file_put_contents($this->storage.'/app/media/e1/m1/00-a.jpg', 'JPEG');
        file_put_contents($this->storage.'/app/renders/e1/film.mp4', 'MP4');
        file_put_contents($this->storage.'/secret.txt', 'tajne');
        config(['services.worker.token' => 'wt', 'gratulomat.operators' => ['op@gratulomat.cz']]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    public function test_worker_downloads_database_dump_and_files(): void
    {
        Event::create(['slug' => 'zaloha-test', 'title' => 'Zálohová „událost“', 'recipient_name' => 'X', 'plan' => 'party']);
        $this->get('/api/worker/backup/database')->assertUnauthorized();

        $res = $this->get('/api/worker/backup/database', $this->auth)->assertOk();
        $sql = gzdecode(file_get_contents($res->baseResponse->getFile()->getPathname()));
        $this->assertStringContainsString('CREATE TABLE', $sql);
        $this->assertStringContainsString('Zálohová „událost“', $sql);

        $files = $this->getJson('/api/worker/backup/manifest', $this->auth)->assertOk()->json('data');
        $this->assertSame(['media/e1/m1/00-a.jpg'], array_column($files, 'path')); // filmy (renders) ne
        $this->assertSame(4, $files[0]['size']);

        $this->get('/api/worker/backup/file?path=media/e1/m1/00-a.jpg', $this->auth)->assertOk();
        foreach (['../secret.txt', 'media/../../secret.txt', 'renders/e1/film.mp4', '/etc/passwd', 'media/e1'] as $bad) {
            $this->get('/api/worker/backup/file?path='.rawurlencode($bad), $this->auth)->assertNotFound();
        }
    }

    public function test_backup_report_is_shown_in_backoffice(): void
    {
        $this->actingAs(User::create(['email' => 'op@gratulomat.cz', 'name' => 'op']));
        $this->get('/backoffice')->assertSee('Záloha na Mac Mini')->assertSee('zatím žádná');

        auth()->logout();
        $this->postJson('/api/worker/backup/report', ['ok' => '1', 'db_bytes' => '2097152', 'files' => '120', 'files_bytes' => '524288000', 'downloaded' => '7'], $this->auth)->assertOk();
        $this->actingAs(User::where('email', 'op@gratulomat.cz')->first());
        $this->get('/backoffice')->assertSee('v pořádku')->assertSee('databáze 2,0 MB')->assertSee('nově staženo 7');

        $this->postJson('/api/worker/backup/report', ['ok' => '0', 'error' => 'HTTP 500'], $this->auth)->assertOk();
        $this->assertFalse(Setting::get(BackupService::STATUS)['ok']);
        $this->get('/backoffice')->assertSee('selhala')->assertSee('HTTP 500');
    }
}
