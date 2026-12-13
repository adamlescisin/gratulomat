<?php

namespace Worker;

use RuntimeException;

/**
 * Noční záloha mimo Hostinger: výpis databáze (gzip) + zrcadlo souborů (média hostů, PDF dokladů,
 * hudba…) do složky na Mac Mini. Smazané soubory ze serveru se přesouvají do _smazane/<datum>/
 * a po 30 dnech mažou; výpisy databáze se drží 30 dní. Složku dál zálohuje Time Machine.
 */
class BackupJob
{
    public function __construct(private string $dir, private int $keepDays = 30) {}

    /** Je dnes po zadané hodině a záloha ještě neproběhla? */
    public function due(int $hour): bool
    {
        $state = $this->state();

        return (int) date('G') >= $hour && ($state['date'] ?? null) !== date('Y-m-d');
    }

    /** @return array{ok:bool,db_bytes:int,files:int,files_bytes:int,downloaded:int} */
    public function run(callable $api, ?callable $log = null): array
    {
        $log ??= fn () => null;
        foreach (['db', 'files', '_smazane'] as $d) {
            if (! is_dir("{$this->dir}/$d") && ! mkdir("{$this->dir}/$d", 0700, true)) {
                throw new RuntimeException("Nelze vytvořit složku {$this->dir}/$d");
            }
        }

        // 1) databáze
        $db = "{$this->dir}/db/gratulomat-".date('Ymd-His').'.sql.gz';
        $api('GET', '/api/worker/backup/database', [], "$db.part", 900);
        if (filesize("$db.part") < 100 || ! $this->gzipOk("$db.part")) {
            @unlink("$db.part");
            throw new RuntimeException('Výpis databáze je prázdný nebo poškozený.');
        }
        rename("$db.part", $db);
        chmod($db, 0600);
        $log('databáze '.round(filesize($db) / 1048576, 1).' MB');

        // 2) soubory – stáhnout nové a změněné
        $manifest = $api('GET', '/api/worker/backup/manifest')['data'] ?? [];
        $seen = [];
        $downloaded = $bytes = 0;
        foreach ($manifest as $f) {
            $rel = $f['path'];
            if (str_contains($rel, '..')) {
                continue;
            }
            $seen[$rel] = true;
            $bytes += $f['size'];
            $local = "{$this->dir}/files/$rel";
            if (is_file($local) && filesize($local) === $f['size'] && filemtime($local) >= $f['mtime']) {
                continue;
            }
            if (! is_dir(dirname($local))) {
                mkdir(dirname($local), 0700, true);
            }
            $api('GET', '/api/worker/backup/file?path='.rawurlencode($rel), [], "$local.part", 900);
            if (filesize("$local.part") !== $f['size']) {
                @unlink("$local.part");
                throw new RuntimeException("Soubor $rel se nestáhl celý.");
            }
            rename("$local.part", $local);
            touch($local, $f['mtime']);
            $downloaded++;
        }
        $log("soubory: {$downloaded} nových z ".count($manifest));

        // 3) co na serveru už není → _smazane/<dnes>/ (nic se hned nemaže)
        $moved = 0;
        $trash = "{$this->dir}/_smazane/".date('Y-m-d');
        foreach ($this->localFiles("{$this->dir}/files") as $rel) {
            if (! isset($seen[$rel]) && ! str_ends_with($rel, '.part')) {
                @mkdir(dirname("$trash/$rel"), 0700, true);
                rename("{$this->dir}/files/$rel", "$trash/$rel");
                $moved++;
            }
        }
        if ($moved) {
            $log("přesunuto do _smazane: $moved");
        }

        // 4) úklid podle stáří
        $limit = time() - $this->keepDays * 86400;
        foreach (glob("{$this->dir}/db/*.sql.gz") ?: [] as $f) {
            if (filemtime($f) < $limit) {
                unlink($f);
            }
        }
        foreach (glob("{$this->dir}/_smazane/*", GLOB_ONLYDIR) ?: [] as $d) {
            if (strtotime(basename($d)) && strtotime(basename($d)) < $limit) {
                exec('rm -rf '.escapeshellarg($d));
            }
        }

        $this->saveState(['date' => date('Y-m-d'), 'at' => date('c')]);

        return ['ok' => true, 'db_bytes' => (int) filesize($db), 'files' => count($manifest), 'files_bytes' => $bytes, 'downloaded' => $downloaded];
    }

    private function gzipOk(string $file): bool
    {
        $gz = @gzopen($file, 'rb');
        if (! $gz) {
            return false;
        }
        while (! gzeof($gz)) {
            if (gzread($gz, 1 << 20) === false) {
                gzclose($gz);

                return false;
            }
        }
        gzclose($gz);

        return true;
    }

    /** @return list<string> */
    private function localFiles(string $root): array
    {
        if (! is_dir($root)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $out[] = str_replace('\\', '/', $it->getSubPathname());
            }
        }

        return $out;
    }

    private function state(): array
    {
        return json_decode((string) @file_get_contents("{$this->dir}/.state.json"), true) ?: [];
    }

    private function saveState(array $s): void
    {
        file_put_contents("{$this->dir}/.state.json", json_encode($s));
    }
}
