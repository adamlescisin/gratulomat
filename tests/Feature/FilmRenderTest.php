<?php

namespace Tests\Feature;

use App\Domain\Show\FilmRender;
use App\Mail\FilmReady;
use App\Models\Event;
use App\Models\Household;
use App\Models\Memory;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkerJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FilmRenderTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    private array $auth = ['Authorization' => 'Bearer wt', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/gm-test-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/app');
        $this->app->useStoragePath($this->storage);
        config(['services.worker.token' => 'wt', 'gratulomat.operators' => ['op@gratulomat.cz']]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function event(string $plan = 'premiera'): Event
    {
        $e = Event::create(['slug' => 'janinych-60', 'title' => 'Janiných 60', 'recipient_name' => 'Jana', 'event_date' => now()->addMonth(), 'plan' => $plan]);
        $e->show()->create([]);
        $u = User::create(['email' => 'org@example.cz', 'name' => 'org']);
        $e->organizers()->attach($u->id, ['role' => 'owner']);
        $h = $e->households()->create(['token' => Household::newToken(), 'label' => 'P', 'names' => ['P']]);
        Memory::create(['event_id' => $e->id, 'household_id' => $h->id, 'authors' => ['P'], 'body' => 'Ahoj', 'tags' => [], 'status' => 'visible']);
        $this->actingAs($u);

        return $e;
    }

    private static function mp4(int $kb): string
    {
        return "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41".str_repeat("\x07", $kb * 1024);
    }

    public function test_film_is_hidden_until_enabled_and_needs_premiera(): void
    {
        $this->event('party');
        $this->get('/janinych-60/admin')->assertOk()->assertDontSee('Film MP4');
        Setting::put(FilmRender::ENABLED, true);
        $this->get('/janinych-60/admin')->assertSee('Film MP4')->assertSee('od tarifu Premiéra');
        $this->post('/janinych-60/admin/film')->assertRedirect('/janinych-60/admin#film')->assertSessionHas('film_error');
        $this->assertSame(0, WorkerJob::count());
    }

    public function test_worker_records_film_uploads_in_chunks_and_organizer_downloads_it(): void
    {
        $e = $this->event();
        Setting::put(FilmRender::ENABLED, true);
        $this->get('/janinych-60/admin')->assertSee('Vyrobit film MP4');
        $this->post('/janinych-60/admin/film')->assertRedirect('/janinych-60/admin#film');
        $this->post('/janinych-60/admin/film'); // podruhé nezaloží další úlohu
        $this->assertSame(1, WorkerJob::where('type', 'mp4')->count());
        $this->get('/janinych-60/admin')->assertSee('Ve frontě.');

        // starý worker (bez mp4 v types) úlohu nedostane
        $this->getJson('/api/worker/jobs?types=invoice,video', $this->auth)->assertJsonCount(0, 'data');
        $job = $this->getJson('/api/worker/jobs?types=invoice,credit_note,video,mp4', $this->auth)->json('data.0');
        $this->assertSame('mp4', $job['type']);
        $this->assertSame(FilmRender::chunkMb(), $job['payload']['chunk_mb']);
        $this->assertLessThanOrEqual(90, $job['payload']['chunk_mb']);
        $this->assertSame('rendering', FilmRender::state($e->fresh())['status']);

        $zip = $this->get($job['payload']['package'], $this->auth)->assertOk();
        $this->assertStringContainsString('janinych-60.zip', $zip->headers->get('Content-Disposition'));

        $bytes = self::mp4(300);
        [$a, $b] = [substr($bytes, 0, 200 * 1024), substr($bytes, 200 * 1024)];
        $this->post($job['payload']['chunk'], ['index' => 1, 'chunk' => UploadedFile::fake()->createWithContent('c', $b)], $this->auth)->assertStatus(409);
        $this->post($job['payload']['chunk'], ['index' => 0, 'chunk' => UploadedFile::fake()->createWithContent('c', $a)], $this->auth)->assertOk();
        $this->post($job['payload']['chunk'], ['index' => 1, 'chunk' => UploadedFile::fake()->createWithContent('c', $b)], $this->auth)->assertOk()->assertJson(['bytes' => strlen($bytes)]);

        $this->post("/api/worker/jobs/{$job['id']}/done", ['bytes' => strlen($bytes), 'sha256' => str_repeat('0', 64)], $this->auth)->assertStatus(422);
        $this->post("/api/worker/jobs/{$job['id']}/done", ['bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'duration' => 754.2], $this->auth)->assertOk();

        $state = FilmRender::state($e->fresh());
        $this->assertSame('ready', $state['status']);
        Mail::assertSent(FilmReady::class, fn ($m) => $m->hasTo('org@example.cz'));
        $this->get('/janinych-60/admin')->assertSee('Stáhnout film')->assertSee('12:34');
        $res = $this->get('/janinych-60/admin/film.mp4')->assertOk();
        $this->assertSame($bytes, file_get_contents($res->baseResponse->getFile()->getPathname()));

        // jiný přihlášený (ne organizátor) film nestáhne
        $this->actingAs(User::create(['email' => 'cizi@example.cz', 'name' => 'x']));
        $this->get('/janinych-60/admin/film.mp4')->assertNotFound();
    }

    public function test_film_without_visible_memories_shows_message(): void
    {
        $e = $this->event();
        Setting::put(FilmRender::ENABLED, true);
        $e->memories()->update(['status' => 'hidden']);
        $this->followingRedirects()->post('/janinych-60/admin/film')->assertOk()->assertSee('nemá žádnou zveřejněnou vzpomínku');
        $this->assertSame(0, WorkerJob::count());
    }

    public function test_failed_render_is_retried_once_then_reported(): void
    {
        $e = $this->event();
        $this->actingAs(User::create(['email' => 'op@gratulomat.cz', 'name' => 'op']));
        $this->post('/janinych-60/admin/film')->assertRedirect(); // provozovatel smí i bez zapnutí
        $job = $this->getJson('/api/worker/jobs?types=mp4', $this->auth)->json('data.0');
        $this->postJson("/api/worker/jobs/{$job['id']}/failed", ['error' => 'Záznam nemá zvuk'], $this->auth)->assertOk();
        $this->assertSame('queued', FilmRender::state($e->fresh())['status']);

        WorkerJob::whereKey($job['id'])->update(['updated_at' => now()->subMinutes(11)]);
        $job = $this->getJson('/api/worker/jobs?types=mp4', $this->auth)->json('data.0');
        $this->postJson("/api/worker/jobs/{$job['id']}/failed", ['error' => 'Záznam nemá zvuk'], $this->auth)->assertOk();
        $this->assertSame('failed', FilmRender::state($e->fresh())['status']);
        WorkerJob::whereKey($job['id'])->update(['updated_at' => now()->subMinutes(11)]);
        $this->getJson('/api/worker/jobs?types=mp4', $this->auth)->assertJsonCount(0, 'data');
        $this->get('/janinych-60/admin')->assertSee('Film se nepodařilo vyrobit')->assertSee('Záznam nemá zvuk');
    }
}
