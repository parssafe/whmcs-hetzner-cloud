<?php
namespace WHMCS\Module\Server\HetznerCloud;
use WHMCS\Database\Capsule;

final class Store
{
    public static function install()
    {
        $schema = Capsule::schema();
        if (!$schema->hasTable('mod_hetznercloud_accounts')) {
            $schema->create('mod_hetznercloud_accounts', function ($t) {
                $t->increments('id'); $t->string('name', 120); $t->text('token');
                $t->boolean('active')->default(true); $t->timestamps();
            });
        }
        if (!$schema->hasTable('mod_hetznercloud_services')) {
            $schema->create('mod_hetznercloud_services', function ($t) {
                $t->unsignedInteger('service_id')->primary(); $t->unsignedInteger('account_id')->index();
                $t->unsignedBigInteger('server_id')->nullable(); $t->string('nonce', 40);
                $t->text('credential')->nullable(); $t->text('rescue_credential')->nullable();
                $t->text('owned_ips')->nullable(); $t->boolean('terminated')->default(false); $t->timestamps();
                $t->unique(['account_id', 'server_id']);
            });
        }
        if (!$schema->hasTable('mod_hetznercloud_cache')) {
            $schema->create('mod_hetznercloud_cache', function ($t) {
                $t->string('cache_key', 64)->primary(); $t->longText('payload'); $t->unsignedInteger('observed_at');
            });
        }
        if (!$schema->hasTable('mod_hetznercloud_ssh')) {
            $schema->create('mod_hetznercloud_ssh', function ($t) {
                $t->increments('id'); $t->unsignedInteger('client_id')->index(); $t->string('name', 100);
                $t->text('public_key'); $t->string('fingerprint', 100);
                $t->unique(['client_id', 'fingerprint']);
            });
        }
        if (!Runtime::read('installation')) { Runtime::write('installation', ['id' => bin2hex(random_bytes(16))]); }
    }
    public static function binding($serviceId)
    {
        $row = Capsule::table('mod_hetznercloud_services')->where('service_id', (int) $serviceId)->first();
        if (!$row || $row->terminated) { throw new \RuntimeException('This service has no active Hetzner account binding.'); }
        return $row;
    }
    public static function labels($row)
    {
        return ['whmcs-install' => Runtime::read('installation')['id'], 'whmcs-service' => (string) $row->service_id, 'whmcs-binding' => $row->nonce];
    }
    public static function server($api, $row, $force = false)
    {
        if (empty($row->server_id)) { throw new \RuntimeException('VM provisioning has not been confirmed.'); }
        if ($api->accountId !== (int) $row->account_id) { throw new \RuntimeException('Service account binding mismatch.'); }
        $key = 'server:' . $row->account_id . ':' . $row->server_id;
        $server = self::cached($key, 12, function () use ($api, $row) {
            $result = $api->request('GET', '/servers/' . (int) $row->server_id);
            $server = $result['server'] ?? [];
            self::verifyServer($row, $server);
            return $server;
        }, $force);
        self::verifyServer($row, $server); NativeService::mirror($row->service_id);
        try { Network::sync($row->service_id, $server); }
        catch (\Throwable $e) { Runtime::audit($row->service_id, 'NetworkPersistence', 'warning'); }
        return $server;
    }
    public static function verifyServer($row, array $server)
    {
        if ((string) ($server['id'] ?? '') !== (string) $row->server_id) { throw new \RuntimeException('Provider VM identity mismatch.'); }
        $attached = Runtime::read('attached.' . $row->service_id);
        if ($attached) {
            if ((int) ($attached['account'] ?? 0) !== (int) $row->account_id || ($attached['vm'] ?? '') !== (string) $row->server_id
                || !hash_equals($attached['identity'] ?? '', hash('sha256', $server['id'] . ':' . ($server['created'] ?? '')))) { throw new \RuntimeException('Attached VM identity does not match this service.'); }
            foreach (array_keys($server['labels'] ?? []) as $key) { if (strpos($key, 'whmcs-') === 0) { throw new \RuntimeException('Attached VM has conflicting ownership labels.'); } }
            return;
        }
        foreach (self::labels($row) as $key => $value) {
            if (!is_string($server['labels'][$key] ?? null) || !hash_equals($value, $server['labels'][$key])) {
                throw new \RuntimeException('The VM ownership labels do not match this service.');
            }
        }
    }
    public static function cached($key, $ttl, callable $fetch, $force = false)
    {
        $hash = hash('sha256', $key); $row = Capsule::table('mod_hetznercloud_cache')->where('cache_key', $hash)->first();
        if (!$force && $row && (int) $row->observed_at >= time() - $ttl) {
            $data = json_decode($row->payload, true);
            if (is_array($data)) { return $data; }
        }
        $data = $fetch();
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($json) > 4 * 1024 * 1024) { throw new \RuntimeException('Catalog exceeds cache limit.'); }
        Capsule::table('mod_hetznercloud_cache')->updateOrInsert(['cache_key' => $hash], ['payload' => $json, 'observed_at' => time()]);
        return $data;
    }
    public static function invalidateServer($row)
    {
        Capsule::table('mod_hetznercloud_cache')->where('cache_key', hash('sha256', 'server:' . $row->account_id . ':' . $row->server_id))->delete();
    }
    public static function credential($serviceId, $secret, $rescue = false)
    {
        if (!is_string($secret) || $secret === '' || strlen($secret) > 256) { return; }
        $encrypted = \encrypt($secret);
        Capsule::connection()->transaction(function () use ($serviceId, $encrypted, $rescue) {
            Capsule::table('mod_hetznercloud_services')->where('service_id', (int) $serviceId)
                ->update([$rescue ? 'rescue_credential' : 'credential' => $encrypted, 'updated_at' => date('Y-m-d H:i:s')]);
            if (!$rescue) { Capsule::table('tblhosting')->where('id', (int) $serviceId)->update(['username' => 'root', 'password' => $encrypted]); }
        });
    }
    public static function credentialAction($action)
    {
        return in_array($action, ['CreateAccount', 'Rebuild', 'AjaxPassChange', 'ChangePassword', 'RescueEnable'], true);
    }
    public static function stageCredential($sid, array $record, $secret)
    {
        $pending = [];
        if (is_string($secret) && $secret !== '' && strlen($secret) <= 256) {
            $row = self::binding($sid);
            $pending = ['operation' => $record['id'], 'account' => (int) $row->account_id,
                'server' => (string) $row->server_id, 'credential' => \encrypt($secret)];
        }
        // Encrypted candidates are separate from the public operation journal.
        Runtime::write('credential.pending.' . $sid, $pending);
    }
    public static function settleCredential($sid, array &$record)
    {
        if (!self::credentialAction($record['action'] ?? '') || !in_array($record['state'] ?? '', ['success', 'rejected'], true)) { return; }
        $pending = Runtime::read('credential.pending.' . $sid);
        if ($pending && ($pending['operation'] ?? '') === ($record['id'] ?? null)) {
            $row = self::binding($sid);
            if (($record['state'] ?? '') === 'success' && ($pending['account'] ?? 0) === (int) $row->account_id
                && ($pending['server'] ?? '') === (string) $row->server_id) {
                $secret = \decrypt($pending['credential']);
                if (is_string($secret) && $secret !== '' && strlen($secret) <= 256) {
                    self::credential($sid, $secret, $record['action'] === 'RescueEnable');
                    unset($record['credential_unknown']);
                }
            }
            Runtime::write('credential.pending.' . $sid, []);
        }
    }
    public static function clearCredential($serviceId, $rescue = false)
    {
        Capsule::connection()->transaction(function () use ($serviceId, $rescue) {
            Capsule::table('mod_hetznercloud_services')->where('service_id', (int) $serviceId)
                ->update([$rescue ? 'rescue_credential' : 'credential' => null]);
            if (!$rescue) { Capsule::table('tblhosting')->where('id', (int) $serviceId)->update(['password' => '']); }
        });
    }
}
