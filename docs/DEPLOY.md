# Nasazení na Hostinger (Cloud Startup)

Zatím `main` → **gratulomat.cz** (v režimu Připravujeme). Po založení stagingu a nastavení proměnné
repozitáře `STAGING=1`: `main` → **staging.gratulomat.cz**, tag `v*` → **gratulomat.cz**. Nasazuje GitHub Actions
(`.github/workflows/ci.yml`) až po úspěšných testech: sestaví `vendor/`, nahraje archiv přes SSH
a spustí `scripts/deploy-remote.sh` (vydání do `releases/`, sdílené `.env` a `storage/`, migrace,
přepnutí symlinku `current`). Hostinger Git deploy se nepoužívá.

## Jednorázová příprava (pro každé prostředí)

1. **hPanel → Weby → Přidat web** `staging.gratulomat.cz` (u produkce `gratulomat.cz`), PHP **8.3**
   (rozšíření gd, exif, intl, zip, fileinfo). SSL zapnout.
2. **Databáze → MySQL**: nová databáze + uživatel (zvlášť pro staging a produkci).
3. **SSH přístup** zapnout (port 65002) a přidat veřejný klíč pro nasazování
   (`ssh-keygen -t ed25519 -f gratulomat-deploy`). Soukromý klíč patří do GitHub secrets.
4. Přes SSH:
   ```bash
   cd ~/domains/staging.gratulomat.cz
   mkdir -p shared releases
   nano shared/.env            # podle .env.example, viz níže
   mv public_html public_html.puvodni && ln -s current/public public_html
   ```
   (Než proběhne první nasazení, `public_html` ukazuje do prázdna – to je v pořádku.)
5. **GitHub → Settings → Environments** `staging` a `production`, v každém secrets:
   `SSH_HOST`, `SSH_PORT` (65002), `SSH_USER`, `SSH_KEY`, `DEPLOY_PATH`
   (např. `/home/u123456789/domains/staging.gratulomat.cz`). U `production` zapnout
   „Required reviewers“, ať tag nejde ven bez potvrzení. Volitelná proměnná `PHP_BIN`,
   pokud `php` v SSH není 8.3 (např. `/opt/alt/php83/usr/bin/php`).
6. **hPanel → Pokročilé → Cron Jobs**: typ *Custom*, každou minutu (`* * * * *`), příkaz
   `/bin/sh /home/u603009705/domains/gratulomat.cz/current/bin/cron.sh`
   (hPanel v příkazu cronu nepovoluje `>`, `&&` ap. – proto skript `bin/cron.sh`; chyby jdou do `storage/logs/cron-error.log`).
   Že běží, ukazuje back-office → Přehled → Plánovač a e-maily hostům.
   Plánovač spouští: `gratulomat:guest-mail` (každou minutu – pozvánky a připomínky po dávkách)
   a `gratulomat:archive` (denně 3:15 – upozornění 7 dní před koncem archivu, úklid médií 30 dní po něm).
   Ruční kontrola: `php artisan gratulomat:archive --dry-run`.
7. První nasazení: push do `main`. Po něm `php artisan key:generate` jen pokud `.env` nemá `APP_KEY`.

## Google Analytics

Do `shared/.env` produkce doplňte `GA_MEASUREMENT_ID=G-XXXXXXXXXX` (GA4 → Správce → Datové streamy). Na produkci (`APP_ENV=production`) je výchozí `G-9FDM6YD6RB`, jinde je měření vypnuté, dokud ID není v `.env`.
Měří se jen veřejný web (úvod, právní texty, průvodce, potvrzení objednávky) a až po souhlasu v liště cookies; stránky událostí a back-office ne.
Události: `purchase` (zaplacená objednávka: `value` včetně DPH v CZK, `tax`, `items`, `transaction_id` = číslo objednávky)
a `generate_lead` (Ochutnávka zdarma, VIP poptávka). Funnel v průvodci: `view_item` (dojití na Shrnutí) a `begin_checkout` (odeslání). Testovací objednávky a testeři se neměří.

## shared/.env (staging)

```
APP_NAME=Gratulomat
APP_ENV=staging
APP_KEY=base64:…            # php artisan key:generate --show (lokálně)
APP_DEBUG=false
APP_URL=https://staging.gratulomat.cz
APP_LOCALE=cs
APP_TIMEZONE=Europe/Prague

DB_CONNECTION=mysql
DB_HOST=localhost
DB_DATABASE=u123456789_gm_staging
DB_USERNAME=u123456789_gm_staging
DB_PASSWORD=…

SESSION_DRIVER=database
SESSION_LIFETIME=172800
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database

MAIL_MAILER=resend
RESEND_KEY=re_…
MAIL_FROM_ADDRESS=ahoj@gratulomat.cz
MAIL_FROM_NAME=Gratulomat

SITE_MODE=coming_soon
TESTER_CODES=BETA-…
```

Staging je navíc vhodné zamknout HTTP Basic Auth (hPanel → Zabezpečení → Ochrana adresářů
na `public_html`) – pozvánky testovacích událostí pak fungují jen pro ty, kdo heslo znají.
Pro betu Adamových 50 se proto použije **produkce v režimu Připravujeme** s událostí TEST.

## Beta Adamových 50 na produkci

```bash
cd ~/domains/gratulomat.cz/current
php artisan gratulomat:event adamovych-50 --title="Adamových 50" --name=Adam \
  --forms='{"dat":"Adamovi","acc":"Adama","voc":"Adame","gen":"Adama","loc":"Adamovi","ins":"Adamem","poss":"Adamových"}' \
  --year=1977 --date="2027-01-23 18:00" --test
php artisan gratulomat:import-adam50 adamovych-50 ~/domains/adam50.lescisin.cz/adam50-private/data
php artisan gratulomat:organizer adamovych-50 <váš e-mail>   # vypíše přihlašovací odkaz
```

Pak na adam50.lescisin.cz přesměrovat staré odkazy (`.htaccess` v kořeni webu):

```
RewriteEngine On
RewriteRule ^g/([A-Za-z0-9]+)$ https://gratulomat.cz/adamovych-50/g/$1 [R=301,L]
RewriteRule ^(.*)$ https://gratulomat.cz/adamovych-50 [R=302,L]
```

Datum oslavy (`--date`) upravte podle skutečnosti; jde změnit i později v databázi.

## Platby (Stripe)

1. Stripe Dashboard → Developers → API keys: zkopírujte **Secret key** (test: `sk_test_…`).
2. Developers → Webhooks → Add endpoint: `https://gratulomat.cz/api/stripe/webhook`, události
   `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.expired`,
   `charge.refunded`, `charge.dispute.created`. Zkopírujte **Signing secret** (`whsec_…`).
3. Na serveru do `shared/.env` doplňte `STRIPE_TEST_SECRET`, `STRIPE_TEST_WEBHOOK_SECRET` (a po spuštění
   `STRIPE_LIVE_*` z live režimu Stripe) a `WORKER_TOKEN` (např. `openssl rand -hex 32`, stejná hodnota
   ve `worker/config.php` na Mac Mini). Pak `php artisan config:cache`.

Dokud je web v režimu coming soon, objednávky jsou testovací (číslo `T-…`, příznak test u události)
a nevystavuje se doklad. Testovací karta: `4242 4242 4242 4242`, libovolné datum a CVC.

## Zálohy mimo Hostinger (worker na Mac Mini)

Worker každou noc po `backup_hour` stáhne přes API (token workeru) výpis databáze
(`/api/worker/backup/database`, gzip – mysqldump, bez něj výpis přes PDO) a zrcadlí soubory ze
`storage/app` (`media`, `private` = PDF dokladů, `music`, `branding`, `demo`; filmy MP4 ne – jdou vyrobit znovu).
Na Mac Mini do `backup_dir` (`db/` výpisy, `files/` zrcadlo, `_smazane/<datum>/` co zmizelo ze serveru).
Výpisy a smazané soubory se drží `backup_keep_days` (30) dní. Stav ukazuje back-office → Přehled.
Ruční záloha: `php worker/bin/backup.php`. Složku zálohy zahrňte do Time Machine.

Obnova databáze: `zcat gratulomat-….sql.gz | mysql -u USER -p DATABASE` (MySQL výpis), soubory zpět
do `shared/storage/app/` (např. `rsync` / SFTP).

## Ostré spuštění – kontrolní seznam

1. **Stripe live:** aktivovat účet (firma, bankovní účet, ověření identity), v live režimu
   Developers → API keys → Secret key `sk_live_…`; Webhooks → endpoint `https://gratulomat.cz/api/stripe/webhook`
   se stejnými událostmi jako v testu → `whsec_…`. Do `shared/.env`: `STRIPE_LIVE_SECRET`, `STRIPE_LIVE_WEBHOOK_SECRET`,
   pak `php artisan config:cache` (PHP 8.3).
2. **Právní údaje a texty:** back-office → Právní texty (identifikace provozovatele, obchodní podmínky,
   ochrana soukromí, pravidla pro hosty) – ideálně po kontrole právníkem.
3. **E-maily:** Resend – doména ověřená (SPF, DKIM, DMARC), zkušební e-mail dorazí mimo spam.
4. **Zálohy:** worker 1.4+, `backup_dir` v `config.php`, první `php worker/bin/backup.php`, Time Machine.
5. **Hlídání:** externí monitoring dostupnosti (např. UptimeRobot) na `https://gratulomat.cz/up` a `https://gratulomat.cz`.
6. **Bezpečnost:** `APP_ENV=production`, `APP_DEBUG=false`, `OPERATOR_EMAILS` jen správné adresy
   (přihlášení je odkazem do e-mailu → e-mailový účet provozovatele musí mít dvoufázové ověření).
7. **Přepnutí:** back-office → Režim webu → Spuštěno. Hned poté jedna skutečná objednávka (Párty),
   ověřit platbu, doklad z MyÚčta a e-maily; pak refundace přes Stripe a ověřit dobropis.
