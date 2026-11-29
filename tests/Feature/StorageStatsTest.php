<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Household;
use App\Models\Memory;
use App\Models\User;
use App\Support\StorageStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class StorageStatsTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/gm-test-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/app');
        $this->app->useStoragePath($this->storage);
        config(['gratulomat.operators' => ['op@gratulomat.cz']]);
        StorageStats::forget();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    public function test_backoffice_shows_storage_per_event_and_originals(): void
    {
        $e = Event::create(['slug' => 'janinych-60', 'title' => 'Janiných 60', 'recipient_name' => 'Jana', 'event_date' => now()->addMonth(), 'plan' => 'premiera']);
        $h = $e->households()->create(['token' => Household::newToken(), 'label' => 'P', 'names' => ['P']]);
        $m = Memory::create(['event_id' => $e->id, 'household_id' => $h->id, 'authors' => ['P'], 'body' => 'x', 'tags' => []]);
        file_put_contents($m->dir().'/00-a.v.mp4', str_repeat('x', 3 * 1048576));
        file_put_contents($m->dir().'/00-a.mov', str_repeat('x', 2 * 1048576));
        $m->media()->create(['kind' => 'video', 'file' => '00-a.v.mp4', 'original' => '00-a.mov', 'mime' => 'video/mp4', 'bytes' => 3 * 1048576]);

        $stats = StorageStats::get();
        $this->assertSame(5 * 1048576, $stats['events'][$e->id]['bytes']);
        $this->assertSame(2 * 1048576, $stats['originals']);

        $this->actingAs(User::create(['email' => 'op@gratulomat.cz', 'name' => 'op']));
        $this->get('/backoffice/udalosti')->assertOk()->assertSee('Úložiště')->assertSee('5,0 MB')->assertSee('z toho originály 2,0 MB');
        $this->get('/backoffice')->assertOk()->assertSee('Média hostů: <strong>5,0 MB</strong>', false);

        file_put_contents($m->dir().'/01-b.jpg', str_repeat('x', 1048576));
        $this->get('/backoffice/udalosti')->assertSee('5,0 MB'); // z cache
        $this->post('/backoffice/uloziste')->assertRedirect();
        $this->get('/backoffice/udalosti')->assertSee('6,0 MB');
    }
}
