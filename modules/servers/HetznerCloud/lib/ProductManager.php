<?php
namespace WHMCS\Module\Server\HetznerCloud;
use WHMCS\Database\Capsule;

final class ProductManager
{
    public static function products()
    {
        return Capsule::table('tblproducts')->where('servertype', 'HetznerCloud')->orderBy('id')->get()->all();
    }
    public static function profile(array $input)
    {
        $currency = (int) ($input['currency'] ?? 0); $rate = $input['rate'] ?? ''; $markup = $input['markup'] ?? '';
        if (!Capsule::table('tblcurrencies')->where('id', $currency)->exists() || !is_numeric($rate) || $rate <= 0 || $rate > 1e12
            || !is_numeric($markup) || $markup < 0 || $markup > 1000) { throw new \InvalidArgumentException('Select a currency, a positive exchange rate and markup between 0 and 1000%.'); }
        return ['currency' => $currency, 'rate' => (float) $rate, 'markup' => (float) $markup, 'source' => (string) ($input['source'] ?? '')];
    }
    public static function amount($cost, array $profile)
    {
        $amount = (float) $cost * $profile['rate'] * (1 + $profile['markup'] / 100);
        if (!is_finite($amount) || $amount < 0 || $amount >= 1e12) { throw new \RuntimeException('The converted price is outside WHMCS limits.'); }
        return number_format(round($amount, 2), 2, '.', '');
    }
    public static function begin($accountId, $group, array $profile, array $selected = [])
    {
        if (!Capsule::table('tblproductgroups')->where('id', (int) $group)->exists()) { throw new \InvalidArgumentException('Select an existing WHMCS product group.'); }
        $api = Accounts::api($accountId, true); $pricing = Catalog::get($api, 'pricing', true);
        if ($profile['source'] !== $pricing['currency']) { throw new \RuntimeException('The exchange rate currency must match the provider currency (' . $pricing['currency'] . ').'); }
        $types = Catalog::get($api, 'types', true); $items = [];
        foreach ($types as $type) { if (Catalog::locations($type) && (!$selected || in_array((int) $type['id'], array_map('intval', $selected), true))) { $items[] = (int) $type['id']; } }
        if (!$items) { throw new \RuntimeException('No compatible plans were selected.'); }
        $job = ['id' => bin2hex(random_bytes(16)), 'account' => (int) $accountId, 'group' => (int) $group,
            'profile' => $profile, 'items' => $items, 'cursor' => 0, 'results' => [], 'owner' => (int) $_SESSION['adminid'], 'started' => time()];
        return Runtime::locked('product-import', function () use ($job) {
            $old = Runtime::read('import');
            if ($old && empty($old['cancelled']) && time() - ($old['started'] ?? 0) < 86400 && ($old['cursor'] ?? 0) < count($old['items'] ?? [])) {
                throw new \RuntimeException('An import is unfinished. Resume it before starting a different import.');
            }
            Runtime::write('import', $job); return $job;
        });
    }
    public static function batch($id)
    {
        return Runtime::locked('product-import', function () use ($id) {
            $job = Runtime::read('import');
            if (!is_string($id) || !hash_equals($job['id'] ?? '', $id) || (int) ($job['owner'] ?? 0) !== (int) $_SESSION['adminid']) { throw new \RuntimeException('Import ownership could not be verified.'); }
            if (!empty($job['cancelled'])) { throw new \RuntimeException('This import was cancelled. Already synchronized products were preserved.'); }
            if (time() - $job['started'] > 86400) { throw new \RuntimeException('This import preview expired. Start a fresh import.'); }
            $api = Accounts::api($job['account'], true); $types = Catalog::get($api, 'types'); $pricing = Catalog::get($api, 'pricing');
            if ($pricing['currency'] !== $job['profile']['source']) { throw new \RuntimeException('Provider currency changed. No prices were updated.'); }
            $typeMap = array_column($types, null, 'id');
            $labels = Catalog::locationLabels($api);
            Options::relabelLocations($labels);
            Catalog::get($api, 'images');
            Options::syncImages($api);
            $end = min(count($job['items']), $job['cursor'] + 5);
            for ($i = $job['cursor']; $i < $end; $i++) {
                $type = $typeMap[$job['items'][$i]] ?? null;
                if (!$type) { throw new \RuntimeException('A plan disappeared from the verified catalog. Refresh the import.'); }
                $pid = self::importType($api, $type, $pricing, $job['group'], $job['profile'], $labels);
                $job['results'][(string) $type['id']] = $pid; $job['cursor'] = $i + 1;
                Runtime::write('import', $job);
            }
            return ['id' => $job['id'], 'done' => $job['cursor'], 'total' => count($job['items']), 'products' => array_values($job['results'])];
        });
    }
    public static function cancel($id)
    {
        Runtime::locked('product-import', function () use ($id) {
            $job = Runtime::read('import');
            if (!is_string($id) || !hash_equals($job['id'] ?? '', $id) || (int) ($job['owner'] ?? 0) !== (int) $_SESSION['adminid']) { throw new \RuntimeException('Import ownership could not be verified.'); }
            $job['cancelled'] = true; Runtime::write('import', $job);
        });
    }
    private static function importType($api, array $type, array $pricing, $group, array $profile, array $labels)
    {
        return Capsule::connection()->transaction(function () use ($api, $type, $pricing, $group, $profile, $labels) {
            $pid = 0;
            foreach (self::products() as $product) { if ((int) (Runtime::read('product.' . $product->id)['type'] ?? 0) === (int) $type['id']) { $pid = (int) $product->id; break; } }
            $locations = Catalog::locations($type); $costs = [];
            foreach ($locations as $location => $meta) { $costs[$location] = Catalog::price($type, $location); }
            $base = min($costs); $location = array_search($base, $costs, true);
            if (!$pid) {
                $pid = Capsule::table('tblproducts')->insertGetId(['type' => 'server', 'gid' => (int) $group, 'name' => strtoupper($type['name']),
                    'description' => (int) $type['cores'] . ' vCPU / ' . $type['memory'] . ' GB RAM / ' . $type['disk'] . ' GB Disk / ' . $type['architecture'],
                    'hidden' => 1, 'servertype' => 'HetznerCloud', 'paytype' => 'recurring', 'autosetup' => 'payment',
                    'stockcontrol' => 1, 'qty' => 0]);
            }
            $config = Runtime::read('product.' . $pid);
            $config = array_merge($config, ['type' => (int) $type['id'], 'location' => $location, 'profile' => $profile,
                'base_cost' => $base, 'catalog_account' => $api->accountId]);
            Runtime::write('product.' . $pid, $config);
            self::price($pid, 'product', $base, $profile);
            $locItems = [];
            foreach ($costs as $name => $cost) { $locItems[$name] = ['label' => $labels[$name] ?? $name, 'cost' => $cost - $base, 'hidden' => !$locations[$name]['available']]; }
            $locOption = Options::shared('Location', $locItems, $profile, $pid);
            Options::link($pid, $locOption, $profile['currency']);
            $v4Costs = array_map(function ($name) use ($pricing) { return Catalog::ipv4Price($pricing, $name); }, array_keys($locations));
            if (max($v4Costs) - min($v4Costs) > 0.000001) { throw new \RuntimeException('IPv4 prices differ across locations. Split this plan into location-specific products before importing.'); }
            $ipv4 = Options::shared('IPv4', ['1' => ['label' => 'Yes', 'cost' => reset($v4Costs), 'hidden' => false], '0' => ['label' => 'No', 'cost' => 0, 'hidden' => false]], $profile, $pid);
            Options::link($pid, $ipv4, $profile['currency']);
            Options::linkImages($pid, $type);
            self::stock($pid, $type);
            return $pid;
        });
    }
    public static function price($id, $kind, $cost, array $profile)
    {
        foreach (self::priceRows($cost, $kind, $profile) as $values) {
            $key = ['type' => $kind, 'relid' => (int) $id, 'currency' => (int) $values['currency']]; unset($values['currency']);
            $existing = Capsule::table('tblpricing')->where($key)->lockForUpdate()->first();
            if (!$existing) { Capsule::table('tblpricing')->insert($key + $values); continue; }
            if ((int) $key['currency'] !== $profile['currency']) { continue; }
            $changes = [];
            foreach (['monthly' => 1, 'quarterly' => 3, 'semiannually' => 6, 'annually' => 12, 'biennially' => 24, 'triennially' => 36] as $cycle => $months) {
                if (is_numeric($existing->$cycle) && (float) $existing->$cycle >= 0) { $changes[$cycle] = self::amount($cost * $months, $profile); }
            }
            if ($changes) { Capsule::table('tblpricing')->where('id', $existing->id)->update($changes); }
        }
    }
    public static function priceRows($cost, $kind, array $profile)
    {
        $values = ['msetupfee' => 0, 'qsetupfee' => 0, 'ssetupfee' => 0, 'asetupfee' => 0, 'bsetupfee' => 0, 'tsetupfee' => 0,
            'monthly' => self::amount($cost, $profile), 'quarterly' => -1, 'semiannually' => -1, 'annually' => -1, 'biennially' => -1, 'triennially' => -1];
        if ($kind === 'configoptions') {
            foreach (['quarterly' => 3, 'semiannually' => 6, 'annually' => 12, 'biennially' => 24, 'triennially' => 36] as $cycle => $months) { $values[$cycle] = self::amount($cost * $months, $profile); }
        }
        $rows = [];
        foreach (Capsule::table('tblcurrencies')->orderBy('id')->get() as $currency) {
            $v = (int) $currency->id === $profile['currency'] || (float) $cost === 0.0 ? $values : array_fill_keys(array_keys($values), -1);
            $rows[(int) $currency->id] = array_map('strval', ['currency' => (int) $currency->id] + $v);
        }
        return $rows;
    }
    public static function stock($pid, array $type)
    {
        $locations = Catalog::locations($type); $available = array_filter($locations, function ($l) { return $l['available']; });
        Capsule::table('tblproducts')->where('id', (int) $pid)->where('servertype', 'HetznerCloud')->update(['stockcontrol' => $available ? 0 : 1, 'qty' => 0]);
    }
    public static function saveMapping($pid, $account, $typeId, $location, $api = null)
    {
        if (!Capsule::table('tblproducts')->where('id', $pid)->where('servertype', 'HetznerCloud')->exists()) { throw new \RuntimeException('Select a Hetzner Cloud product.'); }
        $catalogAccount = (int) $account ?: Accounts::defaultId();
        $api = $api ?: Accounts::api($catalogAccount, true);
        if ((int) $api->accountId !== $catalogAccount) { throw new \RuntimeException('Catalog account mismatch.'); }
        $type = Catalog::find($api, 'types', $typeId, true);
        if (!in_array($type['architecture'] ?? '', ['x86', 'arm'], true)) { throw new \RuntimeException('The selected plan architecture could not be verified.'); }
        if (!isset(Catalog::locations($type)[$location])) { throw new \RuntimeException('This location is not supported by the selected plan.'); }
        Options::syncImages($api);
        Runtime::locked('shared-os', function () use ($pid, $account, $type, $location, $catalogAccount) {
            Capsule::connection()->transaction(function () use ($pid, $account, $type, $location, $catalogAccount) {
                $old = Runtime::read('product.' . $pid);
                Options::linkImages($pid, $type);
                Runtime::write('product.' . $pid, array_merge($old, ['account' => (int) $account, 'type' => (int) $type['id'], 'location' => $location, 'catalog_account' => $catalogAccount]));
            });
        });
    }
    public static function syncStock($account, $api = null)
    {
        $api = $api ?: Accounts::api($account); $catalog = Catalog::get($api, 'types', true); $results = [];
        if (!$catalog) { throw new \RuntimeException('The plan catalog is empty. Existing stock and location options were preserved.'); }
        $types = array_column($catalog, null, 'id');
        $labels = [];
        try { $labels = Catalog::locationLabels($api); Options::relabelLocations($labels); }
        catch (\Throwable $e) { Runtime::audit(0, 'LocationLabels', 'preserved'); }
        try { $currency = Catalog::get($api, 'pricing')['currency'] ?? ''; }
        catch (\Throwable $e) { $currency = ''; }
        foreach (self::products() as $p) {
            $config = Runtime::read('product.' . $p->id);
            $config['_catalog_currency'] = $currency;
            $effective = (int) ($config['account'] ?? 0) ?: Accounts::defaultId();
            if ($effective !== (int) $account) { continue; }
            if (empty($config['type'])) { $results[] = '#' . $p->id . ': unmapped; preserved'; continue; }
            $type = $types[$config['type']] ?? ['locations' => []];
            $locations = Catalog::locations($type);
            self::stock($p->id, $type);
            try { Options::syncLocations($p->id, $locations, $config, $type, $labels); $results[] = '#' . $p->id . ': stock and locations verified'; }
            catch (\Throwable $e) { $results[] = '#' . $p->id . ': stock verified; location sync preserved'; Runtime::audit(0, 'LocationSync', 'preserved'); }
        }
        return $results;
    }
}
