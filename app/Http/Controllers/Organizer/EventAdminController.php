<?php

namespace App\Http\Controllers\Organizer;

use App\Domain\Guest\EventRules;
use App\Domain\Guest\GuestImport;
use App\Domain\Guest\MemoryPresenter;
use App\Domain\Guest\Themes;
use App\Domain\Orders\StripeGateway;
use App\Domain\Orders\UpgradeService;
use App\Domain\Show\FilmRender;
use App\Domain\Show\OfflinePackage;
use App\Http\Controllers\Controller;
use App\Mail\RecipientHandover;
use App\Models\Event;
use App\Models\Household;
use App\Models\MusicTrack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Administrace organizátora: /{slug}/admin (specifikace „Administrace organizátora“). */
class EventAdminController extends Controller
{
    public function page(Event $event)
    {
        return view('organizer.admin', ['event' => $event]);
    }

    public function state(Event $event): JsonResponse
    {
        $counts = $event->memories()->selectRaw('household_id, count(*) as n')->groupBy('household_id')->pluck('n', 'household_id');

        return response()->json([
            'event' => [
                'slug' => $event->slug, 'title' => $event->title, 'type' => $event->type, 'plan' => $event->plan,
                'celebrant' => $event->recipient_name, 'funeral' => $event->isFuneral(),
                'event_date' => $event->event_date?->toIso8601String(),
                'collect_until' => $event->collect_until?->toIso8601String(),
                'archive_until' => $event->archive_until?->toDateString(),
                'guest_limit' => $event->limit('guests'),
                'invite_text' => $event->setting('invite_text') ?: $this->defaultInvite($event),
                'game_available' => EventRules::has($event, 'game'),
                'offline_available' => EventRules::has($event, 'offline'),
                'import_available' => EventRules::has($event, 'import'),
                'reminders_available' => EventRules::has($event, 'reminders'), 'reminders' => (bool) $event->setting('reminders', true),
                'finale_title' => $event->setting('finale_title'), 'finale_default' => $event->defaultFinaleTitle(),
                'plan' => $event->plan, 'plan_name' => config("gratulomat.plans.{$event->plan}.name"), 'is_archived' => $event->isArchived(),
                'purged' => $event->status === 'purged', 'upgrade_plans' => collect(config('gratulomat.plans'))
                    ->filter(fn ($p, $k) => array_search($k, array_keys(config('gratulomat.plans')), true) >= array_search($event->plan, array_keys(config('gratulomat.plans')), true) && ! ($p['inquiry'] ?? false))
                    ->map(fn ($p, $k) => ['key' => $k, 'name' => $p['name'], 'price' => $p['price'], 'guests' => $p['guests']])->values(),
                'theme' => $event->themeKey(), 'mode' => $event->themeMode(), 'themes' => Themes::forEvent($event),
                'anon_available' => EventRules::has($event, 'anonymous_link'),
                'anon_link' => EventRules::has($event, 'anonymous_link') && $event->setting('anon_token') ? route('event.anon', [$event, $event->setting('anon_token')]) : null,
            ],
            'show' => [
                'public_from' => $event->show?->public_from?->toIso8601String(),
                'is_public' => $event->showPublic(),
                'auto_share' => (bool) $event->setting('auto_share'),
                'handover' => ($h = $event->handover()) ? [
                    'url' => $event->handoverUrl(), 'email' => $h['email'] ?? null, 'message' => $h['message'] ?? null,
                    'created_at' => $h['created_at'] ?? null, 'sent_at' => $h['sent_at'] ?? null, 'opened_at' => $h['opened_at'] ?? null,
                ] : null,
                'timeline' => $event->timeline(),
                'decades' => (bool) $event->setting('decades', true),
                'wall_open_at' => $event->setting('wall_open_at'),
                'wall_opens_at' => $event->wallOpensAt()->toIso8601String(),
                'auto_share_at' => ($event->collect_until ?? $event->event_date)?->toIso8601String(),
                'game_enabled' => (bool) $event->show?->game_enabled,
                'music_track_id' => $event->show?->music_track_id,
            ],
            // knihovna podkresů (jen skladby v nabídce); doporučené štítky podle vzhledu a typu události
            'music' => [
                'recommended' => MusicTrack::recommendedTags($event),
                'tracks' => MusicTrack::where('active', true)->orderBy('title')->get()->map(fn (MusicTrack $t) => [
                    'id' => $t->id, 'title' => $t->title, 'artist' => $t->artist, 'tags' => $t->tags ?? [],
                    'duration' => $t->durationLabel(), 'url' => $t->url(),
                ])->values(),
            ],
            'households' => $event->households()->orderBy('label')->get()->map(fn (Household $h) => [
                'id' => $h->id, 'label' => $h->label, 'source' => $h->source, 'email' => $h->email,
                'mail_status' => self::mailStatus($h), 'mail_error' => $h->mail_error, 'names' => $h->names, 'relation' => $h->relation,
                'last_seen' => $h->last_seen_at?->toIso8601String(), 'memories' => (int) ($counts[$h->id] ?? 0),
                'link' => $h->link(),
            ]),
            'memories' => MemoryPresenter::all($event, true),
            'media_base' => url($event->slug.'/m'),
        ]);
    }

    /** Navýšení tarifu a doplňky: cena (vždy ze serveru). */
    public function upgradeQuote(Request $request, Event $event, UpgradeService $upgrades): JsonResponse
    {
        return response()->json($upgrades->quote($event, $request->only(['plan', 'guest_packs', 'archive_years', 'photobook'])));
    }

    /** Navýšení tarifu: objednávka a platba přes Stripe. */
    public function upgrade(Request $request, Event $event, UpgradeService $upgrades, StripeGateway $stripe): JsonResponse
    {
        try {
            $order = $upgrades->createOrder($event, $request->user()->email, $request->only(['plan', 'guest_packs', 'archive_years', 'photobook']), UpgradeService::isTest($event));
            $session = $stripe->createCheckout($order);
            $order->update(['stripe_session_id' => $session['id']]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('Navýšení: platbu se nepodařilo zahájit: '.$e->getMessage(), ['event' => $event->slug]);

            return response()->json(['error' => 'Platbu se teď nepodařilo zahájit. Zkuste to prosím za chvíli.'], 502);
        }

        return response()->json(['url' => $session['url']]);
    }

    /**
     * Předání oslavenci: vytvoří (nebo s regenerate vymění) tajný odkaz, uloží e-mail a věnování,
     * se send=true ho pošle e-mailem. Výměna odkazu okamžitě zneplatní ten starý.
     */
    public function handover(Request $request, Event $event): JsonResponse
    {
        $v = $request->validate([
            'email' => 'nullable|email:rfc|max:191',
            'message' => 'nullable|string|max:2000',
            'send' => 'sometimes|boolean',
            'regenerate' => 'sometimes|boolean',
        ], ['email.email' => 'Zkontrolujte e-mail.']);
        $h = $event->handover();
        if (! $h || $request->boolean('regenerate')) {
            $h = ['token' => Str::random(32), 'created_at' => now()->toIso8601String(), 'sent_at' => null, 'opened_at' => null];
        }
        $h['email'] = isset($v['email']) ? mb_strtolower($v['email']) : ($h['email'] ?? null);
        $h['message'] = array_key_exists('message', $v) ? (trim((string) $v['message']) ?: null) : ($h['message'] ?? null);

        if ($request->boolean('send')) {
            if (! $h['email']) {
                return response()->json(['error' => 'Vyplňte e-mail, kam odkaz poslat.'], 422);
            }
            $event->update(['settings' => array_merge($event->settings ?? [], ['handover' => $h])]);
            Mail::to($h['email'])->send(new RecipientHandover($event->fresh(), $request->user()));
            $h['sent_at'] = now()->toIso8601String();
            Log::info('Předání odesláno', ['event' => $event->slug, 'by' => $request->user()->email]);
        }
        $event->update(['settings' => array_merge($event->settings ?? [], ['handover' => $h])]);

        return $this->state($event->fresh());
    }

    public function handoverRevoke(Event $event): JsonResponse
    {
        $settings = $event->settings ?? [];
        unset($settings['handover']);
        $event->update(['settings' => $settings]);

        return $this->state($event->fresh());
    }

    /** Pozvánky e-mailem: zařadí do fronty hosty s e-mailem (vybrané nebo všechny dosud nepozvané). */
    public function sendInvites(Request $request, Event $event): JsonResponse
    {
        $q = $event->households()->whereNotNull('email')->where('email_opt_out', false);
        $ids = array_filter((array) $request->input('ids', []), 'is_numeric');
        $reset = ['invite_queued_at' => now(), 'mail_error' => null, 'mail_attempts' => 0];
        $ids ? $q->whereKey($ids)->update([...$reset, 'invited_at' => null])
            : $q->whereNull('invited_at')->whereNull('invite_queued_at')->update($reset);

        return response()->json(['queued' => $event->households()->whereNotNull('invite_queued_at')->whereNull('invited_at')->count()]);
    }

    /** Import ze souboru (CSV, Excel) – od tarifu Premiéra. */
    public function import(Request $request, Event $event): JsonResponse
    {
        if (! EventRules::has($event, 'import')) {
            return response()->json(['error' => 'Import seznamu hostů je od tarifu Premiéra.'], 403);
        }
        $request->validate(['file' => 'required|file|max:2048|mimes:csv,txt,xlsx'], [
            'file.mimes' => 'Nahrajte soubor CSV nebo Excel (.xlsx).', 'file.max' => 'Soubor může mít nejvýš 2 MB.',
        ]);
        try {
            $rows = GuestImport::rows($request->file('file')->getRealPath(), $request->file('file')->getClientOriginalName());
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
        if (! $rows) {
            return response()->json(['error' => 'V souboru jsme nenašli žádné hosty.'], 422);
        }

        return response()->json([...GuestImport::import($event, $rows), 'limit' => $event->limit('guests')]);
    }

    /** Anonymní pozvánka – zapnout / nový odkaz / vypnout (od Premiéry). */
    public function anonLink(Request $request, Event $event): JsonResponse
    {
        if (! EventRules::has($event, 'anonymous_link')) {
            return response()->json(['error' => 'Anonymní pozvánka je od tarifu Premiéra.'], 403);
        }
        $settings = $event->settings ?? [];
        $settings['anon_token'] = $request->input('action') === 'disable' ? null : Household::newToken(16);
        $event->settings = $settings;
        $event->save();

        return response()->json(['anon_link' => $settings['anon_token'] ? route('event.anon', [$event, $settings['anon_token']]) : null]);
    }

    public function addHouseholds(Request $request, Event $event): JsonResponse
    {
        $limit = $event->limit('guests');
        $added = 0;
        $skipped = 0;
        foreach (preg_split('/\R/u', (string) $request->input('lines')) as $line) {
            [$label, $rel] = array_map('trim', explode(';', $line, 2) + [1 => '']);
            if ($label === '') {
                continue;
            }
            if ($limit !== null && $event->households()->count() >= $limit) {
                $skipped++;

                continue;
            }
            $event->households()->create([
                'token' => Household::newToken(), 'label' => mb_substr($label, 0, 160),
                'names' => Household::splitNames($label), 'relation' => $rel ? mb_substr($rel, 0, 160) : null,
            ]);
            $added++;
        }

        return response()->json(['added' => $added, 'skipped' => $skipped, 'limit' => $limit]);
    }

    public function updateHousehold(Request $request, Event $event, int $household): JsonResponse
    {
        $h = $event->households()->findOrFail($household);
        if ($request->boolean('delete')) {
            foreach ($h->memories as $m) {
                File::deleteDirectory($event->mediaDir($m->id));
            }
            $h->delete();
        } elseif ($request->boolean('new_token')) {
            $h->update(['token' => Household::newToken()]);
        } else {
            $label = trim((string) $request->input('label'));
            abort_if($label === '', 422);
            $email = mb_strtolower(trim((string) $request->input('email', $h->email)));
            abort_if($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL), 422, 'Neplatný e-mail.');
            $h->update(['label' => mb_substr($label, 0, 160), 'names' => Household::splitNames($label),
                'relation' => trim((string) $request->input('relation')) ?: null, 'email' => $email ?: null]);
        }

        return response()->json(['ok' => true]);
    }

    public function updateMemory(Request $request, Event $event, string $memory): JsonResponse
    {
        $m = $event->memories()->findOrFail($memory);
        if ($request->boolean('delete')) {
            $dir = $event->mediaDir($m->id);
            $m->delete();
            File::deleteDirectory($dir);
        } elseif ($request->has('status')) {
            $m->update(['status' => $request->input('status') === 'hidden' ? 'hidden' : 'visible']);
            MemoryPresenter::writeSidecar($m);
        }

        return response()->json(['ok' => true]);
    }

    /** Zpřístupnění videoprezentace hostům: hned, k datu, nebo zavřít. */
    public function updateShow(Request $request, Event $event): JsonResponse
    {
        $show = $event->show()->firstOrCreate([]);
        $data = [];
        if ($request->has('public_from')) {
            $v = $request->input('public_from');
            $data['public_from'] = match (true) {
                $v === 'now' => now(),
                $v === null || $v === '' => null,
                default => Carbon::parse($v, 'Europe/Prague')->utc(),
            };
        }
        if ($request->has('music_track_id')) {
            $id = $request->input('music_track_id');
            $data['music_track_id'] = $id ? MusicTrack::where('active', true)->findOrFail((int) $id)->id : null;
        }
        if ($request->has('game_enabled')) {
            $data['game_enabled'] = $request->boolean('game_enabled') && EventRules::has($event, 'game');
        }
        $show->update($data);
        // „Zavřít pro hosty“ vypne i automatické nasdílení po uzávěrce
        if (array_key_exists('public_from', $data) && $data['public_from'] === null && $event->setting('auto_share')) {
            $event->settings = [...($event->settings ?? []), 'auto_share' => false];
            $event->save();
        }

        return response()->json(['ok' => true]);
    }

    /** Stav e-mailové pozvánky hosta pro přehled v administraci. */
    public static function mailStatus(Household $h): ?string
    {
        return match (true) {
            $h->email_opt_out => 'odhlásil',
            (bool) $h->invited_at => 'pozván '.$h->invited_at->timezone('Europe/Prague')->format('j. n.'),
            $h->invite_queued_at && $h->mail_attempts > 0 => 'odeslání selhává, zkoušíme znovu',
            (bool) $h->invite_queued_at => $h->invite_queued_at->lt(now()->subMinutes(10)) ? 'čeká ve frontě (zdržení)' : 'odesílá se',
            (bool) $h->mail_error => 'nepodařilo se odeslat',
            default => null,
        };
    }

    public function updateSettings(Request $request, Event $event): JsonResponse
    {
        $v = $request->validate([
            'invite_text' => 'nullable|string|max:2000',
            'collect_until' => 'sometimes|required|date',
            'event_date' => 'sometimes|nullable|date',
            'title' => 'sometimes|required|string|max:140',
            'theme' => 'sometimes|string|in:'.implode(',', array_keys(Themes::ALL)),
            'mode' => 'sometimes|in:light,dark',
            'auto_share' => 'sometimes|boolean',
            'finale_title' => 'sometimes|nullable|string|max:120',
            'reminders' => 'sometimes|boolean',
            'timeline' => 'sometimes|boolean',
            'decades' => 'sometimes|boolean',
            'wall_open_at' => 'sometimes|nullable|date',
            'recipient_name' => 'sometimes|required|string|max:120',
        ], ['title.required' => 'Název události nesmí být prázdný.', 'recipient_name.required' => 'Jméno nesmí být prázdné.',
            'collect_until.required' => 'Uzávěrka sběru příspěvků je povinná.', 'collect_until.date' => 'Neplatné datum uzávěrky.', 'event_date.date' => 'Neplatné datum události.']);
        if (isset($v['title'])) {
            $event->title = trim($v['title']);
        }
        if (isset($v['theme']) || isset($v['mode'])) {
            $theme = $v['theme'] ?? $event->themeKey();
            $mode = $v['mode'] ?? $event->themeMode();
            if (! Themes::allowed($event, $theme, $mode)) {
                return response()->json(['error' => 'Tuto šablonu nebo tmavý režim váš tarif neobsahuje (od tarifu Párty).'], 422);
            }
            $event->theme = $theme;
        }
        if (isset($v['recipient_name']) && trim($v['recipient_name']) !== $event->recipient_name) {
            $event->recipient_name = trim($v['recipient_name']);
            $event->refreshRecipientForms();
        }
        $settings = $event->settings ?? [];
        if (isset($mode)) {
            $settings['mode'] = $mode;
        }
        if (array_key_exists('wall_open_at', $v)) {
            $settings['wall_open_at'] = $v['wall_open_at'] ? Carbon::parse($v['wall_open_at'], 'Europe/Prague')->utc()->toIso8601String() : null;
        }
        if (array_key_exists('reminders', $v)) {
            $settings['reminders'] = (bool) $v['reminders'];
        }
        if (array_key_exists('finale_title', $v)) {
            $t = trim((string) $v['finale_title']);
            $settings['finale_title'] = $t === '' || $t === $event->defaultFinaleTitle() ? null : $t;
        }
        if (array_key_exists('timeline', $v)) {
            $settings['timeline'] = (bool) $v['timeline'];
        }
        if (array_key_exists('decades', $v)) {
            $settings['decades'] = (bool) $v['decades'];
        }
        if (array_key_exists('auto_share', $v)) {
            $settings['auto_share'] = (bool) $v['auto_share'];
        }
        if (array_key_exists('invite_text', $v) && trim((string) $v['invite_text']) === trim($this->defaultInvite($event))) {
            $v['invite_text'] = null; // výchozí text neukládáme – při změně názvu se přizpůsobí
        }
        if (array_key_exists('invite_text', $v)) {
            $settings['invite_text'] = $v['invite_text'];
        }
        $event->settings = $settings;
        // obsah je vidět jen do konce archivu – událost ani sběr nesmí skončit až po něm
        $archiveEnd = $event->archive_until?->copy()->timezone('Europe/Prague')->endOfDay();
        $tooLate = 'Archiv události končí '.$archiveEnd?->format('j. n. Y').'. Pro pozdější datum si prodlužte archiv v sekci Tarif a doplňky.';
        if (array_key_exists('event_date', $v)) {
            $date = $v['event_date'] ? Carbon::parse($v['event_date'], 'Europe/Prague')->utc() : null;
            if ($date && $archiveEnd && $date->gt($archiveEnd)) {
                return response()->json(['error' => $tooLate], 422);
            }
            $event->event_date = $date;
        }
        if (! empty($v['collect_until'])) {
            $until = Carbon::parse($v['collect_until'], 'Europe/Prague')->utc();
            if ($archiveEnd && $until->gt($archiveEnd)) {
                return response()->json(['error' => $tooLate], 422);
            }
            $maxDays = $event->limit('collect_days');
            $max = $event->isFuneral() ? null : ($maxDays ? $event->created_at->copy()->addDays($maxDays)->max($event->refDate()) : null);
            abort_if($max && $until->gt($max), response()->json(['error' => 'Delší sběr tarif neumožňuje.'], 422));
            $event->collect_until = $until;
        }
        $event->save();

        return response()->json(['ok' => true]);
    }

    public function offline(Event $event, OfflinePackage $package)
    {
        abort_unless(EventRules::has($event, 'offline'), 403, 'Offline balíček je od tarifu Párty.');
        @set_time_limit(600);
        $file = $package->build($event, sys_get_temp_dir().'/gratulomat-'.$event->slug.'-'.date('Ymd-His').'.zip');

        return response()->download($file)->deleteFileAfterSend();
    }

    /** Film MP4: zařadit k nahrání na Mac Mini (Premiéra+). */
    public function filmRequest(Request $request, Event $event)
    {
        $back = redirect()->to(route('organizer.admin', $event).'#film');
        if (! FilmRender::available($event, (bool) $request->user()?->isOperator())) {
            return $back->with('film_error', 'Film MP4 je k dispozici od tarifu Premiéra.');
        }
        if ($event->memories()->where('status', 'visible')->doesntExist()) {
            return $back->with('film_error', 'Videoprezentace zatím nemá žádnou zveřejněnou vzpomínku – není co nahrát. Skryté vzpomínky se do filmu nedostanou.');
        }
        FilmRender::request($event, (string) $request->user()?->email);

        return $back;
    }

    public function filmDownload(Event $event)
    {
        $path = FilmRender::path($event);
        abort_unless($path, 404);

        return response()->download($path, $event->slug.'-film.mp4', ['Content-Type' => 'video/mp4']);
    }

    public static function defaultInviteFor(Event $event, string $set = 'invite'): string
    {
        $key = "organizer.$set.".(trans()->has("organizer.$set.".$event->type, $event->locale) ? $event->type : 'default');

        return __($key, $event->textVars(), $event->locale);
    }

    private function defaultInvite(Event $event): string
    {
        $key = 'organizer.invite.'.(trans()->has('organizer.invite.'.$event->type, $event->locale) ? $event->type : 'default');

        return __($key, $event->textVars(), $event->locale);
    }
}
