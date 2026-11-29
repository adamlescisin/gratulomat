<?php

namespace Worker;

use RuntimeException;

/**
 * Úloha „video“: převod videa hosta na H.264/AAC v MP4 (max. 1920 px, faststart) s náhledem,
 * hlasové nahrávky (WebM/Ogg/WAV) na AAC v M4A. Originál stáhne z API, výsledek vrátí jako soubory.
 */
class VideoJobHandler
{
    /** Strop velikosti výsledku kvůli limitu požadavku přes Cloudflare (100 MB). */
    public const MAX_BYTES = 95 * 1048576;

    public function __construct(private string $ffmpeg = 'ffmpeg', private string $ffprobe = 'ffprobe') {}

    public function available(): bool
    {
        exec(escapeshellarg($this->ffmpeg).' -version 2>/dev/null', $out, $code);

        return $code === 0;
    }

    /**
     * @param  string  $source  stažený originál
     * @return array{output:string,poster:?string,duration:?float,width:?int,height:?int,dir:string}
     */
    public function handle(array $payload, string $source): array
    {
        $dir = sys_get_temp_dir().'/gm-video-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $video = ($payload['kind'] ?? 'video') === 'video';
        $out = $dir.($video ? '/out.mp4' : '/out.m4a');

        $streams = $this->streams($source);
        if (! $streams['video'] && ! $streams['audio']) {
            throw new RuntimeException('Soubor neobsahuje video ani zvuk (poškozený nebo nepodporovaný formát).');
        }
        if ($video && ! $streams['video']) {
            // „video“ jen se zvukem (např. zvuková nahrávka uložená jako .mp4/.mov) → černý obraz, aby šlo přehrát jako video
            $this->run([$this->ffmpeg, '-nostdin', '-y', '-f', 'lavfi', '-i', 'color=c=black:s=1280x720:r=30', '-i', $source,
                '-map', '0:v', '-map', '1:a:0', '-shortest', '-c:v', 'libx264', '-preset', 'veryfast', '-tune', 'stillimage', '-pix_fmt', 'yuv420p',
                '-c:a', 'aac', '-b:a', '128k', '-ac', '2', '-movflags', '+faststart', $out]);
        } elseif ($video) {
            $this->encodeVideo($source, $out, 1920, 23);
            if (filesize($out) > self::MAX_BYTES) {
                // Cloudflare (bezplatný plán) nepustí na server požadavek nad 100 MB → menší rozlišení a vyšší komprese
                $this->encodeVideo($source, $out, 1280, 28);
            }
            if (filesize($out) > self::MAX_BYTES) {
                throw new RuntimeException('Převedené video má i po zmenšení '.round(filesize($out) / 1048576).' MB, server přijme nejvýš 95 MB.');
            }
        } else {
            if (! $streams['audio']) {
                throw new RuntimeException('Nahrávka neobsahuje zvukovou stopu.');
            }
            $this->run([$this->ffmpeg, '-nostdin', '-y', '-i', $source, '-vn', '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', $out]);
        }

        $meta = $this->probe($out);
        $poster = null;
        if ($video) {
            $poster = "$dir/poster.jpg";
            $at = ($meta['duration'] ?? 0) > 2 ? '1' : '0';
            try {
                $this->run([$this->ffmpeg, '-nostdin', '-y', '-ss', $at, '-i', $out, '-frames:v', '1', '-vf', 'scale=640:-2', '-q:v', '4', $poster]);
            } catch (RuntimeException) {
                $poster = null; // bez náhledu se video přehraje taky
            }
        }

        return ['output' => $out, 'poster' => $poster && is_file($poster) ? $poster : null, 'dir' => $dir] + $meta;
    }

    /** Automatické otočení podle metadat telefonu; delší strana max. $edge px, sudé rozměry; zvuk volitelný (0:a?). */
    private function encodeVideo(string $source, string $out, int $edge, int $crf): void
    {
        $this->run([$this->ffmpeg, '-nostdin', '-y', '-i', $source, '-map', '0:v:0', '-map', '0:a:0?',
            '-vf', "scale='min({$edge},iw)':'min({$edge},ih)':force_original_aspect_ratio=decrease,scale=trunc(iw/2)*2:trunc(ih/2)*2",
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', (string) $crf, '-profile:v', 'high', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '128k', '-ac', '2', '-movflags', '+faststart', $out]);
    }

    /** @return array{video:bool,audio:bool} */
    public function streams(string $file): array
    {
        // JSON místo CSV: u otočených videí z telefonu přidává CSV k řádku čárku („video,“)
        $d = json_decode($this->run([$this->ffprobe, '-v', 'error', '-show_entries', 'stream=codec_type', '-of', 'json', $file]), true) ?: [];
        $types = array_column($d['streams'] ?? [], 'codec_type');

        return ['video' => in_array('video', $types, true), 'audio' => in_array('audio', $types, true)];
    }

    /** @return array{duration:?float,width:?int,height:?int} */
    public function probe(string $file): array
    {
        $json = $this->run([$this->ffprobe, '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height:format=duration', '-of', 'json', $file]);
        $d = json_decode($json, true) ?: [];

        return [
            'duration' => isset($d['format']['duration']) ? round((float) $d['format']['duration'], 2) : null,
            'width' => isset($d['streams'][0]['width']) ? (int) $d['streams'][0]['width'] : null,
            'height' => isset($d['streams'][0]['height']) ? (int) $d['streams'][0]['height'] : null,
        ];
    }

    public static function cleanup(string $dir): void
    {
        foreach (glob("$dir/*") ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }

    private function run(array $cmd): string
    {
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($proc)) {
            throw new RuntimeException('Nelze spustit '.$cmd[0]);
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (($code = proc_close($proc)) !== 0) {
            $tail = implode(' | ', array_slice(array_filter(explode("\n", trim($stderr))), -3));
            throw new RuntimeException(basename($cmd[0])." skončil s kódem {$code}: {$tail}");
        }

        return $stdout;
    }
}
