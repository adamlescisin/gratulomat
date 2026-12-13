<?php

namespace App\Domain\Backup;

use App\Models\Setting;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Zálohy mimo Hostinger: worker na Mac Mini si každou noc stáhne výpis databáze (gzip)
 * a zrcadlí soubory ze storage/app (média hostů, PDF dokladů, hudba, logo e-mailů, demo). Server nic neukládá navíc –
 * výpis vzniká při stažení do dočasného souboru.
 */
class BackupService
{
    /** Složky ve storage/app, které se zálohují. Filmy MP4 (renders) jdou kdykoli vyrobit znovu. */
    public const DIRS = ['media', 'private', 'music', 'branding', 'demo']; // private = PDF dokladů

    public const STATUS = 'backup_status';

    /** Výpis databáze do gzip souboru. MySQL: mysqldump, jinak (nebo bez mysqldump) přes PDO. */
    public function dumpDatabase(string $target): string
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql' || $driver === 'mariadb') {
            try {
                $ok = $this->mysqldump($target);
            } catch (Throwable $e) {
                // hosting může zakázat spouštění programů nebo mysqldump chybí oprávnění → výpis přes PDO
                Log::warning('Záloha: mysqldump nešel použít, výpis přes PDO: '.$e->getMessage());
                $ok = false;
            }
            if (! $ok) {
                $this->pdoDump($target);
            }
        } elseif ($driver === 'sqlite') {
            $db = DB::connection()->getDatabaseName();
            if ($db === ':memory:' || ! is_file($db)) {
                $this->pdoDump($target);
            } else {
                $gz = gzopen($target, 'wb6');
                gzwrite($gz, (string) file_get_contents($db));
                gzclose($gz);
            }
        } else {
            throw new RuntimeException("Nepodporovaná databáze: {$driver}");
        }

        return $target;
    }

    /** @return list<array{path:string,size:int,mtime:int}> */
    public function manifest(): array
    {
        $root = storage_path('app');
        $out = [];
        foreach (self::DIRS as $dir) {
            if (! is_dir("$root/$dir")) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && ! $f->isLink()) {
                    $out[] = ['path' => $dir.'/'.str_replace('\\', '/', $it->getSubPathname()), 'size' => $f->getSize(), 'mtime' => $f->getMTime()];
                }
            }
        }

        return $out;
    }

    /** Bezpečná cesta souboru ze zálohovaných složek, jinak null. */
    public function resolve(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        if ($path === '' || str_contains($path, '..') || str_contains($path, "\0") || ! in_array(explode('/', $path)[0], self::DIRS, true)) {
            return null;
        }
        $full = storage_path('app/'.$path);
        $real = realpath($full);

        return $real && str_starts_with($real, realpath(storage_path('app')).DIRECTORY_SEPARATOR) && is_file($real) ? $real : null;
    }

    /** Hlášení workeru o dokončené záloze (pro back-office). */
    public static function report(array $data): void
    {
        Setting::put(self::STATUS, [
            'at' => now()->toIso8601String(),
            'ok' => (bool) ($data['ok'] ?? false),
            'db_bytes' => (int) ($data['db_bytes'] ?? 0),
            'files' => (int) ($data['files'] ?? 0),
            'files_bytes' => (int) ($data['files_bytes'] ?? 0),
            'downloaded' => (int) ($data['downloaded'] ?? 0),
            'error' => mb_substr((string) ($data['error'] ?? ''), 0, 300) ?: null,
        ]);
    }

    private function mysqldump(string $target): bool
    {
        if (! self::allowed('proc_open') || ! self::allowed('shell_exec')) {
            return false;
        }
        $bin = trim((string) @shell_exec('command -v mysqldump 2>/dev/null'));
        if ($bin === '') {
            return false;
        }
        $c = DB::connection()->getConfig();
        // heslo přes dočasný soubor – na příkazové řádce by ho viděl `ps`
        $cnf = tempnam(sys_get_temp_dir(), 'gmcnf');
        file_put_contents($cnf, "[client]\nuser=\"{$c['username']}\"\npassword=\"".addcslashes((string) $c['password'], '"\\')."\"\nhost=\"{$c['host']}\"\nport=".($c['port'] ?? 3306)."\n");
        chmod($cnf, 0600);
        try {
            $proc = proc_open([$bin, "--defaults-extra-file=$cnf", '--single-transaction', '--quick', '--no-tablespaces',
                '--skip-lock-tables', '--default-character-set=utf8mb4', $c['database']], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (! is_resource($proc)) {
                return false;
            }
            $gz = gzopen($target, 'wb6');
            while (! feof($pipes[1])) {
                gzwrite($gz, (string) fread($pipes[1], 1 << 20));
            }
            gzclose($gz);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($proc) !== 0) {
                throw new RuntimeException('mysqldump selhal: '.mb_substr(trim($err), 0, 300));
            }

            return true;
        } finally {
            @unlink($cnf);
        }
    }

    private static function allowed(string $fn): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return function_exists($fn) && ! in_array($fn, $disabled, true);
    }

    /** Záložní výpis bez mysqldump: CREATE TABLE + INSERTy po dávkách. */
    private function pdoDump(string $target): void
    {
        $pdo = DB::connection()->getPdo();
        $driver = DB::connection()->getDriverName();
        $gz = gzopen($target, 'wb6');
        gzwrite($gz, '-- Gratulomat záloha '.now()->toIso8601String()." ({$driver})\n");
        if ($driver !== 'sqlite') {
            gzwrite($gz, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        }
        $tables = $driver === 'sqlite'
            ? array_column(DB::select("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"), 'name')
            : array_map(fn ($r) => array_values((array) $r)[0], DB::select('SHOW TABLES'));
        foreach ($tables as $table) {
            $create = $driver === 'sqlite'
                ? DB::selectOne('SELECT sql FROM sqlite_master WHERE name = ?', [$table])->sql
                : array_values((array) DB::selectOne("SHOW CREATE TABLE `$table`"))[1];
            gzwrite($gz, "\nDROP TABLE IF EXISTS `$table`;\n$create;\n");
            $stmt = $pdo->query("SELECT * FROM `$table`");
            $batch = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $batch[] = '('.implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row)).')';
                if (count($batch) >= 200) {
                    gzwrite($gz, "INSERT INTO `$table` VALUES ".implode(",\n", $batch).";\n");
                    $batch = [];
                }
            }
            if ($batch) {
                gzwrite($gz, "INSERT INTO `$table` VALUES ".implode(",\n", $batch).";\n");
            }
        }
        if ($driver !== 'sqlite') {
            gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        }
        gzclose($gz);
    }
}
