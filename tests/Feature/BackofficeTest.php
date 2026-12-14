<?php

namespace Tests\Feature;

use App\Http\Controllers\Backoffice\BackofficeController;
use App\Mail\LoginLink;
use App\Models\Event;
use App\Models\Household;
use App\Models\Memory;
use App\Models\Order;
use App\Models\Setting;
use App\Models\TesterCode;
use App\Models\User;
use App\Models\WaitlistEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackofficeTest extends TestCase
{
    use RefreshDatabase;

    private User $op;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        // média testovaných událostí nesmí skončit v repozitáři
        $this->storage = sys_get_temp_dir().'/gm-bo-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/app');
        $this->app->useStoragePath($this->storage);
        config(['gratulomat.site_mode' => 'coming_soon', 'gratulomat.operators' => ['adam@example.com']]);
        $this->op = User::create(['email' => 'adam@example.com', 'name' => 'Adam']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    public function test_only_operators_get_in(): void
    {
        $this->get('/backoffice')->assertRedirect('/prihlaseni');
        $this->actingAs(User::create(['email' => 'cizi@example.com', 'name' => 'X']))->get('/backoffice')->assertNotFound();
        $this->actingAs($this->op)->get('/backoffice')->assertOk()->assertSee('Přehled')->assertSee('Režim webu: Připravujeme');
    }

    public function test_operator_can_request_login_link_without_account(): void
    {
        Mail::fake();
        User::query()->delete();
        $this->post('/prihlaseni', ['email' => 'adam@example.com']);
        Mail::assertSent(LoginLink::class);
        $user = User::where('email', 'adam@example.com')->first();
        $this->get($user->loginLink())->assertRedirect('/backoffice');
    }

    public function test_operator_sees_events_and_can_open_any_event_admin(): void
    {
        $event = Event::create(['slug' => 'adamovych-50', 'title' => 'Adamových 50', 'recipient_name' => 'Adam', 'event_date' => now()->addMonth(), 'is_test' => true]);
        $event->show()->create([]);
        $this->actingAs($this->op)->get('/backoffice/udalosti')->assertOk()->assertSee('Adamových 50')->assertSee('TEST');
        $this->get('/adamovych-50/admin')->assertOk();
        $this->getJson('/adamovych-50/admin/api/state')->assertOk();
    }

    public function test_waitlist_list_export_and_delete(): void
    {
        $w = WaitlistEntry::create(['email' => 'jana@example.cz', 'consent_at' => now()]);
        $this->actingAs($this->op)->get('/backoffice/cekaci-listina')->assertOk()->assertSee('jana@example.cz');
        $csv = $this->get('/backoffice/cekaci-listina.csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('jana@example.cz', $csv);
        $this->delete("/backoffice/cekaci-listina/{$w->id}")->assertRedirect();
        $this->assertSame(0, WaitlistEntry::count());
    }

    public function test_mode_switch_and_launch_requires_checklist_and_confirmation(): void
    {
        $this->actingAs($this->op);
        $this->post('/backoffice/rezim', ['mode' => 'maintenance'])->assertRedirect();
        $this->assertSame('maintenance', Setting::siteMode());

        $this->post('/backoffice/rezim', ['mode' => 'live', 'confirm' => 1])->assertStatus(422);
        $this->post('/backoffice/rezim/kontrola', ['checks' => array_keys(BackofficeController::CHECKS)])->assertRedirect();
        $this->post('/backoffice/rezim', ['mode' => 'live'])->assertStatus(422);
        $this->post('/backoffice/rezim', ['mode' => 'live', 'confirm' => 1])->assertRedirect();
        $this->assertSame('live', Setting::siteMode());
    }

    public function test_tester_codes_are_created_and_revoked(): void
    {
        $this->actingAs($this->op)->post('/backoffice/rezim/kody', ['label' => 'Rodina', 'max_uses' => 5])->assertSessionHas('ok');
        $code = TesterCode::first();
        $this->assertMatchesRegularExpression('/^BETA-[A-Z0-9]{4}$/', $code->code);
        $this->get('/backoffice/rezim')->assertSee($code->code)->assertSee('Rodina');
        $this->delete("/backoffice/rezim/kody/{$code->id}")->assertRedirect();
        $this->assertSame(0, TesterCode::count());
    }

    /** Událost s hostem, vzpomínkou a soubory na disku (pro testy mazání). */
    private function eventWithData(string $slug): Event
    {
        $event = Event::create(['slug' => $slug, 'title' => 'Událost '.$slug, 'recipient_name' => 'Adam', 'event_date' => now()->addMonth(), 'is_test' => true]);
        $event->show()->create([]);
        $h = Household::create(['event_id' => $event->id, 'token' => substr(md5($slug), 0, 32), 'label' => 'Novákovi', 'names' => ['Novákovi']]);
        $m = Memory::create(['id' => (string) Str::uuid(), 'event_id' => $event->id, 'household_id' => $h->id, 'authors' => ['Novákovi'], 'body' => 'Ahoj', 'tags' => []]);
        File::ensureDirectoryExists($event->mediaDir($m->id));
        File::put($event->mediaDir($m->id).'/a.jpg', 'x');

        return $event;
    }

    public function test_operator_deletes_single_event_with_confirmation(): void
    {
        $event = $this->eventWithData('smazat-me');
        $order = Order::create(['number' => 'T-1', 'kind' => 'initial', 'status' => 'fulfilled', 'email' => 'a@example.cz', 'config' => [], 'slug' => 'smazat-me', 'plan' => 'ochutnavka', 'lines' => [], 'total_halere' => 0, 'vat_halere' => 0, 'event_id' => $event->id, 'is_test' => true]);
        $dir = storage_path('app/media/'.$event->id);
        $this->assertDirectoryExists($dir);

        $this->actingAs($this->op)->get('/backoffice/udalosti/smazat-me')->assertOk()->assertSee('Smazat událost');
        $this->delete('/backoffice/udalosti/smazat-me', ['confirm' => 'spatna-adresa'])->assertSessionHasErrors('confirm');
        $this->assertNotNull(Event::find($event->id));

        $this->delete('/backoffice/udalosti/smazat-me', ['confirm' => 'smazat-me'])->assertRedirect('/backoffice/udalosti');
        $this->assertNull(Event::withTrashed()->find($event->id), 'smazáno natrvalo, adresa je volná');
        $this->assertSame(0, Household::count());
        $this->assertSame(0, Memory::count());
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertNotNull($order->fresh(), 'objednávka zůstává pro účetnictví');
        $this->assertNull($order->fresh()->event_id);
        $this->get('/backoffice/udalosti/smazat-me')->assertNotFound();
    }

    public function test_operator_bulk_deletes_selected_events_only(): void
    {
        $a = $this->eventWithData('akce-a');
        $b = $this->eventWithData('akce-b');
        $keep = $this->eventWithData('akce-c');

        $this->actingAs($this->op)->get('/backoffice/udalosti')->assertOk()->assertSee('name="ids[]"', false)->assertSee('Smazat vybrané události');
        $this->delete('/backoffice/udalosti', ['ids' => [$a->id, $b->id]])->assertSessionHasErrors('confirm');
        $this->delete('/backoffice/udalosti', ['confirm' => 'SMAZAT'])->assertSessionHasErrors('ids');
        $this->assertSame(3, Event::count());

        $this->delete('/backoffice/udalosti', ['ids' => [$a->id, $b->id], 'confirm' => 'SMAZAT'])->assertRedirect('/backoffice/udalosti')->assertSessionHas('ok', 'Smazáno událostí: 2.');
        $this->assertSame([$keep->id], Event::pluck('id')->all());
        $this->assertDirectoryDoesNotExist(storage_path('app/media/'.$a->id));
        $this->assertDirectoryExists(storage_path('app/media/'.$keep->id));
    }

    public function test_only_operators_can_delete_events(): void
    {
        $e = $this->eventWithData('chranena');
        $this->actingAs(User::create(['email' => 'cizi@example.com', 'name' => 'X']))->delete('/backoffice/udalosti/chranena', ['confirm' => 'chranena'])->assertNotFound();
        $this->delete('/backoffice/udalosti', ['ids' => [$e->id], 'confirm' => 'SMAZAT'])->assertNotFound();
        $this->assertNotNull(Event::find($e->id));
    }
}
