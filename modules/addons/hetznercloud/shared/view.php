<?php
if (!defined('WHMCS')) { exit; }
if (!class_exists('WhmcsProviderInventoryViewV1', false)) {
    final class WhmcsProviderInventoryViewV1
    {
        public static function render($adapter, $url, $token, $actionField)
        {
            WhmcsProviderInventoryV1::authorize();
            $module = $adapter->module(); $addon = $module === 'OneCloud' ? $module : strtolower($module);
            $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
            $fa = in_array(strtolower($_SESSION['Language'] ?? ''), ['fa','farsi','persian'], true);
            $t = function ($en, $faText) use ($fa, $e) { return $e($fa ? $faText : $en); };
            $base = '../modules/servers/' . $module . '/assets/';
            $icon = ['WHMCS\\Module\\Server\\' . $module . '\\PanelIcons', 'render'];
            $config = ['url' => $url, 'token' => $token, 'actionField' => $actionField, 'fa' => $fa];
            echo '<link rel="stylesheet" href="' . $e($base . ($module === 'NetlenVps' ? '' : 'css/') . 'panel.css?v=unified2') . '">';
            echo '<section class="oc-panel oc-inventory" data-inventory dir="' . ($fa ? 'rtl' : 'ltr') . '"><script type="application/json" data-inventory-config>' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
            echo '<nav class="oc-tabs" aria-label="' . $t('Inventory views', 'نمای فهرست سرورها') . '"><button type="button" data-inventory-tab="remote" aria-pressed="true">' . $icon('server') . $t('All Provider VMs', 'تمام VMهای ارائه‌دهنده') . '</button><button type="button" data-inventory-tab="services" aria-pressed="false">' . $icon('users') . $t('WHMCS Services', 'سرویس‌های WHMCS') . '</button></nav>';
            echo '<div data-inventory-view="remote"><div class="oc-toolbar"><button type="button" data-scan>' . $icon('refresh-cw') . $t('Scan all accounts', 'اسکن تمام حساب‌ها') . '</button><button type="button" data-resume hidden>' . $icon('play') . $t('Resume', 'ادامه') . '</button><button type="button" data-pause hidden>' . $icon('square') . $t('Pause', 'توقف') . '</button><label>' . $t('Search', 'جستجو') . '<input data-inventory-search type="search"></label><label>' . $t('Project', 'پروژه') . '<select data-inventory-project></select></label></div><p data-scan-status role="status"></p><progress data-scan-progress hidden aria-label="' . $t('Scan progress', 'پیشرفت اسکن') . '"></progress><div class="oc-table-wrap"><table><thead><tr>';
            foreach ([['VM ID', 'شناسه VM'], ['Name', 'نام'], ['Account / Project', 'حساب / پروژه'], ['IP', 'آی‌پی'], ['Status', 'وضعیت'], ['Service / Client', 'سرویس / مشتری'], ['Observed', 'زمان دریافت']] as $label) { echo '<th>' . $t(...$label) . '</th>'; }
            echo '</tr></thead><tbody data-inventory-rows></tbody></table></div><div class="oc-toolbar"><button type="button" data-page-prev title="' . $t('Previous page', 'صفحه قبل') . '">' . $icon('chevron-left') . '</button><span data-page-count></span><button type="button" data-page-next title="' . $t('Next page', 'صفحه بعد') . '">' . $icon('chevron-right') . '</button></div>';
            self::attachment($adapter);
            echo '</div>';
            echo '<div data-inventory-view="services" hidden>';
            self::services($adapter, $url, $e, $t);
            echo '</div></section><script src="../modules/addons/' . $e($addon) . '/shared/inventory.js?v=5" defer></script>';
        }
        public static function attachment($adapter, $sid = 0)
        {
            $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $fa = in_array(strtolower($_SESSION['Language'] ?? ''), ['fa','farsi','persian'], true);
            $t = fn($en, $faText) => $e($fa ? $faText : $en);
            $icon = ['WHMCS\\Module\\Server\\' . $adapter->module() . '\\PanelIcons', 'render'];
            // Disassociate controls from WHMCS's outer service form, including without JavaScript.
            $form = 'provider-attachment-' . bin2hex(random_bytes(8));
            echo '<section class="oc-management-section"><h3>' . $icon('plug') . $t('Attach existing VM', 'اتصال VM موجود') . '</h3><div class="oc-form"><label>' . $t('WHMCS service ID', 'شناسه سرویس WHMCS') . '<input form="' . $form . '" data-attach-service type="number" min="1"' . ($sid ? ' value="' . (int) $sid . '" readonly' : '') . '></label><label>' . $t('Account', 'حساب') . '<select form="' . $form . '" data-attach-account>';
            foreach ($adapter->accounts() as $id => $name) { echo '<option value="' . $e($id) . '">' . $e($name) . '</option>'; }
            echo '</select></label><label>VM ID<input form="' . $form . '" data-attach-vm maxlength="120" dir="ltr"></label><button type="button" data-attach-preview>' . $icon('eye') . $t('Verify & preview', 'بررسی و پیش‌نمایش') . '</button></div><div data-attach-detail hidden><dl></dl><label data-attach-recovery hidden><input form="' . $form . '" type="checkbox" data-attach-recover> ' . $t('I confirm recovery of the records listed above. The existing VM and its data will become accessible to the target service client. No server will be created, deleted or started.', 'بازیابی رکوردهای بالا را تأیید می‌کنم. VM موجود و داده‌های آن در دسترس مشتری سرویس مقصد قرار می‌گیرند؛ هیچ سروری ساخته، حذف یا روشن نمی‌شود.') . '</label><button type="button" class="oc-primary" data-attach-confirm>' . $icon('plug') . $t('Confirm attachment', 'تأیید اتصال') . '</button></div><p data-attach-status role="status"></p></section>';
        }
        private static function services($adapter, $url, $e, $t)
        {
            if (method_exists($adapter, 'renderServices')) { $adapter->renderServices($url); return; }
            $query = \WHMCS\Database\Capsule::table('tblhosting AS h')->join('tblproducts AS p', 'p.id', '=', 'h.packageid')->where('p.servertype', $adapter->module());
            $search = is_string($_GET['search'] ?? null) ? trim(substr($_GET['search'], 0, 100)) : '';
            if ($search !== '') { $query->where(function ($q) use ($search) { $q->where('h.domain', 'like', '%' . addcslashes($search, '%_\\') . '%'); if (ctype_digit($search)) { $q->orWhere('h.id', (int) $search); } }); }
            $count = (clone $query)->count(); $page = max(1, min(max(1, (int) ceil($count / 50)), (int) ($_GET['service_page'] ?? 1)));
            $bindings = []; foreach ($adapter->bindings() as $vm => $links) { foreach ($links as $link) { $bindings[$link['service']] = ['vm' => $vm] + $link; } }
            $accounts = $adapter->accounts();
            echo '<form method="get" class="oc-toolbar"><input type="hidden" name="module" value="OneCloud"><input type="hidden" name="view" value="vms"><input type="hidden" name="inventory_view" value="services"><label>' . $t('Search services','جستجوی سرویس‌ها') . '<input name="search" value="' . $e($search) . '"></label><button type="submit">' . $t('Search','جستجو') . '</button></form><div class="oc-table-wrap"><table><thead><tr>';
            foreach ([['Service','سرویس'], ['Client','مشتری'], ['Product','محصول'], ['Name','نام'], ['VM ID','شناسه VM'], ['Account','حساب'], ['Status','وضعیت']] as $label) { echo '<th>' . $t(...$label) . '</th>'; }
            echo '</tr></thead><tbody>';
            foreach ($query->select('h.id','h.userid','h.domain','h.domainstatus','p.name')->orderBy('h.id','desc')->offset(($page - 1) * 50)->limit(50)->get() as $s) {
                $b = $bindings[$s->id] ?? [];
                echo '<tr><td><a href="clientsservices.php?userid=' . (int) $s->userid . '&amp;id=' . (int) $s->id . '">#' . (int) $s->id . '</a></td><td><a href="clientssummary.php?userid=' . (int) $s->userid . '">#' . (int) $s->userid . '</a></td>';
                foreach ([$s->name, $s->domain, $b['vm'] ?? '-', $accounts[$b['account'] ?? ''] ?? '-', $s->domainstatus] as $value) { echo '<td>' . $e($value) . '</td>'; }
                echo '</tr>';
            }
            echo '</tbody></table></div><div class="oc-toolbar">';
            foreach ([$page - 1 => ['Previous','قبل'], $page + 1 => ['Next','بعد']] as $n => $label) {
                if ($n > 0 && $n <= ceil($count / 50)) { echo '<a href="' . $e($url . '&' . ($adapter->module() === 'OneCloud' ? 'view=vms' : 'page=services') . '&service_page=' . $n . '#services') . '">' . $t(...$label) . '</a>'; }
            }
            echo '<span>' . $page . ' / ' . max(1, (int) ceil($count / 50)) . ' (' . $count . ')</span></div>';
        }
    }
}
