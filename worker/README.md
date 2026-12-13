# Pomocný worker (Mac Mini)

Běží doma na Mac Mini bez veřejné adresy. Každých 30 s se ptá API Gratulomatu
(`GET /api/worker/jobs`, token workeru) a zpracuje úlohy:

| Úloha | Co dělá |
| --- | --- |
| `video` | převod videa / hlasu na H.264/AAC (ffmpeg) a náhled |
| `mp4` | film z videoprezentace: offline balíček → Kino v Chromu (`?render=1`) se zvukem → 1080p MP4, nahrání zpět po částech |
| `invoice` | daňový doklad v lokálním MyÚčtu (koncept → vystavit → uhrazeno → PDF) |
| `credit_note` | dobropis k dokladu při vrácení peněz |

Výsledky (soubory, číslo a PDF dokladu) nahrává zpět přes API.

## MyÚčto

- Token: MyÚčto → Firma → API tokeny → nový token, rozsah `read_write`, vázaný na firmu Gratulomat, expirace max. 730 dní.
- Token je jen v `worker/config.php` na Mac Mini, nikdy na Hostingeru ani v repozitáři.
- Staging používá samostatnou testovací firmu (vlastní token).
- Před ostrým provozem ověřit na testovací firmě, že `prices_include_vat: true` + cena včetně DPH dává 990 Kč = 818,18 + 171,82.

## Instalace na Mac Mini

1. **PHP a ffmpeg:** `brew install php ffmpeg` (PHP 8.1+ s curl), ověřit `php -v` a `ffmpeg -version`.
   V `config.php` uveďte plné cesty k `ffmpeg` a `ffprobe` (`which ffmpeg`), launchd nemá PATH z Homebrew.
1a. **Zálohy:** v `config.php` `backup_dir` (např. `~/GratulomatZaloha`) a `backup_hour`. Worker pak každou noc stáhne
   výpis databáze a nové soubory (média hostů, PDF dokladů). Ruční spuštění: `php worker/bin/backup.php`.
   Složku zahrňte do Time Machine.
1b. **Film MP4:** `brew install node`, nainstalovaný Google Chrome a ve složce `worker/render` jednou `npm install`.
   Kontrola zvuku: `php worker/bin/check.php --test-render` (4 s zkušební stránky s tónem → MP4, ověří obraz i zvuk).
   Když headless Chrome na Macu nahraje ticho, nastavte v `config.php` `render_headed => true`.
   Nahrávání trvá tak dlouho jako film sám; worker mezitím nezpracovává jiné úlohy (doklady počkají).
2. **Kód:** stačí složka `worker/` z repozitáře, např. `git clone https://github.com/adamlescisin/gratulomat.git ~/gratulomat`.
3. **Konfigurace:** `cp worker/config.example.php worker/config.php` a doplnit:
   - `gratulomat_token` = stejná hodnota jako `WORKER_TOKEN` v `shared/.env` na serveru (např. `openssl rand -hex 32`, na serveru pak `php artisan config:cache`),
   - `myucto_url` = adresa lokálního MyÚčta (např. `http://127.0.0.1:8080`),
   - `myucto_token` = `mi_pat_…` (rozsah `read_write`, vázaný na firmu),
   - `consumer_client_address` = adresa provozovatele pro souhrnného klienta „Koncoví zákazníci“.
   Soubor `config.php` je v `.gitignore`; tokeny nikam neposílejte.
4. **Kontrola:** `php worker/bin/check.php` (prostředí, MyÚčto, Gratulomat; nic nezpracuje).
   `php worker/bin/check.php --test-invoice` navíc založí v MyÚčtu **koncept** dokladu 990 Kč se slevou −198 Kč
   (ověří výpočet DPH při cenách s DPH i záporný řádek slevy); koncept pak v MyÚčtu smažte.
5. **Zkušební běh:** `php worker/bin/worker.php --once` (jeden průchod frontou).
6. **Služba (launchd):** zkopírovat `worker/launchd/cz.gratulomat.worker.plist` do `~/Library/LaunchAgents/`,
   nahradit `CESTA_K_REPO` (a cestu k php podle `which php`), pak
   `launchctl load -w ~/Library/LaunchAgents/cz.gratulomat.worker.plist`.
   Log: `tail -f /tmp/gratulomat-worker.log /tmp/gratulomat-worker.err`. Po aktualizaci kódu:
   `launchctl kickstart -k gui/$(id -u)/cz.gratulomat.worker`.
   Mac Mini nesmí usínat (Nastavení → Úspora energie → zabránit automatickému uspání).

Back-office (Přehled) ukazuje, kdy se worker naposledy ozval.

## Spuštění

```bash
cp worker/config.example.php worker/config.php   # doplnit tokeny
php worker/bin/worker.php                         # nebo launchd (viz níže)
```

Stav úloh je přímo stavem dokladu v Gratulomatu; když worker neběží, úlohy čekají
a back-office po 24 h upozorní.
