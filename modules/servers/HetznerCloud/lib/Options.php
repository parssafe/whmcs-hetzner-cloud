<?php
namespace WHMCS\Module\Server\HetznerCloud;
use WHMCS\Database\Capsule;

final class Options
{
    public static function shared($kind, array $items, array $profile, $pid = 0)
    {
        // Preserve the original location signature; translated labels are not group identity.
        $identity = $items;
        if ($kind === 'Location') { foreach ($identity as $key => &$item) { $item['label'] = $key; } unset($item); }
        if ($kind === 'IPv4') {
            foreach ($identity as $key => &$item) { $item['label'] = (string) $key === '1' ? 'Yes' : 'No'; } unset($item);
            foreach ($items as $key => &$item) { $item['label'] = self::ipv4Label($key); } unset($item);
        }
        $signature = hash('sha256', json_encode([$kind, $identity, $profile['currency'], $profile['source']], JSON_THROW_ON_ERROR));
        $priceSignature = hash('sha256', json_encode([$signature, $profile['rate'], $profile['markup']], JSON_THROW_ON_ERROR));
        $record = Runtime::read('option.' . $priceSignature) ?: Runtime::read('option.' . $signature);
        if (!empty($record['id'])) {
            $option = self::verify($record['id'], $kind); $id = (int) $option->id;
            $others = Capsule::table('tblproductconfiglinks')->where('gid', $option->gid)->where('pid', '!=', (int) $pid)->exists();
            if ($others && self::wouldReprice($id, $items, $profile)) { $id = self::cloneOption($option); }
            self::values($id, $items, $profile);
            Runtime::write('option.' . $priceSignature, ['id' => $id]);
            return $id;
        }
        $gid = Capsule::table('tblproductconfiggroups')->insertGetId(['name' => 'Hetzner Cloud - ' . $kind . ' - ' . substr($signature, 0, 8), 'description' => 'Managed by Hetzner Cloud']);
        $id = Capsule::table('tblproductconfigoptions')->insertGetId(['gid' => $gid, 'optionname' => $kind . '|' . $kind, 'optiontype' => 1, 'qtyminimum' => 0, 'qtymaximum' => 0, 'order' => 0, 'hidden' => 0]);
        self::values($id, $items, $profile);
        Runtime::write('option.' . $signature, ['id' => $id]);
        Runtime::write('option.' . $priceSignature, ['id' => $id]); return $id;
    }
    private static function wouldReprice($id, array $items, array $profile)
    {
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $id)->get() as $sub) {
            $key = explode('|', $sub->optionname, 2)[0];
            if (!isset($items[$key])) { continue; }
            $price = Capsule::table('tblpricing')->where(['type' => 'configoptions', 'relid' => $sub->id, 'currency' => $profile['currency']])->first();
            if (!$price) { return true; }
            foreach (['monthly'=>1,'quarterly'=>3,'semiannually'=>6,'annually'=>12,'biennially'=>24,'triennially'=>36] as $cycle => $months) {
                if (is_numeric($price->$cycle) && $price->$cycle >= 0
                    && (float) $price->$cycle !== (float) ProductManager::amount($items[$key]['cost'] * $months, $profile)) { return true; }
            }
        }
        return false;
    }
    private static function cloneOption($option)
    {
        $group = (array) Capsule::table('tblproductconfiggroups')->where('id', $option->gid)->first(); unset($group['id']);
        $gid = Capsule::table('tblproductconfiggroups')->insertGetId($group);
        $values = (array) $option; unset($values['id']); $values['gid'] = $gid;
        $id = Capsule::table('tblproductconfigoptions')->insertGetId($values);
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $option->id)->get() as $sub) {
            $values = (array) $sub; unset($values['id']); $values['configid'] = $id;
            $newId = Capsule::table('tblproductconfigoptionssub')->insertGetId($values);
            foreach (self::imagePrices($sub->id) as $price) { Capsule::table('tblpricing')->insert(['type'=>'configoptions','relid'=>$newId] + $price); }
        }
        return $id;
    }
    public static function verify($id, $kind)
    {
        $option = Capsule::table('tblproductconfigoptions')->where('id', (int) $id)->first();
        if (!$option || (int) $option->optiontype !== 1 || explode('|', $option->optionname)[0] !== $kind) { throw new \RuntimeException('The selected option is not a compatible ' . $kind . ' dropdown.'); }
        if (Capsule::table('tblproductconfigoptions')->where('gid', $option->gid)->where('id', '!=', $id)->exists()) { throw new \RuntimeException('The shared option group must contain only this option.'); }
        $foreign = Capsule::table('tblproductconfiglinks')->join('tblproducts', 'tblproducts.id', '=', 'tblproductconfiglinks.pid')
            ->where('tblproductconfiglinks.gid', $option->gid)->where('tblproducts.servertype', '!=', 'HetznerCloud')->exists();
        if ($foreign) { throw new \RuntimeException('This option group is linked to another module. Existing products were preserved.'); }
        return $option;
    }
    public static function values($id, array $items, array $profile)
    {
        $order = 0; $seen = [];
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $id)->get() as $sub) { $seen[explode('|', $sub->optionname)[0]] = $sub; }
        foreach ($items as $apiId => $item) {
            $values = ['configid' => (int) $id, 'optionname' => $apiId . '|' . $item['label'], 'sortorder' => $order++, 'hidden' => (int) $item['hidden']];
            if ($item['label'] === (string) $apiId && isset($seen[$apiId])) { $values['optionname'] = $seen[$apiId]->optionname; }
            if (isset($seen[$apiId])) { $sid = $seen[$apiId]->id; Capsule::table('tblproductconfigoptionssub')->where('id', $sid)->update($values); }
            else { $sid = Capsule::table('tblproductconfigoptionssub')->insertGetId($values); }
            ProductManager::price($sid, 'configoptions', $item['cost'], $profile);
        }
        foreach ($seen as $apiId => $sub) { if (!isset($items[$apiId])) { Capsule::table('tblproductconfigoptionssub')->where('id', $sub->id)->update(['hidden' => 1]); } }
    }
    public static function link($pid, $optionId, $repriceCurrency = 0)
    {
        return Capsule::connection()->transaction(function () use ($pid, $optionId, $repriceCurrency) { self::linkVerified($pid, $optionId, $repriceCurrency); });
    }
    private static function linkVerified($pid, $optionId, $repriceCurrency)
    {
        $option = Capsule::table('tblproductconfigoptions')->where('id', $optionId)->first(); $kind = explode('|', $option->optionname)[0];
        self::verify($optionId, $kind);
        $links = Capsule::table('tblproductconfiglinks')->join('tblproductconfigoptions', 'tblproductconfigoptions.gid', '=', 'tblproductconfiglinks.gid')
            ->where('tblproductconfiglinks.pid', $pid)->select('tblproductconfigoptions.*')->get();
        foreach ($links as $old) {
            if (explode('|', $old->optionname)[0] === $kind && (int) $old->gid !== (int) $option->gid) {
                self::verify($old->id, $kind);
                self::verifyMatchingPrices($old->id, $option->id, $repriceCurrency);
                self::migrateSelections($pid, $old->id, $option->id);
                Capsule::table('tblproductconfiglinks')->where(['pid' => $pid, 'gid' => $old->gid])->delete();
            }
        }
        if (!Capsule::table('tblproductconfiglinks')->where(['pid' => $pid, 'gid' => $option->gid])->exists()) { Capsule::table('tblproductconfiglinks')->insert(['pid' => $pid, 'gid' => $option->gid]); }
    }
    private static function verifyMatchingPrices($source, $target, $repriceCurrency)
    {
        $targets = [];
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $target)->get() as $sub) {
            $key = explode('|', $sub->optionname, 2)[0];
            if (isset($targets[$key])) { throw new \RuntimeException('Duplicate provider option values.'); }
            $targets[$key] = $sub->id;
        }
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $source)->get() as $sub) {
            $key = explode('|', $sub->optionname, 2)[0];
            if (!isset($targets[$key])) { continue; }
            $normalize = function ($id) use ($repriceCurrency) {
                $out = [];
                foreach (self::imagePrices($id) as $row) {
                    $currency = (int) $row['currency'];
                    if (isset($out[$currency])) { throw new \RuntimeException('Duplicate option currency prices.'); }
                    foreach ($row as $field => &$value) {
                        if ($field !== 'currency' && is_numeric($value)) {
                            $value = (string) (0 + $value);
                            if ($currency === (int) $repriceCurrency && in_array($field, ['monthly','quarterly','semiannually','annually','biennially','triennially'], true) && (float) $value >= 0) { $value = 'repriced'; }
                        }
                    }
                    unset($value); $out[$currency] = $row;
                }
                return $out;
            };
            if ($normalize($sub->id) !== $normalize($targets[$key])) { throw new \RuntimeException('Option prices, setup fees or billing cycles differ. Existing links and service selections were preserved.'); }
        }
    }
    private static function migrateSelections($pid, $source, $target)
    {
        $subs = [];
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $target)->get() as $sub) {
            $key = explode('|', $sub->optionname)[0];
            if (isset($subs[$key])) { throw new \RuntimeException('The target option has duplicate provider values.'); }
            $subs[$key] = $sub;
        }
        $rows = Capsule::table('tblhostingconfigoptions AS c')->join('tblhosting AS h', 'h.id', '=', 'c.relid')
            ->where('h.packageid', $pid)->where('c.configid', $source)->select('c.*')->get();
        foreach ($rows as $row) {
            $old = Capsule::table('tblproductconfigoptionssub')->where(['configid' => $source, 'id' => $row->optionid])->first();
            $new = $old ? ($subs[explode('|', $old->optionname)[0]] ?? null) : null;
            if (!$new || Capsule::table('tblhostingconfigoptions')->where(['relid' => $row->relid, 'configid' => $target])->exists()) {
                throw new \RuntimeException('Existing service option selections could not be safely rebound. No changes were made.');
            }
            Capsule::table('tblhostingconfigoptions')->where('id', $row->id)->update(['configid' => $target, 'optionid' => $new->id]);
        }
    }
    private static function locationSnapshot($id)
    {
        $items = [];
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $id)->get() as $sub) {
            [$key, $label] = array_pad(explode('|', $sub->optionname, 2), 2, '');
            if (isset($items[$key])) { throw new \RuntimeException('Duplicate location option values. Existing options were preserved.'); }
            $prices = [];
            foreach (Capsule::table('tblpricing')->where('type', 'configoptions')->where('relid', $sub->id)->orderBy('currency')->get() as $price) {
                $values = (array) $price; unset($values['id'], $values['type'], $values['relid']);
                $prices[(int) $price->currency] = array_map('strval', $values);
            }
            if (!$prices) { throw new \RuntimeException('Location option pricing is incomplete.'); }
            $items[$key] = ['label' => $label, 'hidden' => (bool) $sub->hidden, 'prices' => $prices];
        }
        ksort($items); return $items;
    }
    /** Availability sync never reprices existing options or changes a service's recurring amount. */
    public static function syncLocations($pid, array $locations, array $config, array $type, array $labels = [])
    {
        return Runtime::locked('shared-locations', function () use ($pid, $locations, $config, $type, $labels) {
            return Capsule::connection()->transaction(function () use ($pid, $locations, $config, $type, $labels) {
                $options = Capsule::table('tblproductconfiglinks')->join('tblproductconfigoptions AS o', 'o.gid', '=', 'tblproductconfiglinks.gid')
                    ->where('tblproductconfiglinks.pid', $pid)->where('o.optionname', 'like', 'Location|%')->select('o.*')->get();
                if ($options->count() !== 1) { throw new \RuntimeException('A unique Location option must be linked before catalog synchronization.'); }
                $old = self::verify($options->first()->id, 'Location'); $before = self::locationSnapshot($old->id); $desired = $before;
                foreach ($desired as $name => &$item) { $item['hidden'] = !isset($locations[$name]) || !$locations[$name]['available']; } unset($item);
                foreach ($locations as $name => $meta) {
                    if (isset($desired[$name])) { continue; }
                    if (!isset($config['profile'], $config['base_cost'])) { throw new \RuntimeException('A pricing profile is required for a new location. Existing options were preserved.'); }
                    if (($config['_catalog_currency'] ?? '') !== ($config['profile']['source'] ?? null)) { throw new \RuntimeException('Provider currency must match the saved exchange-rate profile before adding a priced location.'); }
                    $cost = Catalog::price($type, $name) - (float) $config['base_cost'];
                    $desired[$name] = ['label' => $labels[$name] ?? $name, 'hidden' => !$meta['available'], 'prices' => ProductManager::priceRows($cost, 'configoptions', $config['profile'])];
                }
                ksort($desired);
                if ($desired === $before) { return $old->id; }
                $hash = hash('sha256', json_encode($desired, JSON_THROW_ON_ERROR)); $saved = Runtime::read('locations.' . $hash); $id = (int) ($saved['id'] ?? 0);
                if ($id) { self::verify($id, 'Location'); if (self::locationSnapshot($id) !== $desired) { $id = 0; } }
                // Reuse a matching native group, including the original group when stock recovers.
                if (!$id) {
                    foreach (Capsule::table('tblproductconfigoptions')->where('optionname', 'like', 'Location|%')->get() as $candidate) {
                        try { self::verify($candidate->id, 'Location'); if (self::locationSnapshot($candidate->id) === $desired) { $id = (int) $candidate->id; break; } }
                        catch (\Throwable $e) { continue; }
                    }
                }
                if (!$id) {
                    $gid = Capsule::table('tblproductconfiggroups')->insertGetId(['name' => 'Hetzner Cloud - Location - ' . substr($hash, 0, 8), 'description' => 'Managed by Hetzner Cloud']);
                    $id = Capsule::table('tblproductconfigoptions')->insertGetId(['gid' => $gid, 'optionname' => 'Location|Location', 'optiontype' => 1, 'qtyminimum' => 0, 'qtymaximum' => 0, 'order' => 0, 'hidden' => 0]);
                    $order = 0;
                    foreach ($desired as $name => $item) {
                        $sub = Capsule::table('tblproductconfigoptionssub')->insertGetId(['configid' => $id, 'optionname' => $name . '|' . $item['label'], 'sortorder' => $order++, 'hidden' => (int) $item['hidden']]);
                        foreach ($item['prices'] as $values) { Capsule::table('tblpricing')->insert(['type' => 'configoptions', 'relid' => $sub] + $values); }
                    }
                }
                self::link($pid, $id); Runtime::write('locations.' . $hash, ['id' => $id]); return $id;
            });
        });
    }
    public static function relabelLocations(array $labels)
    {
        return Runtime::locked('shared-locations', function () use ($labels) {
            return Capsule::connection()->transaction(function () use ($labels) {
                $groups = Capsule::table('tblproductconfiglinks')->join('tblproducts AS p', 'p.id', '=', 'tblproductconfiglinks.pid')
                    ->where('p.servertype', 'HetznerCloud')->pluck('tblproductconfiglinks.gid')->all();
                foreach (Capsule::table('tblproductconfigoptions')->whereIn('gid', $groups)->where('optionname', 'like', 'Location|%')->get() as $option) {
                    try { self::verify($option->id, 'Location'); } catch (\RuntimeException $e) { continue; }
                    foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $option->id)->get() as $sub) {
                        $key = explode('|', $sub->optionname, 2)[0];
                        if (!isset($labels[$key]) || $labels[$key] === $key) { continue; }
                        $name = $key . '|' . $labels[$key];
                        if ($sub->optionname !== $name) { Capsule::table('tblproductconfigoptionssub')->where('id', $sub->id)->update(['optionname' => $name]); }
                    }
                }
            });
        });
    }
    public static function ipv4Label($value)
    {
        return (string) $value === '1' ? "\u{0628}\u{0644}\u{0647}" : "\u{0646}\u{06CC}\u{0627}\u{0632} \u{0646}\u{062F}\u{0627}\u{0631}\u{0645}";
    }
    public static function relabelIpv4()
    {
        return Runtime::locked('shared-ipv4', function () {
            return Capsule::connection()->transaction(function () {
                $groups = Capsule::table('tblproductconfiglinks')->join('tblproducts AS p', 'p.id', '=', 'tblproductconfiglinks.pid')
                    ->where('p.servertype', 'HetznerCloud')->pluck('tblproductconfiglinks.gid')->all();
                foreach (Capsule::table('tblproductconfigoptions')->whereIn('gid', $groups)->where('optionname', 'like', 'IPv4|%')->get() as $option) {
                    self::verify($option->id, 'IPv4');
                    foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $option->id)->get() as $sub) {
                        $key = explode('|', $sub->optionname, 2)[0];
                        if (!in_array($key, ['1', '0'], true)) { continue; }
                        Capsule::table('tblproductconfigoptionssub')->where('id', $sub->id)->update(['optionname' => $key . '|' . self::ipv4Label($key)]);
                    }
                }
            });
        });
    }
    public static function syncImages($api, $chosenId = 0, $force = false)
    {
        $items = []; $architectures = []; $images = Catalog::get($api, 'images', $force);
        foreach ($images as $image) {
            if (($image['type'] ?? '') !== 'system' || ($image['status'] ?? '') !== 'available' || !empty($image['deprecated']) || !empty($image['deprecation'])) { continue; }
            if (!in_array($image['architecture'] ?? '', ['x86', 'arm'], true)) { continue; }
            $architectures[$image['architecture']] = true;
            $items[(string) $image['id']] = ['label' => $image['description'] . ' (' . $image['architecture'] . ')', 'cost' => 0, 'hidden' => false];
        }
        if (!$items) { throw new \RuntimeException('No verified system images were returned. Existing OS options were preserved.'); }
        $types = array_column(Catalog::get($api, 'types', $force), null, 'id');
        if (!$types) { throw new \RuntimeException('Plan architectures could not be verified. Existing OS options were preserved.'); }
        foreach ($types as $type) {
            if (!in_array($type['architecture'] ?? '', ['x86', 'arm'], true)) { throw new \RuntimeException('Plan architectures could not be verified. Existing OS options were preserved.'); }
            $architectures[$type['architecture']] = true;
        }
        $profile = ['currency' => (int) Capsule::table('tblcurrencies')->orderBy('id')->value('id'), 'rate' => 1, 'markup' => 0, 'source' => ''];
        return Runtime::locked('shared-os', function () use ($chosenId, $items, $profile, $images, $types, $architectures) {
            return Capsule::connection()->transaction(function () use ($chosenId, $items, $profile, $images, $types, $architectures) {
                $saved = Runtime::read('shared.os'); $id = (int) $chosenId ?: (int) ($saved['id'] ?? 0);
                $groups = $saved['architectures'] ?? [];
                // Reuse the administrator's existing option and its native IDs for its original architecture.
                $baseArch = $id ? (Runtime::read('os.arch.' . $id)['architecture'] ?? 'x86') : 'x86';
                if (!$id) { $id = self::newImageOption($baseArch); }
                self::verify($id, 'OS Image'); $groups[$baseArch] = $id;
                foreach ($architectures + array_fill_keys(array_keys($groups), true) as $arch => $_) {
                    if (!in_array($arch, ['x86', 'arm'], true)) { throw new \RuntimeException('Unknown OS option architecture.'); }
                    if (empty($groups[$arch])) { $groups[$arch] = self::newImageOption($arch); self::copyImageValues($id, $groups[$arch]); }
                    self::verify($groups[$arch], 'OS Image');
                    Runtime::write('os.arch.' . $groups[$arch], ['architecture' => $arch]);
                    self::imageValues($groups[$arch], $items, $profile);
                    OsPolicy::synced($groups[$arch], $images);
                }
                Runtime::write('shared.os', ['id' => $id, 'architectures' => $groups]);
                foreach (ProductManager::products() as $product) {
                    $config = Runtime::read('product.' . $product->id); $type = $types[$config['type'] ?? 0] ?? null;
                    if (!$type || !in_array($type['architecture'] ?? '', ['x86', 'arm'], true)) { continue; }
                    self::linkImages($product->id, $type);
                }
                return $id;
            });
        });
    }
    private static function newImageOption($arch)
    {
        $gid = Capsule::table('tblproductconfiggroups')->insertGetId(['name' => 'Hetzner Cloud - OS Image - ' . $arch, 'description' => 'Managed by Hetzner Cloud']);
        return Capsule::table('tblproductconfigoptions')->insertGetId(['gid' => $gid, 'optionname' => 'OS Image|OS Image', 'optiontype' => 1, 'qtyminimum' => 0, 'qtymaximum' => 0, 'order' => 0, 'hidden' => 0]);
    }
    private static function imageValues($id, array $items, array $profile)
    {
        $seen = []; $order = 0;
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $id)->get() as $sub) {
            $value = explode('|', $sub->optionname)[0];
            if (isset($seen[$value])) { throw new \RuntimeException('Duplicate OS image values. Existing options were preserved.'); }
            $seen[$value] = $sub;
        }
        foreach ($items as $value => $item) {
            if (isset($seen[$value])) {
                // Preserve existing labels (including order-form customization), IDs and all pricing.
                Capsule::table('tblproductconfigoptionssub')->where('id', $seen[$value]->id)->update(['hidden' => 0, 'sortorder' => $order++]);
            } else {
                $sub = Capsule::table('tblproductconfigoptionssub')->insertGetId(['configid' => $id, 'optionname' => $value . '|' . $item['label'], 'hidden' => 0, 'sortorder' => $order++]);
                ProductManager::price($sub, 'configoptions', 0, $profile);
            }
        }
        foreach ($seen as $value => $sub) { if (!isset($items[$value])) { Capsule::table('tblproductconfigoptionssub')->where('id', $sub->id)->update(['hidden' => 1]); } }
    }
    private static function copyImageValues($source, $target)
    {
        self::verify($source, 'OS Image'); self::verify($target, 'OS Image');
        $targetRows = [];
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $target)->get() as $sub) {
            $value = explode('|', $sub->optionname)[0];
            if (isset($targetRows[$value])) { throw new \RuntimeException('Duplicate OS image values.'); }
            $targetRows[$value] = $sub;
        }
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $source)->get() as $sub) {
            $value = explode('|', $sub->optionname)[0];
            $prices = self::imagePrices($sub->id);
            if (isset($targetRows[$value])) {
                if ($prices !== self::imagePrices($targetRows[$value]->id)) { throw new \RuntimeException('OS option prices differ. Existing product links and prices were preserved.'); }
                continue;
            }
            $values = (array) $sub; unset($values['id']); $values['configid'] = $target; $values['hidden'] = 1;
            $newId = Capsule::table('tblproductconfigoptionssub')->insertGetId($values);
            foreach ($prices as $price) { Capsule::table('tblpricing')->insert(['type' => 'configoptions', 'relid' => $newId] + $price); }
            $targetRows[$value] = (object) ['id' => $newId];
        }
    }
    private static function imagePrices($subId)
    {
        $prices = [];
        foreach (Capsule::table('tblpricing')->where(['type' => 'configoptions', 'relid' => $subId])->orderBy('currency')->get() as $price) {
            $row = (array) $price; unset($row['id'], $row['type'], $row['relid']);
            $prices[] = array_map(function ($v) { return $v === null ? null : (string) $v; }, $row);
        }
        return $prices;
    }
    public static function linkImages($pid, array $type)
    {
        $arch = $type['architecture'] ?? ''; $id = Runtime::read('shared.os')['architectures'][$arch] ?? 0;
        if (!$id || !in_array($arch, ['x86', 'arm'], true) || (Runtime::read('os.arch.' . $id)['architecture'] ?? '') !== $arch) {
            throw new \RuntimeException('Synchronize the OS catalog before linking this plan architecture.');
        }
        return Capsule::connection()->transaction(function () use ($pid, $id) {
            $old = Capsule::table('tblproductconfiglinks')->join('tblproductconfigoptions AS o', 'o.gid', '=', 'tblproductconfiglinks.gid')
                ->where('tblproductconfiglinks.pid', $pid)->select('o.*')->get();
            foreach ($old as $option) {
                if (explode('|', $option->optionname)[0] === 'OS Image' && (int) $option->id !== (int) $id) {
                    // Retired selections must remain representable during the native link migration.
                    self::copyImageValues($option->id, $id);
                }
            }
            self::link($pid, $id);
        });
    }
}
