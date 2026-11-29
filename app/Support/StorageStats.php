<?php

namespace App\Support;

use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Obsazené místo na disku: média podle událostí (včetně ponechaných originálů videí),
 * vydání aplikace a logy. Procházení disku je pomalé, výsledek se drží v cache hodinu
 * (back-office → Přehled → Přepočítat).
 */
class StorageStats
{
    public const CACHE_KEY = 'storage_stats';

    /** @return array{at:string, events:array<string,array{bytes:int,files:int,originals:int}>, media:int, originals:int, releases:?array{bytes:int,count:int,current:int}, logs:int} */
    public static function get(): array
    {
        return Cache::remember(self::CACHE_KEY, 3600, fn () => self::compute());
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public static function compute(): array
    {
        $events = [];
        $mediaRoot = storage_path('app/media');
        foreach (is_dir($mediaRoot) ? (scandir($mediaRoot) ?: []) : [] as $id) {
            if ($id[0] !== '.' && is_dir("$mediaRoot/$id")) {
                [$bytes, $files] = self::size("$mediaRoot/$id");
                $events[$id] = ['bytes' => $bytes, 'files' => $files, 'originals' => 0];
            }
        }

        // ponechané originály videí (převod na Mac Mini) – kolik by ušetřilo jejich mazání
        $originals = DB::table('media')->join('memories', 'memories.id', '=', 'media.memory_id')
            ->whereNotNull('media.original')->select('memories.event_id', 'media.memory_id', 'media.original')->get();
        foreach ($originals as $o) {
            $bytes = (int) @filesize("$mediaRoot/{$o->event_id}/{$o->memory_id}/{$o->original}");
            $events[$o->event_id] ??= ['bytes' => 0, 'files' => 0, 'originals' => 0];
            $events[$o->event_id]['originals'] += $bytes;
        }

        // vydání (releases/<název>), jen při nasazení přes deploy-remote.sh
        $releases = null;
        $current = realpath(base_path()) ?: base_path();
        if (basename(dirname($current)) === 'releases') {
            $releases = ['bytes' => 0, 'count' => 0, 'current' => 0];
            foreach (glob(dirname($current).'/*', GLOB_ONLYDIR) ?: [] as $dir) {
                [$bytes] = self::size($dir); // storage a .env jsou odkazy na sdílené – nepočítají se
                $releases['bytes'] += $bytes;
                $releases['count']++;
                if ((realpath($dir) ?: $dir) === $current) {
                    $releases['current'] = $bytes;
                }
            }
        }

        return [
            'at' => now()->toIso8601String(),
            'events' => $events,
            'media' => array_sum(array_column($events, 'bytes')),
            'originals' => array_sum(array_column($events, 'originals')),
            'releases' => $releases,
            'logs' => self::size(storage_path('logs'))[0],
        ];
    }

    public static function mb(int $bytes): string
    {
        return number_format($bytes / 1048576, $bytes < 10485760 ? 1 : 0, ',', ' ').' MB';
    }

    /** @return array{0:int,1:int} bajty a počet souborů; odkazy (symlinky) se neprocházejí */
    private static function size(string $dir): array
    {
        $bytes = 0;
        $files = 0;
        if (! is_dir($dir)) {
            return [0, 0];
        }
        try {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && ! $f->isLink()) {
                    $bytes += $f->getSize();
                    $files++;
                }
            }
        } catch (Throwable) {
            // nečitelná složka – započítá se, co se stihlo
        }

        return [$bytes, $files];
    }
}
