<?php

return [
    'gratulomat_url' => 'https://gratulomat.cz',
    'gratulomat_token' => '',                // stejná hodnota jako WORKER_TOKEN v shared/.env na serveru
    'myucto_url' => 'http://127.0.0.1:8080', // lokální instance MyÚčto
    'myucto_token' => '',                    // mi_pat_…
    'myucto_supplier_id' => null,            // jen u tokenu nevázaného na firmu
    'consumer_client_address' => ['street' => '[ulice provozovatele]', 'city' => '[obec]', 'zip' => '[PSČ]'],
    'branding_profile_id' => null,
    'poll_seconds' => 30,
    'video' => true,                         // převod videí a hlasu hostů (potřebuje ffmpeg: brew install ffmpeg)
    'ffmpeg' => 'ffmpeg',                    // případně plná cesta, např. /opt/homebrew/bin/ffmpeg (launchd nemá PATH z terminálu)
    'ffprobe' => 'ffprobe',
    'backup_dir' => '~/GratulomatZaloha',    // noční záloha DB + médií mimo Hostinger (null = vypnuto)
    'backup_hour' => 3,                      // po kolikáté hodině (čas Macu) se zálohuje
    'backup_keep_days' => 30,                // výpisy DB a smazané soubory se drží tolik dní
    'mp4' => true,                           // film z videoprezentace (Node.js + Chrome: cd worker/render && npm install)
    'node' => 'node',                        // plná cesta pro launchd, např. /opt/homebrew/bin/node
    'chrome' => null,                        // null = nainstalovaný Google Chrome; jinak cesta ke Chromu
    'render_headed' => false,                // true = nahrávat ve viditelném okně (s GPU bývá plynulejší)
    'render_codec' => 'h264',                // záznam: h264 (hardwarově, výchozí) | vp8 | vp9 – při trhání nebo rozmazání zkuste jiný
];
