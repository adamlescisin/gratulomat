<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Household;
use App\Models\Media;
use App\Models\User;
use App\Models\WorkerJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class MediaProcessingTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    private array $auth = ['Authorization' => 'Bearer wt'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/gm-test-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/app');
        $this->app->useStoragePath($this->storage);
        config(['gratulomat.site_mode' => 'coming_soon', 'services.worker.token' => 'wt']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /** Minimální soubor, který finfo pozná jako video/mp4. */
    private static function mp4Bytes(): string
    {
        return "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41".str_repeat("\x00", 64);
    }

    private function uploadVideo(): array
    {
        $event = Event::create(['slug' => 'adamovych-50', 'type' => 'narozeniny', 'title' => 'Adamových 50', 'recipient_name' => 'Adam',
            'event_date' => now()->addMonth(), 'collect_until' => now()->addMonth(), 'status' => 'collecting', 'plan' => 'premiera', 'is_test' => true]);
        $event->show()->create([]);
        $h = $event->households()->create(['token' => Household::newToken(), 'label' => 'Petra', 'names' => ['Petra']]);
        $this->get("/adamovych-50/g/{$h->token}");

        $mov = UploadedFile::fake()->createWithContent('a.mov', "\x00\x00\x00\x14ftypqt  \x00\x00\x00\x00qt  ".str_repeat("\x00", 64));
        $res = $this->post('/adamovych-50/api/memories', ['body' => 'Video', 'authors' => ['Petra'], 'files' => [$mov]], ['Accept' => 'application/json'])
            ->assertOk()->json();

        return [$event, $res];
    }

    public function test_uploaded_video_is_queued_converted_by_worker_and_original_replaced(): void
    {
        [$event, $res] = $this->uploadVideo();
        $media = Media::firstOrFail();
        $this->assertSame('queued', $media->processing_status);
        $this->assertSame('video/quicktime', $media->mime);

        // starý worker (bez types) video úlohy nedostane
        $this->getJson('/api/worker/jobs', $this->auth)->assertOk()->assertJsonCount(0, 'data');

        $jobs = $this->getJson('/api/worker/jobs?types=invoice,credit_note,video', $this->auth)->assertOk()->json('data');
        $this->assertCount(1, $jobs);
        $job = $jobs[0];
        $this->assertSame('video', $job['type']);
        $this->assertSame("/api/worker/jobs/{$job['id']}/source", $job['payload']['source']);

        $this->get($job['payload']['source'])->assertUnauthorized();
        $this->get($job['payload']['source'], $this->auth)->assertOk()->assertHeader('Content-Type', 'video/quicktime');

        $dir = $event->mediaDir($res['id']);
        $original = $media->file;
        $this->post("/api/worker/jobs/{$job['id']}/done", [
            'output' => UploadedFile::fake()->createWithContent('out.mp4', self::mp4Bytes()),
            'poster' => UploadedFile::fake()->image('poster.jpg', 640, 360),
            'duration' => 12.4, 'width' => 1920, 'height' => 1080,
        ], $this->auth + ['Accept' => 'application/json'])->assertOk();

        $media->refresh();
        $this->assertSame('ready', $media->processing_status);
        $this->assertSame('video/mp4', $media->mime);
        $this->assertStringEndsWith('.v.mp4', $media->file);
        $this->assertSame(1920, $media->width);
        $this->assertEqualsWithDelta(12.4, $media->duration, 0.01);
        $this->assertFileExists("$dir/{$media->file}");
        $this->assertFileExists("$dir/{$media->thumb}");
        // výchozí nastavení: originál zůstává vedle převedeného souboru
        $this->assertSame($original, $media->original);
        $this->assertFileExists("$dir/$original");
        $this->assertStringContainsString($media->file, file_get_contents("$dir/memory.json"));
        $this->assertSame('done', WorkerJob::find($job['id'])->status);

        // znovu se nezařadí
        $this->artisan('gratulomat:queue-media')->expectsOutput('Zařazeno: 0')->assertSuccessful();
    }

    public function test_backoffice_toggle_deletes_originals_after_conversion(): void
    {
        config(['gratulomat.operators' => ['op@gratulomat.cz']]);
        [$event, $res] = $this->uploadVideo();
        $this->actingAs(User::create(['email' => 'op@gratulomat.cz', 'name' => 'op']));
        $this->get('/backoffice')->assertSee('Originály videí a hlasu po převodu: <strong>ponechat</strong>', false);
        $this->post('/backoffice/media-originaly', ['delete' => 1])->assertRedirect();
        $this->get('/backoffice')->assertSee('<strong>mazat</strong>', false);
        auth()->logout();

        $original = Media::first()->file;
        $job = $this->getJson('/api/worker/jobs?types=video', $this->auth)->json('data.0');
        $this->post("/api/worker/jobs/{$job['id']}/done", ['output' => UploadedFile::fake()->createWithContent('out.mp4', self::mp4Bytes())],
            $this->auth + ['Accept' => 'application/json'])->assertOk();

        $this->assertNull(Media::first()->original);
        $this->assertFileDoesNotExist($event->mediaDir($res['id'])."/$original");
    }

    public function test_stale_failed_job_is_closed_once_media_is_converted(): void
    {
        $this->uploadVideo();
        $media = Media::firstOrFail();
        $old = WorkerJob::firstOrFail();
        $old->update(['status' => 'failed', 'attempts' => 5, 'error' => 'ffmpeg']);
        $media->update(['processing_status' => 'failed']);

        $this->artisan('gratulomat:queue-media --failed')->expectsOutput('Zařazeno: 1')->assertSuccessful();
        $job = $this->getJson('/api/worker/jobs?types=video', $this->auth)->json('data.0');
        $this->assertNotSame($old->id, $job['id']);
        $this->post("/api/worker/jobs/{$job['id']}/done", ['output' => UploadedFile::fake()->createWithContent('out.mp4', self::mp4Bytes())],
            $this->auth + ['Accept' => 'application/json'])->assertOk();

        $this->assertSame('done', $old->fresh()->status);
        $this->assertSame(0, WorkerJob::where('status', 'failed')->count());
    }

    public function test_queue_media_closes_failed_jobs_for_already_converted_media(): void
    {
        $this->uploadVideo();
        WorkerJob::query()->update(['status' => 'failed', 'attempts' => 5]);
        Media::query()->update(['file' => '00-x.v.mp4', 'mime' => 'video/mp4', 'processing_status' => 'ready']);

        $this->artisan('gratulomat:queue-media --failed')
            ->expectsOutput('Uzavřeno starých chybných úloh (médium už převedené nebo smazané): 1')
            ->expectsOutput('Zařazeno: 0')->assertSuccessful();
        $this->assertSame(0, WorkerJob::where('status', 'failed')->count());
    }

    public function test_wrong_output_is_rejected_and_repeated_failure_keeps_original(): void
    {
        $this->uploadVideo();
        $job = $this->getJson('/api/worker/jobs?types=video', $this->auth)->json('data.0');
        $this->post("/api/worker/jobs/{$job['id']}/done", ['output' => UploadedFile::fake()->createWithContent('out.mp4', 'nesmysl')],
            $this->auth + ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame('queued', Media::first()->processing_status);

        WorkerJob::whereKey($job['id'])->update(['attempts' => 5]);
        $this->postJson("/api/worker/jobs/{$job['id']}/failed", ['error' => 'ffmpeg: Invalid data'], $this->auth)->assertOk();
        $this->assertSame('failed', Media::first()->processing_status);
    }

    public function test_result_for_deleted_memory_is_discarded(): void
    {
        [, $res] = $this->uploadVideo();
        $job = $this->getJson('/api/worker/jobs?types=video', $this->auth)->json('data.0');
        $this->deleteJson("/adamovych-50/api/memories/{$res['id']}")->assertOk();

        $this->post("/api/worker/jobs/{$job['id']}/done", ['output' => UploadedFile::fake()->createWithContent('out.mp4', self::mp4Bytes())],
            $this->auth + ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(['discarded' => true], WorkerJob::find($job['id'])->result);
    }
}
