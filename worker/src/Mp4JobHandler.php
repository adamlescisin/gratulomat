<?php

namespace Worker;

use RuntimeException;
use ZipArchive;

/**
 * Úloha „mp4“: film z videoprezentace. Rozbalí offline balíček, nahraje Kino v Chromu i se zvukem
 * (worker/render/record.mjs, Playwright), převede do MP4 (H.264 1080p30, AAC) a ověří, že má zvuk.
 */
class Mp4JobHandler
{
    public function __construct(
        private string $node = 'node',
        private string $ffmpeg = 'ffmpeg',
        private string $ffprobe = 'ffprobe',
        private ?string $chrome = null,
        private bool $headed = false,
        private string $codec = 'h264',
    ) {}

    public static function script(): string
    {
        return dirname(__DIR__).'/render/record.mjs';
    }

    /** Je nainstalované všechno potřebné (node, playwright-core, ffmpeg)? Vrací chybu, nebo null. */
    public function problem(): ?string
    {
        exec(escapeshellarg($this->node).' -v 2>/dev/null', $out, $code);
        if ($code !== 0) {
            return 'Chybí Node.js (brew install node).';
        }
        if (! is_dir(dirname(self::script()).'/node_modules/playwright-core')) {
            return 'Chybí playwright-core: cd worker/render && npm install';
        }
        exec(escapeshellarg($this->ffmpeg).' -version 2>/dev/null', $o2, $c2);

        return $c2 === 0 ? null : 'Chybí ffmpeg (brew install ffmpeg).';
    }

    /** @return array{output:string,duration:?float,dir:string} */
    public function handle(string $zip, ?callable $log = null): array
    {
        $dir = sys_get_temp_dir().'/gm-film-'.bin2hex(random_bytes(4));
        mkdir("$dir/pkg", 0777, true);
        $this->unzip($zip, "$dir/pkg");
        $expectAudio = $this->expectsAudio("$dir/pkg");

        return $this->record("$dir/pkg", $dir, $expectAudio, $log);
    }

    /** Nahrání složky s Kinem (i samotest) → MP4. */
    public function record(string $pkg, string $dir, bool $expectAudio, ?callable $log = null, int $maxMinutes = 180): array
    {
        $webm = "$dir/film.webm";
        $cmd = [$this->node, self::script(), $pkg, $webm, "--max-minutes={$maxMinutes}"];
        if ($this->chrome) {
            $cmd[] = '--chrome='.$this->chrome;
        }
        if ($this->headed) {
            $cmd[] = '--headed';
        }
        $cmd[] = '--codec='.$this->codec;
        $this->run($cmd, $log);
        if (! is_file($webm) || filesize($webm) < 1024) {
            throw new RuntimeException('Nahrávání nevytvořilo žádné video.');
        }

        $out = "$dir/film.mp4";
        $this->run([$this->ffmpeg, '-nostdin', '-y', '-fflags', '+genpts', '-i', $webm,
            '-vf', 'scale=1920:1080:force_original_aspect_ratio=decrease,pad=1920:1080:(ow-iw)/2:(oh-ih)/2,fps=30',
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '20', '-profile:v', 'high', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '192k', '-ar', '48000', '-ac', '2', '-movflags', '+faststart', $out]);
        @unlink($webm);

        $max = $this->maxVolume($out);
        if ($expectAudio && ($max === null || $max < -60)) {
            throw new RuntimeException('Záznam nemá zvuk (max. hlasitost '.($max ?? '–').' dB). Zkontrolujte výstup zvuku na Mac Mini (php worker/bin/check.php --test-render).');
        }

        return ['output' => $out, 'duration' => $this->duration($out), 'dir' => $dir, 'max_volume' => $max];
    }

    /** Má prezentace hudbu, videa nebo hlasové vzkazy? Pak musí mít i film zvuk. */
    public function expectsAudio(string $pkg): bool
    {
        $html = (string) @file_get_contents("$pkg/index.html");
        $show = (string) @file_get_contents("$pkg/show.json");

        return str_contains($html, 'data-music') || preg_match('/"kind":\s*"(audio|video)"/', $show) === 1;
    }

    public function maxVolume(string $file): ?float
    {
        $err = $this->run([$this->ffmpeg, '-nostdin', '-hide_banner', '-i', $file, '-vn', '-af', 'volumedetect', '-f', 'null', '-'], null, true);

        return preg_match('/max_volume:\s*(-?[\d.]+|-inf) dB/', $err, $m) ? ($m[1] === '-inf' ? -91.0 : (float) $m[1]) : null;
    }

    public function duration(string $file): ?float
    {
        $d = trim($this->run([$this->ffprobe, '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $file]));

        return is_numeric($d) ? round((float) $d, 2) : null;
    }

    public static function cleanup(string $dir): void
    {
        if (is_dir($dir)) {
            exec('rm -rf '.escapeshellarg($dir));
        }
    }

    private function unzip(string $zip, string $to): void
    {
        if (class_exists(ZipArchive::class)) {
            $z = new ZipArchive;
            if ($z->open($zip) !== true || ! $z->extractTo($to)) {
                throw new RuntimeException('Balíček nejde rozbalit.');
            }
            $z->close();

            return;
        }
        $this->run(['unzip', '-q', '-o', $zip, '-d', $to]);
    }

    /** Spustí příkaz; průběh (stdout) posílá do $log. Vrací stdout, nebo stderr při $stderr. */
    private function run(array $cmd, ?callable $log = null, bool $stderr = false): string
    {
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($proc)) {
            throw new RuntimeException('Nelze spustit '.$cmd[0]);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = $err = '';
        while (true) {
            $status = proc_get_status($proc);
            $o = stream_get_contents($pipes[1]);
            $e = stream_get_contents($pipes[2]);
            $out .= $o;
            $err .= $e;
            if ($log && $o !== '') {
                foreach (array_filter(explode("\n", trim($o))) as $line) {
                    $log($line);
                }
            }
            if (! $status['running']) {
                $out .= stream_get_contents($pipes[1]);
                $err .= stream_get_contents($pipes[2]);
                break;
            }
            usleep(200_000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $code = $status['exitcode'];
        if ($code !== 0) {
            $tail = implode(' | ', array_slice(array_filter(explode("\n", trim($err ?: $out))), -3));
            throw new RuntimeException(basename($cmd[1] ?? $cmd[0])." skončil s kódem {$code}: {$tail}");
        }

        return $stderr ? $err : $out;
    }
}
