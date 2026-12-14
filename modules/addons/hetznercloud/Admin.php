<?php
namespace WHMCS\Module\Addon\HetznerCloud;
use WHMCS\Database\Capsule;
use WHMCS\Module\Server\HetznerCloud\Accounts;
use WHMCS\Module\Server\HetznerCloud\Catalog;
use WHMCS\Module\Server\HetznerCloud\Options;
use WHMCS\Module\Server\HetznerCloud\Operations;
use WHMCS\Module\Server\HetznerCloud\ProductManager;
use WHMCS\Module\Server\HetznerCloud\Runtime;
use WHMCS\Module\Server\HetznerCloud\PanelIcons;
use WHMCS\Module\Server\HetznerCloud\OsPolicy;

final class Admin
{
    private static $url;
    private static $token;
    private static function e($v) { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    public static function output(array $vars)
    {
        self::$url = $vars['modulelink']; self::$token = function_exists('generate_token') ? \generate_token('plain') : '';
        if (empty($_SESSION['adminid']) || self::$token === '') { echo 'Administrator authentication and CSRF validation are required.'; return; }
        try { self::permissions(); }
        catch (\Throwable $e) { echo self::e(Runtime::adminErrorMessage($e)); return; }
        $page = $_GET['page'] ?? 'overview';
        if (!in_array($page, ['overview', 'services', 'accounts', 'catalog', 'products', 'settings', 'diagnostics'], true)) { $page = 'overview'; }
        $message = ''; $error = false;
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
                \check_token('WHMCS.admin.default');
                $result = self::post($_POST);
                if (!empty($_POST['ajax'])) { \HetznerCloud_jsonExit(['status' => 'success'] + $result); }
                $message = $result['message'] ?? 'Saved.';
            }
        } catch (\Throwable $e) {
            if (!empty($_POST['ajax'])) { \HetznerCloud_jsonExit(['status' => 'error', 'message' => Runtime::adminErrorMessage($e)]); }
            $message = Runtime::adminErrorMessage($e); $error = true;
        }
        $group = $page === 'catalog' ? 'products' : $page;
        echo '<link rel="stylesheet" href="../modules/addons/hetznercloud/admin.css?v=1.0-final"><section class="hc-admin"><header class="hc-header"><div class="hc-brand">' . PanelIcons::render('cloud') . '<h1>Hetzner Cloud <span>VM Manager</span></h1></div><div class="hc-version" dir="ltr"><span>1.0 Final</span><a href="https://parssafe.com/" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer" lang="fa" dir="rtl">پارس سیف</a></div></header>';
        self::nav(['overview' => ['Overview', 'layout-dashboard'], 'services' => ['Virtual Machines', 'server'], 'products' => ['Products', 'layers'], 'accounts' => ['Accounts', 'users'], 'diagnostics' => ['Reports', 'activity'], 'settings' => ['Settings', 'settings-2']], $group);
        if ($group === 'products') {
            self::nav(['catalog' => 'Catalog', 'import' => 'Import & Prices', 'mapping' => 'Plan Mapping', 'options' => 'Shared Options', 'stock' => 'Stock'], $page === 'catalog' ? 'catalog' : self::productTab(), 'products');
        } elseif ($page === 'settings') {
            self::nav(['general' => 'Service Defaults', 'notifications' => 'Traffic & Email'], self::settingsTab(), 'settings');
        }
        echo '<div class="hc-body"><template data-table-icons>';
        foreach (['chevrons-left', 'chevron-left', 'chevron-right', 'chevrons-right'] as $icon) { echo '<span data-icon="' . $icon . '">' . PanelIcons::render($icon) . '</span>'; }
        echo '</template>';
        if ($message !== '') { echo '<p class="hc-notice ' . ($error ? 'error' : '') . '" role="status">' . self::e($message) . '</p>'; }
        try { if (in_array($page, ['diagnostics', 'services'], true)) { self::permissions('view_operations'); } self::page($page); } catch (\Throwable $e) {
            echo '<div class="hc-notice error" role="alert">' . self::e(Runtime::adminErrorMessage($e)) . '</div><div class="hc-actions">';
            self::link('Retry loading', $page, 'refresh-cw', self::query()); self::link('Manage accounts', 'accounts', 'users'); echo '</div>';
        }
        echo '</div></section><script src="../modules/servers/HetznerCloud/assets/js/table-controls.js?v=1.0-final" defer></script><script src="../modules/addons/hetznercloud/admin.js?v=1.0-final" defer></script>';
    }
    private static function post(array $input)
    {
        $action = $input['hc_action'] ?? '';
        if ($action === 'operation_review') {
            require_once __DIR__ . '/InventoryAdapter.php'; require_once __DIR__ . '/shared/OperationReview.php';
            return (new \WhmcsProviderOperationReviewV1(new InventoryAdapter()))->close($input);
        }
        if (is_string($action) && strpos($action, 'inventory_') === 0) {
            require_once __DIR__ . '/InventoryAdapter.php'; require_once __DIR__ . '/shared/Inventory.php';
            return (new \WhmcsProviderInventoryV1(new InventoryAdapter()))->dispatch($action, $input);
        }
        self::permissions($action);
        if ($action === 'os_policy') { return OsPolicy::save($input); }
        if ($action === 'account_save') { Accounts::save((int) ($input['id'] ?? 0), $input['name'] ?? '', $input['api_token'] ?? '', !empty($input['active'])); }
        elseif ($action === 'account_delete') { Accounts::delete((int) ($input['id'] ?? 0)); }
        elseif ($action === 'account_default') { Accounts::setDefault((int) ($input['default_account'] ?? 0)); return ['message' => 'Default account updated. Existing service bindings are unchanged.']; }
        elseif ($action === 'settings') {
            $prefix = \HetznerCloud_normalizeHostname($input['hostname_prefix'] ?? 'cloud');
            $features = array_fill_keys(array_keys(Runtime::features([])), false);
            $hours = filter_var($input['ipv4_change_hours'] ?? 24, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 720]]);
            if ($hours === false) { throw new \InvalidArgumentException('IPv4 replacement cooldown must be between 1 and 720 hours.'); }
            foreach ($features as $key => $_) { $features[$key] = isset($input['features'][$key]); }
            Runtime::locked('accounts', function () use ($input, $prefix, $features, $hours) {
                $current = Runtime::read('settings');
                $changes = ['hostname_prefix' => $prefix, 'features' => $features, 'ipv4_change_hours' => $hours];
                if (isset($input['default_image'])) { $changes['default_image'] = (string) $input['default_image']; }
                Runtime::write('settings', array_merge($current, $changes));
            });
        } elseif ($action === 'notifications') {
            $threshold = (int) ($input['threshold'] ?? 80);
            if ($threshold < 1 || $threshold > 100) { throw new \InvalidArgumentException('Traffic threshold must be between 1 and 100%.'); }
            $subject = trim((string) ($input['subject'] ?? '')); $body = (string) ($input['email_body'] ?? '');
            if ($subject === '' || strlen($subject) > 250 || strlen($body) > 30000) { throw new \InvalidArgumentException('A bounded email subject and body are required.'); }
            Runtime::write('notifications', ['enabled' => !empty($input['enabled']), 'threshold' => $threshold,
                'auto_suspend' => !empty($input['auto_suspend']), 'subject' => $subject, 'body' => $body]);
            \WHMCS\Module\Server\HetznerCloud\Monitor::emailTemplate();
        } elseif ($action === 'mapping') { ProductManager::saveMapping((int) $input['product'], (int) $input['account'], $input['type'], $input['location']); }
        elseif ($action === 'import_start') {
            $profile = ProductManager::profile($input); Runtime::write('pricing', $profile);
            $job = ProductManager::begin(Accounts::defaultId(), (int) $input['group'], $profile, $input['types'] ?? []);
            return ['job' => ['id' => $job['id'], 'done' => 0, 'total' => count($job['items'])]];
        } elseif ($action === 'import_batch') { return ['job' => ProductManager::batch($input['job'] ?? '')]; }
        elseif ($action === 'import_cancel') { ProductManager::cancel($input['job'] ?? ''); return ['message' => 'Import cancelled. Completed product changes were preserved.']; }
        elseif ($action === 'stock') {
            $result = [];
            foreach (Accounts::all() as $account) { if ($account->active) { $result = array_merge($result, ProductManager::syncStock($account->id)); } }
            return ['message' => implode('; ', $result)];
        } elseif ($action === 'os_sync') {
            $api = Accounts::api(Accounts::defaultId(), true); Catalog::get($api, 'images', true);
            Options::syncImages($api, (int) ($input['os_option'] ?? 0)); return ['message' => 'OS options synchronized by plan architecture. Existing options and service selections preserved.'];
        } elseif ($action === 'poll') {
            $sid = (int) $input['service'];
            if (!Capsule::table('mod_hetznercloud_services')->where('service_id', $sid)->exists()) { throw new \RuntimeException('Unknown Hetzner service.'); }
            $record = Operations::poll($sid); return ['message' => 'Service #' . $sid . ': ' . ($record['state'] ?? 'no pending operation')];
        } else { throw new \RuntimeException('Unknown management action.'); }
        return ['message' => 'Saved.'];
    }
    private static function permissions($action = '')
    {
        $id = (int) ($_SESSION['adminid'] ?? 0);
        $username = $id > 0 ? (string) Capsule::table('tbladmins')->where('id', $id)->value('username') : '';
        $details = $username !== '' ? \localAPI('GetAdminDetails', [], $username) : [];
        if (($details['result'] ?? '') !== 'success' || (int) ($details['adminid'] ?? 0) !== $id || $id < 1) {
            throw new \RuntimeException('Administrator validation failed.');
        }
        $allowed = is_string($details['allowedpermissions'] ?? null) ? array_map('trim', explode(',', $details['allowedpermissions'])) : [];
        $required = ['Addon Modules'];
        if (in_array($action, ['account_save', 'account_delete', 'account_default', 'settings', 'notifications'], true)) {
            $required[] = 'Configure Addon Modules';
        } elseif (in_array($action, ['mapping', 'import_cancel', 'stock', 'os_sync', 'os_policy'], true)) {
            $required[] = 'Edit Products/Services';
        } elseif (in_array($action, ['import_start', 'import_batch'], true)) {
            $required[] = 'Create New Products/Services'; $required[] = 'Edit Products/Services';
        } elseif (in_array($action, ['poll', 'view_operations'], true)) {
            $required[] = 'View Clients Products/Services';
        } elseif ($action !== '') { throw new \RuntimeException('Unknown management action.'); }
        foreach ($required as $permission) {
            if (!in_array($permission, $allowed, true)) { throw new \RuntimeException($permission . ' permission is required.'); }
        }
        if ($action === 'os_policy' && !in_array('Configure Addon Modules', $allowed, true)) { throw new \RuntimeException('Configure Addon Modules permission is required.'); }
        // Polling can advance a previously authorized multi-step Primary IP replacement.
        if ($action === 'poll' && !in_array('Perform Module Command Operations', $allowed, true) && !in_array('Perform Server Operations', $allowed, true)) {
            throw new \RuntimeException('Module operation permission is required.');
        }
    }
    private static function form($action, $class = '')
    {
        $url = self::$url . '&page=' . rawurlencode((string) ($_GET['page'] ?? 'overview'));
        $url .= self::query();
        echo '<form method="post" action="' . self::e($url) . '" class="' . self::e($class) . '"><input type="hidden" name="token" value="' . self::e(self::$token) . '"><input type="hidden" name="hc_action" value="' . self::e($action) . '">';
    }
    private static function button($label, $icon = 'save', $attrs = '')
    {
        echo '<button type="submit" ' . $attrs . '>' . PanelIcons::render($icon) . self::e($label) . '</button>';
    }
    private static function input($label, $name, $value = '', $type = 'text', $attrs = '')
    {
        echo '<label>' . self::e($label) . '<input type="' . self::e($type) . '" name="' . self::e($name) . '" value="' . self::e($value) . '" ' . $attrs . '></label>';
    }
    private static function select($label, $name, array $items, $selected = '', $attrs = '')
    {
        echo '<label>' . self::e($label) . '<select name="' . self::e($name) . '" ' . $attrs . '>';
        foreach ($items as $id => $text) { echo '<option value="' . self::e($id) . '"' . ((string) $id === (string) $selected ? ' selected' : '') . '>' . self::e($text) . '</option>'; }
        echo '</select></label>';
    }
    private static function table(array $head, array $rows)
    {
        echo '<div class="hc-scroll"><table data-local-table><thead><tr>'; foreach ($head as $label) { echo '<th scope="col">' . self::e($label) . '</th>'; } echo '</tr></thead><tbody>';
        foreach ($rows as $row) { echo '<tr>'; foreach ($row as $value) { echo '<td>' . self::e($value) . '</td>'; } echo '</tr>'; }
        if (!$rows) { echo '<tr data-empty><td colspan="' . count($head) . '">No records.</td></tr>'; }
        echo '</tbody></table></div>';
    }
    private static function query()
    {
        $query = '';
        foreach (['tab', 'product', 'catalog_account', 'edit'] as $key) { if (isset($_GET[$key]) && is_scalar($_GET[$key])) { $query .= '&' . $key . '=' . rawurlencode((string) $_GET[$key]); } }
        return $query;
    }
    private static function link($label, $page, $icon, $query = '', $class = '')
    {
        echo '<a class="hc-button ' . self::e($class) . '" href="' . self::e(self::$url . '&page=' . $page . $query) . '">' . PanelIcons::render($icon) . self::e($label) . '</a>';
    }
    private static function nav(array $items, $selected, $group = '')
    {
        echo '<nav class="' . ($group ? 'hc-subnav' : 'hc-nav') . '" aria-label="' . ($group ? self::e(ucfirst($group)) : 'Module navigation') . '">';
        foreach ($items as $id => $item) {
            $label = is_array($item) ? $item[0] : $item;
            $url = self::$url . '&page=' . ($id === 'catalog' || (!$group && $id === 'products') ? 'catalog' : ($group ?: $id));
            if ($group && $id !== 'catalog') { $url .= '&tab=' . $id; }
            echo '<a href="' . self::e($url) . '"' . ($selected === $id ? ' aria-current="page"' : '') . '>' . (is_array($item) ? PanelIcons::render($item[1]) : '') . self::e($label) . '</a>';
        }
        echo '</nav>';
    }
    private static function productTab()
    {
        return in_array($_GET['tab'] ?? '', ['import', 'mapping', 'options', 'stock'], true) ? $_GET['tab'] : 'import';
    }
    private static function settingsTab() { return ($_GET['tab'] ?? '') === 'notifications' ? 'notifications' : 'general'; }
    private static function heading($title, $icon)
    {
        echo '<div class="hc-heading"><h2>' . PanelIcons::render($icon) . self::e($title) . '</h2></div>';
    }
    private static function accountReady($id)
    {
        $record = Capsule::table('mod_hetznercloud_accounts')->where('id', (int) $id)->first();
        if ($record && $record->active) { return true; }
        echo '<div class="hc-empty"><h3>' . ($id ? 'Default account unavailable' : 'No active account') . '</h3><p>' . ($id ? 'Enable this account or select another default in Accounts.' : 'Add or enable a Hetzner Cloud project account.') . '</p>';
        self::link('Manage accounts', 'accounts', 'users'); echo '</div>'; return false;
    }
    private static function page($page)
    {
        if ($page === 'services') {
            require_once __DIR__ . '/InventoryAdapter.php'; require_once __DIR__ . '/shared/Inventory.php'; require_once __DIR__ . '/shared/view.php';
            \WhmcsProviderInventoryViewV1::render(new InventoryAdapter(), self::$url, self::$token, 'hc_action'); return;
        }
        $account = Accounts::defaultId(); $settings = Runtime::read('settings'); $accounts = Accounts::all();
        $accountNames = []; $activeNames = [];
        foreach ($accounts as $a) {
            $accountNames[$a->id] = '#' . $a->id . ' ' . $a->name;
            if ($a->active) { $activeNames[$a->id] = $accountNames[$a->id]; }
        }
        if ($page === 'overview') {
            self::heading('Overview', 'layout-dashboard');
            echo '<div class="hc-metrics">';
            foreach ([['Active accounts', count($activeNames), 'users'], ['Products', count(ProductManager::products()), 'layers'], ['Linked services', Capsule::table('mod_hetznercloud_services')->where('terminated', false)->count(), 'server']] as $metric) {
                echo '<article class="hc-metric"><span>' . PanelIcons::render($metric[2]) . self::e($metric[0]) . '</span><strong>' . self::e($metric[1]) . '</strong></article>';
            }
            echo '</div><div class="hc-toolbar"><span>Default account: <strong>' . self::e($activeNames[$account] ?? 'Not available') . '</strong></span><div class="hc-actions">';
            self::link('Manage accounts', 'accounts', 'users'); self::link('Import products', 'products', 'download'); echo '</div></div>';
            self::permissions('view_operations');
            self::heading('Linked services', 'server');
            self::table(['Service', 'Account', 'VM', 'Operation'], array_map(function ($r) use ($accountNames) { $op = Runtime::read('operation.' . $r->service_id); return [$r->service_id, $accountNames[$r->account_id] ?? $r->account_id, $r->server_id ?: 'Unconfirmed', $op['state'] ?? '']; }, Capsule::table('mod_hetznercloud_services')->where('terminated', false)->limit(50)->get()->all()));
            return;
        }
        if ($page === 'accounts') {
            self::heading('API accounts', 'users');
            self::form('account_default', 'hc-toolbar hc-default');
            self::select('Default account for new services', 'default_account', [0 => 'Select an active account'] + $activeNames, isset($activeNames[$account]) ? $account : 0, 'required');
            self::button('Save default', 'save', !$activeNames ? 'disabled' : ''); echo '</form>';
            echo '<div class="hc-actions">'; self::link('Add account', 'accounts', 'plus', '&edit=new', 'hc-primary'); echo '</div>';
            echo '<div class="hc-scroll"><table data-local-table><thead><tr><th>Account / Project</th><th>Provisioning</th><th>Default</th><th>Actions</th></tr></thead><tbody>';
            foreach ($accounts as $a) {
                echo '<tr><td><strong>' . self::e($a->name) . '</strong><span class="hc-meta">#' . (int) $a->id . '</span></td><td><span class="hc-badge ' . ($a->active ? 'success' : '') . '">' . ($a->active ? 'Active' : 'Disabled') . '</span></td><td>' . ($account === (int) $a->id ? '<span class="hc-badge info">Default</span>' : '-') . '</td><td><div class="hc-actions">';
                self::link('Edit', 'accounts', 'pencil', '&edit=' . (int) $a->id);
                self::form('account_delete', 'hc-inline'); echo '<input type="hidden" name="id" value="' . (int) $a->id . '">';
                self::button('', 'trash-2', 'class="hc-icon-button hc-danger" title="Delete unused account" aria-label="Delete account ' . (int) $a->id . '" data-confirm="Delete this unused account?"'); echo '</form></div></td></tr>';
            }
            if (!$accounts) { echo '<tr data-empty><td colspan="4">No accounts.</td></tr>'; }
            echo '</tbody></table></div>';
            if (isset($_GET['edit']) || !$accounts) {
                $edit = (int) ($_GET['edit'] ?? 0); $record = null;
                foreach ($accounts as $a) { if ((int) $a->id === $edit) { $record = $a; } }
                if ($edit && !$record) { throw new \RuntimeException('Account not found.'); }
                echo '<section class="hc-editor" id="account-editor">'; self::heading($record ? 'Edit account #' . $edit : 'Add account / project', 'key-round');
                self::form('account_save', 'hc-grid'); echo '<input type="hidden" name="id" value="' . $edit . '">';
                self::input('Name', 'name', $record ? $record->name : '', 'text', 'required maxlength="120"');
                self::input($record ? 'Replacement API token' : 'API token', 'api_token', '', 'password', 'autocomplete="new-password" ' . ($record ? 'placeholder="Unchanged when blank"' : 'required'));
                echo '<label class="hc-check"><input type="checkbox" name="active"' . (!$record || $record->active ? ' checked' : '') . '>Active for new services</label><div class="hc-actions hc-wide">';
                self::button('Save account'); self::link('Close', 'accounts', 'x'); echo '</div></form></section>';
            }
            return;
        }
        if ($page === 'settings') {
            if (self::settingsTab() === 'notifications') {
                self::heading('Traffic & email', 'bell');
                $n = Runtime::notifications(); self::form('notifications', 'hc-grid'); self::input('Traffic threshold (%)', 'threshold', $n['threshold'], 'number', 'min="1" max="100" required');
                echo '<label class="hc-check"><input type="checkbox" name="enabled"' . (!empty($n['enabled']) ? ' checked' : '') . '>Email notification enabled</label><label class="hc-check"><input type="checkbox" name="auto_suspend"' . (!empty($n['auto_suspend']) ? ' checked' : '') . '>Power off at outbound traffic quota (WHMCS cron)</label>';
                self::input('Email subject', 'subject', $n['subject'] ?? 'هشدار مصرف ترافیک سرویس شما', 'text', 'required maxlength="250"');
                echo '<label class="hc-wide">Email body<textarea name="email_body" rows="7">' . self::e($n['body'] ?? '<p>مصرف ترافیک خروجی سرویس {$service_id} به {$traffic_percent}% رسیده است.</p>') . '</textarea></label>'; self::button('Save notifications'); echo '</form>'; return;
            }
            self::heading('Service defaults', 'settings-2');
            $images = ['' => 'Select default image']; $imageError = '';
            try {
                if (isset($activeNames[$account])) { foreach (OsPolicy::filter(Catalog::get(Accounts::api($account, true, 15), 'images')) as $i) { if ($i['status'] === 'available' && empty($i['deprecated'])) { $images[$i['id']] = $i['description'] . ' (' . $i['architecture'] . ')'; } } }
            } catch (\Throwable $e) { $imageError = Runtime::adminErrorMessage($e); }
            $imageId = $settings['default_image'] ?? '';
            if ($imageId !== '' && !isset($images[$imageId])) { $images[$imageId] = 'Saved image #' . $imageId . ' (not verified)'; }
            if ($imageError !== '') { echo '<p class="hc-notice error">OS catalog: ' . self::e($imageError) . '</p>'; }
            self::form('settings', 'hc-grid');
            self::input('Hostname prefix', 'hostname_prefix', $settings['hostname_prefix'] ?? 'cloud', 'text', 'required');
            self::select('Default OS', 'default_image', $images, $imageId, $imageError !== '' || !isset($activeNames[$account]) ? 'disabled' : '');
            self::input('Free Primary IPv4 replacement cooldown (hours)', 'ipv4_change_hours', $settings['ipv4_change_hours'] ?? 24, 'number', 'min="1" max="720" required');
            echo '<fieldset><legend>Global Client Permissions</legend>';
            foreach (Runtime::features([]) as $key => $enabled) { echo '<label class="hc-check"><input type="checkbox" name="features[' . self::e($key) . ']"' . ($enabled ? ' checked' : '') . '>' . self::e($key === 'ip_change' ? 'Free Primary IPv4 replacement' : ucfirst($key)) . '</label>'; }
            echo '</fieldset>'; self::button('Save settings'); echo '</form>'; return;
        }
        if ($page === 'diagnostics') {
            self::heading('Service operations', 'activity');
            require_once __DIR__ . '/InventoryAdapter.php'; require_once __DIR__ . '/shared/OperationReview.php';
            (new \WhmcsProviderOperationReviewV1(new InventoryAdapter()))->render(self::$url . '&page=diagnostics',self::$token,'hc_action');
            $rows = [];
            foreach (Capsule::table('mod_hetznercloud_services')->where('terminated', false)->limit(200)->get() as $r) {
                $op = Runtime::read('operation.' . $r->service_id); $rows[] = [$r->service_id, $r->account_id, $r->server_id, $op['action'] ?? '', $op['state'] ?? '', $op['provider_id'] ?? '', isset($op['at']) ? gmdate('Y-m-d H:i:s', $op['at']) : ''];
            }
            self::table(['Service', 'Account', 'VM', 'Action', 'State', 'Provider Action', 'Started (UTC)'], $rows);
            self::form('poll', 'hc-toolbar'); self::input('Service ID', 'service', '', 'number', 'min="1" required'); self::button('Verify operation', 'refresh-cw'); echo '</form>'; return;
        }
        if ($page === 'catalog') {
            self::heading('Server catalog', 'server'); if (!self::accountReady($account)) { return; }
            echo '<div class="hc-toolbar"><span>Account: <strong>' . self::e($accountNames[$account]) . '</strong></span>'; self::link('Import & prices', 'products', 'download'); echo '</div>';
            $api = Accounts::api($account, true, 20); $types = Catalog::get($api, 'types'); $pricing = Catalog::get($api, 'pricing');
            $rows = []; foreach ($types as $t) {
                $locations = Catalog::locations($t); $available = array_filter($locations, function ($l) { return $l['available']; });
                $costs = array_map(function ($name) use ($t) { return Catalog::price($t, $name); }, array_keys($locations));
                $rows[] = [strtoupper($t['name']), $t['architecture'], $t['cores'], $t['memory'], $t['disk'], $costs ? number_format(min($costs), 2) . ' ' . $pricing['currency'] : '-', $available ? implode(', ', array_keys($available)) : 'Unavailable'];
            }
            self::table(['Plan', 'Architecture', 'vCPU', 'RAM (GB)', 'Disk (GB)', 'From / month (net)', 'Available locations'], $rows); return;
        }
        $tab = self::productTab();
        if ($tab === 'mapping') {
            self::heading('Plan mapping', 'arrow-right-left'); $productNames = [];
            foreach (ProductManager::products() as $p) { $productNames[$p->id] = '#' . $p->id . ' ' . $p->name; }
            if (!$productNames) { echo '<div class="hc-empty"><h3>No Hetzner products</h3>'; self::link('Import products', 'products', 'download'); echo '</div>'; return; }
            $pid = (int) ($_GET['product'] ?? array_key_first($productNames));
            echo '<form method="get" class="hc-toolbar"><input type="hidden" name="module" value="hetznercloud"><input type="hidden" name="page" value="products"><input type="hidden" name="tab" value="mapping">'; self::select('Product', 'product', $productNames, $pid); self::button('Load product', 'search'); echo '</form>';
            if (!isset($productNames[$pid])) { throw new \RuntimeException('Select a Hetzner Cloud product.'); }
            $config = Runtime::read('product.' . $pid);
            $chosenAccount = isset($_GET['catalog_account']) ? (int) $_GET['catalog_account'] : (int) ($config['account'] ?? 0);
            $effective = $chosenAccount ?: $account;
            $choices = [0 => 'Global default: ' . ($activeNames[$account] ?? 'Not available')] + $activeNames;
            if ($chosenAccount && !isset($choices[$chosenAccount])) { $choices[$chosenAccount] = ($accountNames[$chosenAccount] ?? '#' . $chosenAccount) . ' (unavailable)'; }
            echo '<form method="get" class="hc-toolbar hc-catalog-account"><input type="hidden" name="module" value="hetznercloud"><input type="hidden" name="page" value="products"><input type="hidden" name="tab" value="mapping"><input type="hidden" name="product" value="' . $pid . '">';
            self::select('Provisioning account', 'catalog_account', $choices, $chosenAccount); self::button('Load plans', 'refresh-cw'); echo '</form>';
            if (!self::accountReady($effective)) { return; }
            $mappingApi = Accounts::api($effective, true, 20); $mappingPricing = Catalog::get($mappingApi, 'pricing'); $planNames = ['' => 'Select server type']; $planLocations = [];
            foreach (Catalog::get($mappingApi, 'types') as $t) { $locs = Catalog::locations($t); $cost = $locs ? min(array_map(function ($l) use ($t) { return Catalog::price($t, $l); }, array_keys($locs))) : 0;
                $planNames[$t['id']] = strtoupper($t['name']) . ' | ' . $cost . ' ' . $mappingPricing['currency'] . '/month | ' . $t['architecture'] . ' | #' . $t['id'];
                $planLocations[$t['id']] = array_keys($locs);
            }
            $locs = ['' => 'Select location']; foreach (Catalog::get($mappingApi, 'locations') as $l) { $locs[$l['name']] = $l['city'] . ' / ' . $l['name']; }
            self::form('mapping', 'hc-grid hc-mapping'); echo '<input type="hidden" name="product" value="' . $pid . '"><input type="hidden" name="account" value="' . $chosenAccount . '">';
            self::select('Server type', 'type', $planNames, $config['type'] ?? '', 'required'); self::select('Default location', 'location', $locs, $config['location'] ?? '', 'required');
            self::button('Save mapping'); echo '</form><script type="application/json" data-plan-locations>' . json_encode($planLocations, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>'; return;
        }
        if ($tab === 'options') {
            self::heading('Shared configurable options', 'layers');
            $os = Runtime::read('shared.os'); $choices = [0 => 'Create / keep managed shared OS option'];
            foreach (Capsule::table('tblproductconfigoptions')->orderBy('id')->get() as $o) {
                try { Options::verify($o->id, 'OS Image'); $choices[$o->id] = '#' . $o->id . ' ' . $o->optionname; }
                catch (\RuntimeException $e) { continue; }
            }
            self::form('os_sync', 'hc-grid'); self::select('Shared OS dropdown (base)', 'os_option', $choices, $os['id'] ?? 0); self::button('Update and link all', 'refresh-cw', isset($activeNames[$account]) ? '' : 'disabled'); echo '</form>';
            self::form('os_policy'); echo OsPolicy::render(); self::button('Save OS availability', 'save'); echo '</form>';
            $rows = []; foreach (ProductManager::products() as $p) {
                $opts = Capsule::table('tblproductconfiglinks')->join('tblproductconfigoptions', 'tblproductconfigoptions.gid', '=', 'tblproductconfiglinks.gid')->where('tblproductconfiglinks.pid', $p->id)->get();
                $rows[] = [$p->id, $p->name, implode(', ', array_map(function ($o) { return '#' . $o->id . ' ' . $o->optionname; }, $opts->all()))];
            }
            self::table(['Product', 'Name', 'Linked Options'], $rows); return;
        }
        if ($tab === 'stock') {
            self::heading('Product stock', 'package');
            self::form('stock'); self::button('Verify stock across accounts', 'refresh-cw', $activeNames ? '' : 'disabled'); echo '</form>';
            self::table(['Product', 'Name', 'Order quantity', 'Visibility'], array_map(function ($p) { return [$p->id, $p->name, $p->stockcontrol ? $p->qty : 'Unlimited', $p->hidden ? 'Hidden' : 'Published']; }, ProductManager::products())); return;
        }
        self::heading('Import & purchase prices', 'download'); if (!self::accountReady($account)) { return; }
        echo '<div class="hc-toolbar"><span>Account: <strong>' . self::e($accountNames[$account]) . '</strong></span>'; self::link('Change default', 'accounts', 'users'); echo '</div>';
        $api = Accounts::api($account, true, 20); $types = Catalog::get($api, 'types'); $pricing = Catalog::get($api, 'pricing');
        $profile = Runtime::read('pricing'); $groups = []; foreach (Capsule::table('tblproductgroups')->get() as $g) { $groups[$g->id] = $g->name; }
        $currencies = []; foreach (Capsule::table('tblcurrencies')->get() as $c) { $currencies[$c->id] = $c->code; }
        self::form('import_start', 'hc-import hc-grid'); self::select('WHMCS product group (new drafts)', 'group', $groups); self::select('Selling currency', 'currency', $currencies, $profile['currency'] ?? 0);
        self::input('Source currency', 'source', $pricing['currency'], 'text', 'readonly'); self::input('Selling units per 1 ' . $pricing['currency'], 'rate', $profile['rate'] ?? '', 'number', 'min="0.000001" step="any" required'); self::input('Profit (%)', 'markup', $profile['markup'] ?? 10, 'number', 'min="0" max="1000" step="0.01" required');
        echo '<div class="hc-wide hc-scroll"><table data-local-table><thead><tr><th><input type="checkbox" data-select-all checked aria-label="Select all plans"></th><th>Plan</th><th>vCPU / RAM / Disk</th><th>Cost / month (' . self::e($pricing['currency']) . ', net)</th><th>IPv4 / month (net)</th><th>Base / month</th><th>With IPv4 / month</th></tr></thead><tbody>';
        foreach ($types as $t) {
            $locations = Catalog::locations($t); if (!$locations) { continue; }
            $costs = []; foreach ($locations as $name => $_) { $costs[$name] = Catalog::price($t, $name); }
            $base = min($costs); $cheapest = array_search($base, $costs, true);
            $ipv4 = Catalog::ipv4Price($pricing, $cheapest);
            echo '<tr data-base-cost="' . self::e($base) . '" data-ipv4-cost="' . self::e($ipv4) . '"><td><input type="checkbox" name="types[]" value="' . (int) $t['id'] . '" checked aria-label="' . self::e($t['name']) . '"></td><td><strong>' . self::e(strtoupper($t['name'])) . '</strong><span class="hc-meta">' . self::e($t['architecture']) . '</span></td><td>' . self::e($t['cores'] . ' / ' . $t['memory'] . ' GB / ' . $t['disk'] . ' GB') . '</td><td>' . self::e(number_format($base, 2)) . '</td><td>' . self::e(number_format($ipv4, 2)) . '</td><td><bdi data-price-base>-</bdi></td><td><bdi data-price-ipv4>-</bdi></td></tr>';
        }
        echo '</tbody></table></div><div class="hc-actions hc-wide">'; self::button('Import / update selected plans', 'download'); echo '<span data-selected-count role="status"></span></div></form><div class="hc-progress" hidden role="status"><progress value="0" max="1"></progress><span></span><button type="button" data-resume hidden>' . PanelIcons::render('refresh-cw') . 'Retry batch</button></div>';
        $job = Runtime::read('import');
        if ($job && empty($job['cancelled']) && (int) ($job['owner'] ?? 0) === (int) $_SESSION['adminid'] && $job['cursor'] < count($job['items'])) {
            echo '<div class="hc-resume" data-job="' . self::e($job['id']) . '" data-done="' . (int) $job['cursor'] . '" data-total="' . count($job['items']) . '"><button type="button" data-import-resume>Resume interrupted import</button></div>';
            self::form('import_cancel'); echo '<input type="hidden" name="job" value="' . self::e($job['id']) . '">'; self::button('Cancel pending import', 'x', 'data-confirm="Cancel the remaining batch? Completed product changes will be preserved."'); echo '</form>';
        }
    }
}
