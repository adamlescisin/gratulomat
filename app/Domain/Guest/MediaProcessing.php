<?php

namespace App\Domain\Guest;

use App\Models\Media;
use App\Models\Setting;
use App\Models\WorkerJob;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Převod videí a hlasových nahrávek na formáty, které přehraje každý prohlížeč a televize
 * (H.264/AAC v MP4, hlas AAC v M4A). Převod dělá pomocný worker na Mac Mini (úloha „video“);
 * do jeho dokončení se přehrává originál.
 */
class MediaProcessing
{
    /** Hlasové formáty, které Safari / televize nepřehrají spolehlivě. MP3, AAC a M4A se nechávají. */
    public const AUDIO_CONVERT = ['audio/webm', 'audio/ogg', 'audio/wav', 'audio/x-wav'];

    /** Přípona převedeného souboru – jiný název než originál, protože média se cachují jako immutable. */
    public const SUFFIX = '.v';

    /** Nastavení back-office: mazat originál po úspěšném převodu (šetří místo). Výchozí: ponechat. */
    public const DELETE_ORIGINALS = 'media_delete_originals';

    public static function deleteOriginals(): bool
    {
        return (bool) Setting::get(self::DELETE_ORIGINALS, false);
    }

    /**
     * Uzavře staré neúspěšné nebo souběžné úlohy převodu, které už nejsou potřeba (médium je převedené
     * nebo smazané), aby v back-office nestrašily jako chyby. Vrací počet uzavřených.
     */
    public static function closeStale(?int $exceptJobId = null): int
    {
        $n = 0;
        $jobs = WorkerJob::where('type', 'video')->whereIn('status', ['failed', 'queued'])
            ->when($exceptJobId, fn ($q) => $q->whereKeyNot($exceptJobId))->get();
        foreach ($jobs as $job) {
            $media = $job->subject;
            if ($media instanceof Media && ($job->status === 'queued' ? ! $media->original && ! str_contains($media->file, self::SUFFIX.'.') : self::needs($media))) {
                continue; // převod je pořád potřeba
            }
            $job->update(['status' => 'done', 'result' => ['superseded' => true], 'locked_until' => null]);
            $n++;
        }

        return $n;
    }

    public static function needs(Media $media): bool
    {
        if ($media->original || str_contains($media->file, self::SUFFIX.'.')) {
            return false; // už převedené
        }

        return $media->kind === 'video' || ($media->kind === 'audio' && in_array($media->mime, self::AUDIO_CONVERT, true));
    }

    public static function queue(Media $media): bool
    {
        if (! self::needs($media)) {
            return false;
        }
        $media->update(['processing_status' => 'queued']);
        WorkerJob::create([
            'type' => 'video', 'payload' => ['media_id' => $media->id, 'kind' => $media->kind],
            'subject_type' => Media::class, 'subject_id' => $media->id,
        ]);

        return true;
    }

    /**
     * Výsledek od workeru: nahradí originál převedeným souborem a náhledem; originál smaže, nebo ponechá (nastavení back-office).
     *
     * @param  array{duration?:float|null,width?:int|null,height?:int|null}  $meta
     */
    public static function complete(Media $media, UploadedFile $output, ?UploadedFile $poster, array $meta): void
    {
        $memory = $media->memory;
        $dir = $memory->dir();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($output->getRealPath()) ?: '';
        $video = $media->kind === 'video';
        $allowed = $video ? ['video/mp4'] : ['audio/mp4', 'audio/x-m4a', 'video/mp4'];
        if (! in_array($mime, $allowed, true)) {
            throw new RuntimeException("Neočekávaný typ výstupu: {$mime}");
        }

        $base = pathinfo($media->file, PATHINFO_FILENAME);
        $name = $base.self::SUFFIX.($video ? '.mp4' : '.m4a');
        $output->move($dir, $name);

        $thumb = $media->thumb;
        if ($video && $poster && ($img = @imagecreatefromstring((string) file_get_contents($poster->getRealPath())))) {
            // náhled znovu zakódovat – stejně jako fotky od hostů
            $thumb = $base.'.thumb.jpg';
            imagejpeg($img, "$dir/$thumb", 78);
            imagedestroy($img);
        }

        $old = $media->file;
        $delete = self::deleteOriginals() && $old !== $name;
        $media->update([
            'original' => $delete || $old === $name ? null : $old,
            'file' => $name, 'thumb' => $thumb, 'mime' => $video ? 'video/mp4' : 'audio/mp4',
            'bytes' => (int) filesize("$dir/$name"), 'processing_status' => 'ready',
            'duration' => $meta['duration'] ?? $media->duration,
            'width' => $video ? ($meta['width'] ?? null) : null, 'height' => $video ? ($meta['height'] ?? null) : null,
        ]);
        if ($delete) {
            @unlink("$dir/$old");
        }
        MemoryPresenter::writeSidecar($memory->fresh(['media', 'household', 'event']));
    }
}
