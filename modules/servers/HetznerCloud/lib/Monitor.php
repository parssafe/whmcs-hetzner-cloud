<?php
namespace WHMCS\Module\Server\HetznerCloud;
use WHMCS\Database\Capsule;

final class Monitor
{
    const TEMPLATE = 'Hetzner Cloud Traffic Warning';
    public static function emailTemplate()
    {
        $n = Runtime::notifications();
        Capsule::table('tblemailtemplates')->updateOrInsert(['name' => self::TEMPLATE, 'language' => ''], ['type' => 'product', 'custom' => 1,
            'subject' => $n['subject'] ?? 'Traffic warning for your cloud server', 'message' => $n['body'] ?? '<p>Outbound traffic usage: {$traffic_percent}%.</p>', 'disabled' => 0]);
    }
    public static function run(callable $factory = null)
    {
        $makeApi = $factory ?: function ($id, $budget) { return Accounts::api($id, false, $budget); };
        $lock = Runtime::lock('monitor'); if ($lock === '') { return; }
        try {
            $state = Runtime::read('monitor'); if (($state['at'] ?? 0) > time() - 240) { return; }
            $rows = Capsule::table('mod_hetznercloud_services')->where('terminated', false)->where('service_id', '>', (int) ($state['cursor'] ?? 0))->orderBy('service_id')->limit(100)->get();
            $cursor = (int) ($state['cursor'] ?? 0); $processed = 0; $deadline = microtime(true) + 18; $inventory = []; $failedAccounts = [];
            foreach ($rows as $row) {
                if (microtime(true) >= $deadline - 2) { break; }
                $cursor = (int) $row->service_id; $processed++;
                try {
                    $service = Capsule::table('tblhosting')->where('id', $row->service_id)->first();
                    if (!$service || in_array($service->domainstatus, ['Terminated', 'Cancelled', 'Fraud'], true)) { continue; }
                    NativeService::mirror($row->service_id);
                    if ($service->domainstatus !== 'Active') {
                        $op = Runtime::read('operation.' . $row->service_id);
                        if (in_array($op['state'] ?? '', ['sending', 'running', 'uncertain'], true)) {
                            Operations::poll($row->service_id, $makeApi($row->account_id, min(8, max(2, $deadline - microtime(true)))));
                        }
                        continue;
                    }
                    if (!$row->server_id) {
                        Operations::poll($row->service_id, $makeApi($row->account_id, min(8, max(2, $deadline - microtime(true)))));
                        continue;
                    }
                    // Operation reconciliation must not depend on a successful bulk traffic inventory.
                    $op = Runtime::read('operation.' . $row->service_id);
                    $pending = in_array($op['state'] ?? '', ['sending', 'running', 'uncertain'], true);
                    if ($pending) { Operations::poll($row->service_id, $makeApi($row->account_id, min(8, max(2, $deadline - microtime(true))))); }
                    if (isset($failedAccounts[$row->account_id])) { continue; }
                    if (!isset($inventory[$row->account_id])) {
                        try {
                            $bulk = $makeApi($row->account_id, min(12, max(2, $deadline - microtime(true))));
                            $inventory[$row->account_id] = array_column($bulk->all('/servers', 'servers'), null, 'id');
                        } catch (\Throwable $e) { $failedAccounts[$row->account_id] = true; throw $e; }
                    }
                    $api = $makeApi($row->account_id, min(8, max(2, $deadline - microtime(true))));
                    if (!$pending) { Operations::poll($row->service_id, $api); }
                    $server = $inventory[$row->account_id][$row->server_id] ?? null;
                    if (!is_array($server)) { throw new \RuntimeException('Bound VM was not found in the verified account inventory.'); }
                    self::observe($row, $api, $server);
                } catch (\Throwable $e) { Runtime::audit($row->service_id, 'Monitor', 'verification_failed'); }
            }
            Runtime::write('monitor', ['at' => time(), 'cursor' => $processed < count($rows) || count($rows) === 100 ? $cursor : 0]);
            $stock = Runtime::read('stock.cron');
            if (($stock['at'] ?? 0) < time() - 3600 && microtime(true) < $deadline - 2) {
                $stockCursor = (int) ($stock['cursor'] ?? 0); $more = false;
                foreach (Accounts::all() as $account) {
                    if (!$account->active || $account->id <= $stockCursor) { continue; }
                    if (microtime(true) >= $deadline - 2) { $more = true; break; }
                    try { ProductManager::syncStock($account->id, $makeApi($account->id, min(6, max(2, $deadline - microtime(true))))); }
                    catch (\Throwable $e) { Runtime::audit(0, 'Stock', 'verification_failed'); }
                    $stockCursor = (int) $account->id;
                }
                Runtime::write('stock.cron', ['at' => $more ? 0 : time(), 'cursor' => $more ? $stockCursor : 0]);
            }
            $os = Runtime::read('os.cron');
            if (($os['at'] ?? 0) < time() - 3600 && microtime(true) < $deadline - 2) {
                try {
                    $account = Accounts::defaultId();
                    Options::syncImages($makeApi($account, min(6, max(2, $deadline - microtime(true)))), 0, true);
                    Runtime::write('os.cron', ['at' => time()]);
                } catch (\Throwable $e) { Runtime::audit(0, 'OsSync', 'verification_failed'); }
            }
            Capsule::table('mod_hetznercloud_cache')->where('observed_at', '<', time() - 86400)->delete();
        } finally { Runtime::unlock($lock); }
    }
    public static function observe($row, $api, array $server)
    {
        Store::verifyServer($row, $server);
        $summary = ServicePanel::summary($server); $n = Runtime::notifications();
        $key = 'traffic.' . $row->service_id; $record = Runtime::read($key);
        if ($summary['used'] !== null) {
            if (isset($record['used']) && $summary['used'] < $record['used']) { $record = []; }
            $record['used'] = $summary['used'];
        }
        if (!empty($n['enabled']) && $summary['percent'] !== null && $summary['percent'] >= $n['threshold'] && empty($record['emailed'])) {
            $result = \localAPI('SendEmail', ['messagename' => self::TEMPLATE, 'id' => $row->service_id,
                'customvars' => base64_encode(serialize(['traffic_percent' => round($summary['percent'], 2), 'traffic_used_gb' => round($summary['used'], 2), 'traffic_quota_gb' => $summary['quota']]))]);
            if (($result['result'] ?? '') === 'success') { $record['emailed'] = time(); }
        }
        Runtime::write($key, $record);
        if (empty($n['auto_suspend']) || $summary['percent'] === null || $summary['percent'] < 100 || $server['status'] !== 'running' || !empty($server['locked'])) { return; }
        $op = Runtime::read('operation.' . $row->service_id);
        if (in_array($op['state'] ?? '', ['sending', 'uncertain', 'running'], true)) { return; }
        // Re-enforce after an external power-on, but never replay a pending power-off.
        Runtime::setRequestId('');
        Runtime::mutation($row->service_id, 'SuspendAccount', [], function () use ($api, $row) { return $api->request('POST', '/servers/' . $row->server_id . '/actions/poweroff'); });
        Store::invalidateServer($row);
        Runtime::audit($row->service_id, 'TrafficQuota', 'poweroff_requested');
    }
}
