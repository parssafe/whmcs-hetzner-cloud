<?php
namespace WHMCS\Module\Server\HetznerCloud;
use WHMCS\Database\Capsule;

final class Accounts
{
    public static function all()
    {
        return Capsule::table('mod_hetznercloud_accounts')->select('id', 'name', 'active')->orderBy('id')->get()->all();
    }
    public static function defaultId()
    {
        $id = (int) (Runtime::read('settings')['default_account'] ?? 0);
        if ($id > 0) { return $id; }
        return Runtime::locked('accounts', function () { return self::initializeDefault(); });
    }
    private static function initializeDefault()
    {
        $settings = Runtime::read('settings');
        $id = (int) ($settings['default_account'] ?? 0);
        // Repair older installations only when no default was chosen. Never switch a disabled default.
        if (!$id) {
            $id = (int) Capsule::table('mod_hetznercloud_accounts')->where('active', true)->orderBy('id')->value('id');
            if ($id) { Runtime::write('settings', array_merge($settings, ['default_account' => $id])); }
        }
        return $id;
    }
    public static function setDefault($id)
    {
        Runtime::locked('accounts', function () use ($id) {
            self::api($id, true);
            Runtime::write('settings', array_merge(Runtime::read('settings'), ['default_account' => (int) $id]));
        });
    }
    public static function api($id, $forProvisioning = false, $budget = 40)
    {
        $row = Capsule::table('mod_hetznercloud_accounts')->where('id', (int) $id)->first();
        if (!$row || ($forProvisioning && !$row->active)) { throw new \RuntimeException('Select an active Hetzner Cloud account.'); }
        return new ApiClient(\decrypt($row->token), $row->id, null, $budget);
    }
    public static function save($id, $name, $token, $active)
    {
        $name = trim((string) $name);
        if ($name === '' || strlen($name) > 120) { throw new \InvalidArgumentException('Account name is required (max 120 characters).'); }
        return Runtime::locked('accounts', function () use ($id, $name, $token, $active) {
            $old = $id ? Capsule::table('mod_hetznercloud_accounts')->where('id', (int) $id)->first() : null;
            if ($id && !$old) { throw new \RuntimeException('Account not found.'); }
            if ($token !== '') {
                $api = new ApiClient($token, $id);
                $api->request('GET', '/servers', [], ['per_page' => 1]);
                if ($old && Capsule::table('mod_hetznercloud_services')->where('account_id', $id)->where('terminated', false)->exists()) {
                    $rows = Capsule::table('mod_hetznercloud_services')->where('account_id', $id)->where('terminated', false)->get();
                    foreach ($rows as $binding) {
                        if (!$binding->server_id) { throw new \RuntimeException('Reconcile pending provisioning before replacing this token.'); }
                        Store::server($api, $binding, true);
                    }
                }
            } elseif (!$old) { throw new \InvalidArgumentException('API token is required.'); }
            $values = ['name' => $name, 'active' => (bool) $active, 'updated_at' => date('Y-m-d H:i:s')];
            if ($token !== '') { $values['token'] = \encrypt($token); }
            return Capsule::connection()->transaction(function () use ($old, $id, $values) {
                if ($old) { Capsule::table('mod_hetznercloud_accounts')->where('id', $id)->update($values); }
                else { $values['created_at'] = $values['updated_at']; $id = Capsule::table('mod_hetznercloud_accounts')->insertGetId($values); }
                self::initializeDefault();
                return (int) $id;
            });
        });
    }
    public static function delete($id)
    {
        return Runtime::locked('accounts', function () use ($id) {
            if (Capsule::table('mod_hetznercloud_services')->where('account_id', (int) $id)->where('terminated', false)->exists()) {
                throw new \RuntimeException('An account with active or unconfirmed services cannot be deleted. Disable new provisioning instead.');
            }
            if ((int) (Runtime::read('settings')['default_account'] ?? 0) === (int) $id) { throw new \RuntimeException('Change the default account before deleting it.'); }
            Capsule::table('mod_hetznercloud_accounts')->where('id', (int) $id)->delete();
        });
    }
}
