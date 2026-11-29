<?php

namespace App\Domain\Show;

use App\Domain\Guest\EventRules;
use App\Mail\FilmReady;
use App\Models\Event;
use App\Models\Setting;
use App\Models\WorkerJob;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * Film MP4 z videoprezentace (Premiéra+). Worker na Mac Mini stáhne offline balíček, přehraje Kino
 * v Chromu (?render=1), nahraje ho i se zvukem a výsledek pošle zpět po částech (Cloudflare pustí
 * na server nejvýš 100 MB v jednom požadavku). Stav je v nastavení události („film“).
 */
class FilmRender
{
    /** Back-office: tlačítko vidí organizátoři (provozovatel ho vidí vždy, kvůli zkoušení). */
    public const ENABLED = 'film_enabled';

    public const CHUNK_MB = 90;

    /** Velikost části: max. 90 MB (Cloudflare), ale i v mezích PHP (upload_max_filesize, post_max_size). */
    public static function chunkMb(): int
    {
        $limit = min(self::iniMb('upload_max_filesize'), self::iniMb('post_max_size'));

        return max(1, min(self::CHUNK_MB, (int) floor($limit * 0.9)));
    }

    private static function iniMb(string $key): float
    {
        $v = trim((string) ini_get($key));
        if ($v === '' || $v === '0' || $v === '-1') {
            return PHP_INT_MAX;
        }
        $n = (float) $v;

        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1024, 'm' => $n, 'k' => $n / 1024, default => $n / 1048576,
        };
    }

    public const MAX_ATTEMPTS = 2; // nahrávání trvá stejně dlouho jako film – opakovat jen jednou

    public static function enabled(): bool
    {
        return (bool) Setting::get(self::ENABLED, false);
    }

    /** Smí organizátor (nebo provozovatel) film vyrobit? */
    public static function available(Event $event, bool $operator = false): bool
    {
        return EventRules::has($event, 'mp4') && ($operator || self::enabled());
    }

    /** @return array{status:?string, requested_at?:string, finished_at?:string, bytes?:int, duration?:float, error?:string, file?:string, job_id?:int} */
    public static function state(Event $event): array
    {
        return ($event->settings['film'] ?? []) + ['status' => null];
    }

    public static function busy(Event $event): bool
    {
        return in_array(self::state($event)['status'], ['queued', 'rendering'], true);
    }

    public static function request(Event $event, string $by): WorkerJob
    {
        if (self::busy($event) && ($job = WorkerJob::find(self::state($event)['job_id'] ?? 0)) && in_array($job->status, ['queued', 'running'], true)) {
            return $job;
        }
        $job = WorkerJob::create(['type' => 'mp4', 'payload' => ['event_id' => $event->id, 'slug' => $event->slug, 'requested_by' => $by]]);
        self::put($event, ['status' => 'queued', 'job_id' => $job->id, 'requested_at' => now()->toIso8601String(), 'error' => null]);

        return $job;
    }

    public static function picked(WorkerJob $job): void
    {
        if ($event = self::event($job)) {
            self::put($event, ['status' => 'rendering', 'started_at' => now()->toIso8601String()]);
        }
    }

    public static function event(WorkerJob $job): ?Event
    {
        return Event::find($job->payload['event_id'] ?? null);
    }

    public static function partPath(WorkerJob $job): string
    {
        File::ensureDirectoryExists(storage_path('app/renders/tmp'));

        return storage_path("app/renders/tmp/job-{$job->id}.part");
    }

    public static function dir(Event $event): string
    {
        return storage_path('app/renders/'.$event->id);
    }

    public static function path(Event $event): ?string
    {
        $file = self::state($event)['file'] ?? null;

        return $file && is_file(self::dir($event).'/'.$file) ? self::dir($event).'/'.$file : null;
    }

    /** Jedna část výsledku. Části musí přijít popořadě; index 0 začíná znovu (opakovaný pokus). */
    public static function chunk(WorkerJob $job, int $index, UploadedFile $chunk): int
    {
        $part = self::partPath($job);
        $expected = $index === 0 ? 0 : (int) ($job->result['chunks'] ?? 0);
        if ($index !== $expected) {
            throw new RuntimeException("Čekám část {$expected}, přišla {$index}.");
        }
        $in = fopen($chunk->getRealPath(), 'rb');
        $out = fopen($part, $index === 0 ? 'wb' : 'ab');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        clearstatcache(true, $part);
        $job->update(['result' => ['chunks' => $index + 1, 'bytes' => filesize($part)]]);

        return (int) filesize($part);
    }

    /** Všechny části jsou nahrané: ověří velikost a otisk, uloží film a pošle organizátorům e-mail. */
    public static function complete(WorkerJob $job, int $bytes, string $sha256, ?float $duration): void
    {
        $part = self::partPath($job);
        clearstatcache(true, $part);
        if (! is_file($part) || filesize($part) !== $bytes || ! hash_equals(hash_file('sha256', $part), strtolower($sha256))) {
            throw new RuntimeException('Nahraný film nesouhlasí (velikost nebo otisk) – zkusím to znovu.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($part);
        if ($mime !== 'video/mp4') {
            throw new RuntimeException("Neočekávaný typ filmu: {$mime}");
        }
        $event = self::event($job);
        if (! $event) {
            @unlink($part);

            return; // událost mezitím smazaná
        }
        $old = self::path($event);
        File::ensureDirectoryExists(self::dir($event));
        $name = 'film-'.now()->format('Ymd-His').'.mp4';
        rename($part, self::dir($event).'/'.$name);
        if ($old) {
            @unlink($old);
        }
        self::put($event, ['status' => 'ready', 'file' => $name, 'bytes' => $bytes, 'duration' => $duration, 'finished_at' => now()->toIso8601String(), 'error' => null]);

        try {
            $owners = $event->organizers()->pluck('email');
            if ($owners->isNotEmpty()) {
                Mail::to($owners->all())->send(new FilmReady($event));
            }
        } catch (Throwable $e) {
            Log::warning('E-mail „film je hotový“ se nepodařilo odeslat: '.$e->getMessage(), ['event' => $event->slug]);
        }
    }

    public static function failed(WorkerJob $job, string $error): void
    {
        $event = self::event($job);
        @unlink(self::partPath($job));
        if (! $event) {
            return;
        }
        if ($job->attempts >= self::MAX_ATTEMPTS) {
            self::put($event, ['status' => 'failed', 'error' => mb_substr($error, 0, 300), 'finished_at' => now()->toIso8601String()]);
        } else {
            self::put($event, ['status' => 'queued']); // ještě jeden pokus
        }
    }

    public static function purge(Event $event): void
    {
        File::deleteDirectory(self::dir($event));
        self::put($event, ['status' => null, 'file' => null]);
    }

    private static function put(Event $event, array $values): void
    {
        $event->refresh();
        $event->settings = [...($event->settings ?? []), 'film' => array_filter([...self::state($event), ...$values], fn ($v) => $v !== null)];
        $event->save();
    }
}
