<?php

namespace App\Domain\Pricing;

use App\Models\Setting;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Ceník tarifů a doplňků udržovaný provozovatelem v back-office (Ceník).
 *
 * Pro každý tarif i doplněk (fotokniha, archiv, balíček hostů): základní cena v Kč s DPH
 * a volitelná plošná sleva v % platná do data (včetně, pražský čas). Výchozí hodnoty jsou
 * v config/gratulomat.php. apply() promítne účinné ceny do config('gratulomat.plans.*.price')
 * a config('gratulomat.addons.*.price'), takže je používá PricingService, navýšení tarifu,
 * landing page, administrace i konfigurátor.
 */
final class PriceList
{
    public const SETTING = 'plan_prices';

    public const ADDON_SETTING = 'addon_prices';

    public const HISTORY = 'plan_prices_history';

    /** Ceny tarifů pro aktuální okamžik: list_price, sale_percent, sale_until, price (účinná), sale_active. */
    public static function rows(?CarbonInterface $now = null): array
    {
        return self::build('plans', self::SETTING, $now);
    }

    /** Totéž pro doplňky (guest_pack, archive_year, photobook). */
    public static function addonRows(?CarbonInterface $now = null): array
    {
        return self::build('addons', self::ADDON_SETTING, $now);
    }

    private static function build(string $group, string $setting, ?CarbonInterface $now): array
    {
        $now ??= now();
        $stored = (array) Setting::get($setting, []);
        $rows = [];
        foreach (config("gratulomat.$group") as $code => $item) {
            $s = (array) ($stored[$code] ?? []);
            $list = (int) ($s['price'] ?? $item['list_price'] ?? $item['price']);
            $percent = (int) ($s['sale_percent'] ?? 0);
            $until = $s['sale_until'] ?? null;
            $active = $percent > 0 && $list > 0 && $until && $now->copy()->timezone('Europe/Prague')->toDateString() <= $until;
            $rows[$code] = [
                'name' => $item['name'],
                'list_price' => $list,
                'sale_percent' => $percent,
                'sale_until' => $until,
                'sale_active' => $active,
                'price' => $active ? self::discounted($list, $percent) : $list,
            ];
        }

        return $rows;
    }

    /** Cena po slevě, zaokrouhlená na celé koruny. */
    public static function discounted(int $list, int $percent): int
    {
        return (int) round($list * (100 - min(100, max(0, $percent))) / 100);
    }

    /** Přepíše ceny tarifů v konfiguraci aktuálního požadavku. Idempotentní. */
    public static function apply(?CarbonInterface $now = null): void
    {
        foreach (['plans' => self::rows($now), 'addons' => self::addonRows($now)] as $group => $rows) {
            foreach ($rows as $code => $r) {
                config([
                    "gratulomat.$group.$code.list_price" => $r['list_price'],
                    "gratulomat.$group.$code.price" => $r['price'],
                    "gratulomat.$group.$code.sale" => $r['sale_active'] ? ['percent' => $r['sale_percent'], 'until' => $r['sale_until']] : null,
                ]);
            }
        }
    }

    /**
     * Uloží ceník a zapíše změnu do historie (posledních 50 záznamů).
     *
     * @param  array<string, array{price:int, sale_percent:?int, sale_until:?string}>  $data  tarify
     * @param  array<string, array{price:int, sale_percent:?int, sale_until:?string}>|null  $addons  doplňky (null = beze změny)
     */
    public static function save(array $data, string $by, ?array $addons = null): void
    {
        $changes = self::store('plans', self::SETTING, self::rows(), $data);
        if ($addons !== null) {
            $changes = [...$changes, ...self::store('addons', self::ADDON_SETTING, self::addonRows(), $addons)];
        }
        if ($changes) {
            $history = (array) Setting::get(self::HISTORY, []);
            array_unshift($history, ['at' => now()->toIso8601String(), 'by' => $by, 'changes' => $changes]);
            Setting::put(self::HISTORY, array_slice($history, 0, 50));
        }
        self::apply();
    }

    /** Uloží jednu skupinu a vrátí popis změn pro historii. */
    private static function store(string $group, string $setting, array $before, array $data): array
    {
        $clean = [];
        foreach (array_keys(config("gratulomat.$group")) as $code) {
            if (! isset($data[$code])) {
                continue;
            }
            $percent = (int) ($data[$code]['sale_percent'] ?? 0);
            $clean[$code] = [
                'price' => (int) $data[$code]['price'],
                'sale_percent' => $percent > 0 ? $percent : null,
                'sale_until' => $percent > 0 ? ($data[$code]['sale_until'] ?? null) : null,
            ];
        }
        Setting::put($setting, $clean);

        $changes = [];
        foreach ($clean as $code => $c) {
            $b = $before[$code];
            if ($b['list_price'] !== $c['price'] || (int) $b['sale_percent'] !== (int) $c['sale_percent'] || $b['sale_until'] !== $c['sale_until']) {
                $changes[] = $b['name'].': '.self::describe($b['list_price'], $b['sale_percent'], $b['sale_until']).' → '.self::describe($c['price'], $c['sale_percent'], $c['sale_until']);
            }
        }

        return $changes;
    }

    public static function describe(int $price, ?int $percent, ?string $until): string
    {
        $s = number_format($price, 0, ',', ' ').' Kč';

        return $percent ? $s." (−{$percent} % do ".Carbon::parse($until)->format('j. n. Y').')' : $s;
    }
}
