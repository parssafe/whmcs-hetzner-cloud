<?php if (!defined('WHMCS')) { exit; } $controlForm = uniqid('hetznercloud-controls-'); ?>
<?php require_once __DIR__ . '/shared/components.php'; ?>
<link rel="stylesheet" href="<?= $e($asset) ?>css/panel.css?v=1.0-final">
<link rel="stylesheet" href="<?= $e($asset) ?>css/firewall.css?v=1.0-final">
<section data-control-form="<?= $e($controlForm) ?>" class="oc-panel oc-service" dir="<?= $e($labels['dir']) ?>" aria-label="<?= $e($labels['title']) ?>">
    <script type="application/json" class="oc-config"><?= \HetznerCloud_jsonForScript($config) ?></script>
    <template data-copy-icon><?= $icon('copy') ?></template>
    <template data-table-icons><?php foreach (['chevrons-left', 'chevron-left', 'chevron-right', 'chevrons-right'] as $symbol): ?><span data-icon="<?= $e($symbol) ?>"><?= $icon($symbol) ?></span><?php endforeach; ?></template>
    <header class="oc-header">
        <div class="oc-identity">
            <div class="oc-state-line"><span class="oc-badge" data-field="state"><?= $e($labels['loading']) ?></span><span class="oc-subscription"><?= $e($labels['billing']) ?> <b data-field="billingState"><?= $e($labels[$params['status'] ?? 'unknown'] ?? $labels['unknown']) ?></b></span><button class="oc-icon-button oc-refresh" type="button" data-refresh title="<?= $e($labels['refresh']) ?>" aria-label="<?= $e($labels['refresh']) ?>"><?= $icon('refresh-cw') ?></button></div>
            <div class="oc-hostname-heading"><h2 data-field="hostname" dir="ltr"><?= $e(($params['domain'] ?? '') ?: $labels['title']) ?></h2><?php if ($admin || !empty($features['settings'])): ?><button class="oc-icon-button" type="button" data-hostname-edit title="<?= $e($labels['editHostname']) ?>" aria-label="<?= $e($labels['editHostname']) ?>" disabled><?= $icon('pencil') ?></button><?php endif; ?></div>
            <?php if ($admin || !empty($features['settings'])): ?><div class="oc-hostname-editor" data-form="hostname-inline" hidden><label class="oc-sr-only" for="oc-hostname-<?= (int) $params['serviceid'] ?>"><?= $e($labels['hostname']) ?></label><input form="<?= $e($controlForm) ?>" id="oc-hostname-<?= (int) $params['serviceid'] ?>" name="hostname" type="text" dir="ltr" maxlength="253" required autocomplete="off" spellcheck="false"><button class="oc-icon-button" type="button" data-action="HostChange" title="<?= $e($labels['saveHostname']) ?>" aria-label="<?= $e($labels['saveHostname']) ?>"><?= $icon('check') ?></button><button class="oc-icon-button" type="button" data-hostname-cancel title="<?= $e($labels['cancel']) ?>" aria-label="<?= $e($labels['cancel']) ?>"><?= $icon('x') ?></button></div><?php endif; ?>
            <div class="oc-meta">
                <span class="oc-os-label"><img class="oc-os" alt="" width="36" height="36" hidden><span data-field="os"></span></span>
                <span class="oc-inline-value"><bdi data-field="ip"><?= $e($params['dedicatedip'] ?? '') ?></bdi><button class="oc-icon-button oc-copy" type="button" data-copy="ip" title="<?= $e($labels['copy']) ?>" aria-label="<?= $e($labels['copy']) ?>"><?= $icon('copy') ?></button></span>
                <span class="oc-inline-value" data-ipv6-header hidden><bdi data-field="ipv6"></bdi><button class="oc-icon-button oc-copy" type="button" data-copy="ipv6" title="<?= $e($labels['copy']) ?> IPv6" aria-label="<?= $e($labels['copy']) ?> IPv6"><?= $icon('copy') ?></button></span>
            </div>
        </div>
        <div class="oc-header-actions">
            <?php if ($admin || !empty($features['power'])): ?>
                <button class="oc-primary" type="button" data-action="AjaxStart" disabled><?= $icon('play') ?><?= $e($labels['start']) ?></button>
                <button type="button" data-action="AjaxRestart" disabled><?= $icon('rotate-cw') ?><?= $e($labels['restart']) ?></button>
            <?php endif; ?>
            <?php if ($admin || !empty($features['console'])): ?><button class="oc-primary" type="button" data-console-open><?= $icon('monitor') ?><?= $e($labels['console']) ?></button><?php endif; ?>
            <?php if ($admin || !empty($features['power'])): ?>
                <details class="oc-more"><summary title="<?= $e($labels['more']) ?>" aria-label="<?= $e($labels['more']) ?>"><?= $icon('ellipsis') ?></summary><div class="oc-action-menu">
                    <button type="button" data-action="AjaxStop" disabled><?= $icon('square') ?><?= $e($labels['shutdown']) ?></button>
                    <button class="oc-danger" type="button" data-action="AjaxPowerOff" disabled><?= $icon('power') ?><?= $e($labels['forceStop']) ?></button>
                </div></details>
            <?php endif; ?>
        </div>
    </header>
    <div class="oc-notice" data-notice role="status" aria-live="polite" hidden><span data-notice-message></span><button type="button" data-notice-retry hidden><?= $icon('refresh-cw') ?><?= $e($labels['retry']) ?></button></div>
    <div class="oc-warning" data-provider-block role="alert" hidden><?= $icon('triangle-alert') ?><p><?= $e($labels['providerNetworkBlocked']) ?> <bdi data-blocked-families></bdi></p></div>
    <div class="oc-warning" data-quota-block role="status" hidden><?= $icon('triangle-alert') ?><p><?= $e($labels['trafficPowerBlocked']) ?></p></div>
    <div class="oc-installation" data-installation role="status" hidden><div><?= $icon('disc-3') ?><strong><?= $e($labels['installing']) ?></strong><bdi data-install-percent></bdi></div><progress max="100" aria-label="<?= $e($labels['installing']) ?>" hidden></progress></div>
    <?= \WhmcsProviderUiV1::resources($labels, $icon) ?>
    <?php $visibleTabs = array_values(array_filter(['overview', 'network', 'traffic', 'reinstall', 'settings', 'firewall', 'logs', 'ssh'], function ($tab) use ($admin, $features) { return $tab === 'overview' || $admin || !empty($features[$tab]) || ($tab === 'settings' && !empty($features['recovery'])); })); ?>
    <?= \WhmcsProviderUiV1::tabs($labels, $icon, $visibleTabs) ?>
    <div class="oc-loading" data-loading role="status" hidden><?= $icon('loader-circle') ?><span><?= $e($labels['loading']) ?></span></div>
    <div class="oc-content" role="tabpanel" data-view="overview">
        <div class="oc-section-heading"><h3><?= $icon('key-round') ?><?= $e($labels['connection']) ?></h3><div class="oc-service-spec"><span><?= $e($labels['plan']) ?> <bdi data-field="plan">...</bdi></span><bdi data-field="architecture"></bdi><span>VM <bdi><?= $e($vmId) ?></bdi></span></div></div>
        <div class="oc-connection">
            <div class="oc-connection-field"><label><?= $e($labels['ip']) ?></label><div class="oc-value-group"><bdi data-field="ip"><?= $e($params['dedicatedip'] ?? '') ?></bdi><button class="oc-icon-button oc-copy" type="button" data-copy="ip" title="<?= $e($labels['copy']) ?>" aria-label="<?= $e($labels['copy']) ?>"><?= $icon('copy') ?></button></div></div>
            <div class="oc-connection-field"><label><?= $e($labels['username']) ?></label><div class="oc-value-group"><bdi data-field="username"><?= $e(\HetznerCloud_serviceUsername($params)) ?></bdi><button class="oc-icon-button oc-copy" type="button" data-copy="username" title="<?= $e($labels['copy']) ?>" aria-label="<?= $e($labels['copy']) ?>"><?= $icon('copy') ?></button></div></div>
            <?php if ($admin || !empty($features['password'])): ?>
            <div class="oc-connection-field oc-credential"><label><?= $e($labels['password']) ?></label><div class="oc-value-group"><span class="oc-mask" aria-label="<?= $e($labels['hiddenPassword']) ?>">&#8226;&#8226;&#8226;&#8226;&#8226;&#8226;&#8226;&#8226;&#8226;&#8226;&#8226;&#8226;</span><div class="oc-secret" hidden><input form="<?= $e($controlForm) ?>" type="password" readonly autocomplete="off" dir="ltr" aria-label="<?= $e($labels['password']) ?>"></div><button class="oc-icon-button" type="button" data-reveal title="<?= $e($labels['reveal']) ?>" aria-label="<?= $e($labels['reveal']) ?>"><?= $icon('eye') ?></button><button class="oc-icon-button" type="button" data-hide-secret title="<?= $e($labels['hide']) ?>" aria-label="<?= $e($labels['hide']) ?>" hidden><?= $icon('eye-off') ?></button><button class="oc-icon-button oc-copy" type="button" data-copy="password" title="<?= $e($labels['copy']) ?>" aria-label="<?= $e($labels['copy']) ?>" disabled><?= $icon('copy') ?></button></div></div>
            <?php endif; ?>
        </div>
        <?php if ($admin || !empty($features['password'])): ?><div class="oc-credential-footer"><p><?= $e($labels['deliveryPassword']) ?></p><button type="button" data-action="AjaxPassChange" <?= $config['active'] ? '' : 'disabled' ?>><?= $icon('key-round') ?><?= $e($labels['reset']) ?></button></div><?php endif; ?>
    </div>
    <div class="oc-content" role="tabpanel" data-view="network" hidden>
        <div class="oc-section-heading"><h3><?= $icon('network') ?><?= $e($labels['ipAddresses']) ?></h3><?php if ($admin || !empty($features['ip_change'])): ?><button type="button" data-action="ChangePrimaryIpv4" disabled><?= $icon('refresh-cw') ?><?= $e($labels['changeIpv4']) ?></button><?php endif; ?></div>
        <?php if ($admin || !empty($features['ip_change'])): ?><p class="oc-muted" data-ip-change-note hidden></p><?php endif; ?>
        <div class="oc-notice" data-network-notice="ips" role="status" aria-live="polite" hidden><span></span><button type="button" data-network-retry="ips"><?= $icon('refresh-cw') ?><?= $e($labels['retry']) ?></button></div><div data-table="network"></div>
        <div class="oc-section-heading"><h3><?= $icon('globe') ?><?= $e($labels['rdns']) ?></h3></div>
        <div class="oc-notice" data-network-notice="ptr" role="status" aria-live="polite" hidden><span></span><button type="button" data-network-retry="ptr"><?= $icon('refresh-cw') ?><?= $e($labels['retry']) ?></button></div><div data-table="rdns"></div>
        <details class="oc-disclosure"><summary><?= $e($labels['managePtr']) ?><?= $icon('chevron-down') ?></summary>
            <div class="oc-form" data-form="ptr"><label><?= $e($labels['rdns']) ?><select form="<?= $e($controlForm) ?>" name="record_id"></select></label><label><?= $e($labels['hostname']) ?><input form="<?= $e($controlForm) ?>" name="ptr_hostname" dir="ltr" maxlength="253"></label><button type="button" data-action="RdnsEdit"><?= $icon('save') ?><?= $e($labels['edit']) ?></button><button type="button" data-action="RdnsDelete" class="oc-danger"><?= $icon('x') ?><?= $e($labels['delete']) ?></button></div>
            <div class="oc-form" data-form="rdns"><label><?= $e($labels['ip']) ?><input form="<?= $e($controlForm) ?>" name="ip" type="text" dir="ltr" maxlength="64"></label><label><?= $e($labels['hostname']) ?><input form="<?= $e($controlForm) ?>" name="hostname" type="text" dir="ltr" maxlength="253"></label><button class="oc-primary" type="button" data-action="RdnsAdd"><?= $icon('plus') ?><?= $e($labels['addPtr']) ?></button></div>
        </details>
    </div>
    <div class="oc-content" role="tabpanel" data-view="traffic" hidden>
        <div class="oc-section-heading"><h3><?= $icon('arrow-down-up') ?><?= $e($labels['traffic']) ?></h3><span class="oc-muted"><?= $e($labels['billingPeriod']) ?></span></div>
        <div class="oc-traffic-summary" data-traffic-summary></div>
        <div class="oc-traffic-toolbar"><div class="oc-segments"><?php foreach (['today', 'weekly', 'monthly'] as $period): ?><button type="button" data-period="<?= $e($period) ?>" aria-pressed="false"><?= $e($labels[$period]) ?></button><?php endforeach; ?></div><div class="oc-form"><label><?= $e($labels['from']) ?><input form="<?= $e($controlForm) ?>" type="date" name="from"></label><label><?= $e($labels['to']) ?><input form="<?= $e($controlForm) ?>" type="date" name="to"></label><button class="oc-icon-button" type="button" data-traffic title="<?= $e($labels['apply']) ?>" aria-label="<?= $e($labels['apply']) ?>"><?= $icon('check') ?></button></div></div>
        <p class="oc-muted"><?= $e($labels['periodNote']) ?></p><canvas class="oc-chart" height="220" aria-label="<?= $e($labels['traffic']) ?>" role="img"></canvas><div data-table="traffic"></div><p class="oc-muted"><?= $e($labels['providerDates']) ?></p>
    </div>
    <div class="oc-content" role="tabpanel" data-view="reinstall" hidden>
        <div class="oc-section-heading"><h3><?= $icon('disc-3') ?><?= $e($labels['family']) ?></h3><button type="button" data-templates-retry hidden><?= $icon('refresh-cw') ?><?= $e($labels['retry']) ?></button></div>
        <p data-templates-status role="status" aria-live="polite" hidden></p>
        <p class="oc-warning" data-rebuild-status role="status" aria-live="polite" hidden></p>
        <label class="oc-sr-only"><?= $e($labels['family']) ?><select form="<?= $e($controlForm) ?>" name="family" tabindex="-1"></select></label><div class="oc-os-families" role="group" aria-label="<?= $e($labels['family']) ?>"></div>
        <div class="oc-form oc-version"><label><?= $e($labels['version']) ?><select form="<?= $e($controlForm) ?>" name="LinuxOS"></select></label></div>
        <div class="oc-warning"><?= $icon('triangle-alert') ?><p><?= $e($labels['erase']) ?></p></div><button type="button" data-action="Rebuild" class="oc-danger oc-danger-fill" disabled><?= $icon('disc-3') ?><?= $e($labels['reinstall']) ?></button>
    </div>
    <div class="oc-content" role="tabpanel" data-view="settings" hidden>
        <div class="oc-settings-grid">
            <?php if ($admin || !empty($features['settings'])): ?>
            <section class="oc-setting"><h3><?= $icon('server') ?><?= $e($labels['hostname']) ?></h3><div class="oc-form" data-form="hostname"><label><?= $e($labels['hostname']) ?><input form="<?= $e($controlForm) ?>" type="text" name="hostname" dir="ltr" maxlength="253" value="<?= $e($params['domain'] ?? '') ?>"></label><button type="button" data-action="HostChange" title="<?= $e($labels['saveHostname']) ?>" aria-label="<?= $e($labels['saveHostname']) ?>"><?= $icon('save') ?></button></div><p><?= $e($labels['rebootRequired']) ?></p></section>
            <?php endif; ?>
            <?php if ($admin || !empty($features['recovery'])): ?>
            <section class="oc-setting"><h3><?= $icon('shield-check') ?><?= $e($labels['recovery']) ?></h3><div class="oc-setting-status"><span><?= $e($labels['rescueState']) ?></span><span class="oc-badge" data-rescue-state><?= $e($labels['unknown']) ?></span></div><div data-rescue-credential hidden><label><?= $e($labels['rescuePassword']) ?><input form="<?= $e($controlForm) ?>" data-rescue-secret readonly type="password" autocomplete="off" dir="ltr"></label><div class="oc-actions"><button type="button" class="oc-icon-button" data-rescue-reveal title="<?= $e($labels['reveal']) ?>" aria-label="<?= $e($labels['reveal']) ?>"><?= $icon('eye') ?></button><button type="button" class="oc-icon-button" data-copy="rescue-password" title="<?= $e($labels['copy']) ?>" aria-label="<?= $e($labels['copy']) ?>"><?= $icon('copy') ?></button></div></div><div class="oc-actions"><button type="button" data-action="RescueEnable"><?= $icon('shield-check') ?><?= $e($labels['rescueEnable']) ?></button><button type="button" data-action="RescueDisable"><?= $icon('x') ?><?= $e($labels['rescueDisable']) ?></button></div></section>
            <?php endif; ?>
            <?php if ($admin || !empty($features['settings'])): ?>
            <section class="oc-setting"><h3><?= $icon('disc-3') ?>ISO</h3><div class="oc-setting-status"><span><?= $e($labels['isoMounted']) ?></span><bdi data-iso-state><?= $e($labels['unknown']) ?></bdi></div><p data-iso-empty hidden><?= $e($labels['isoEmpty']) ?></p><div class="oc-form"><label>ISO<select form="<?= $e($controlForm) ?>" name="isoimg" disabled><option value=""><?= $e($labels['loading']) ?></option></select></label><button type="button" data-action="IsoMount"><?= $icon('disc-3') ?><?= $e($labels['mount']) ?></button><button type="button" data-action="IsoUnmount"><?= $icon('x') ?><?= $e($labels['unmount']) ?></button></div></section>
            <?php endif; ?>
            <section class="oc-setting"><h3><?= $icon('arrow-down-up') ?><?= $e($labels['bandSuspend']) ?></h3><span class="oc-badge" data-field="bandSuspend"><?= $e($labels['unknown']) ?></span><p data-traffic-policy></p></section>
        </div>
    </div>
    <div class="oc-content" role="tabpanel" data-view="logs" hidden><div class="oc-section-heading"><h3><?= $icon('list') ?><?= $e($labels['logs']) ?></h3></div><div data-table="logs"></div><p><?= $e($labels['logsNote']) ?></p></div>
    <div class="oc-content" role="tabpanel" data-view="ssh" hidden>
        <div class="oc-section-heading"><h3><?= $icon('key-round') ?><?= $e($labels['ssh']) ?></h3></div><p><?= $e($labels['sshNotice']) ?></p><div data-table="ssh"></div>
        <div class="oc-form oc-ssh-form"><label><?= $e($labels['keyName']) ?><input form="<?= $e($controlForm) ?>" name="key_name" maxlength="80" autocomplete="off"></label><label><?= $e($labels['publicKey']) ?><textarea form="<?= $e($controlForm) ?>" name="public_key" dir="ltr" maxlength="4096" rows="3" spellcheck="false" autocomplete="off"></textarea></label></div><button class="oc-primary" type="button" data-action="SshAdd"><?= $icon('plus') ?><?= $e($labels['registerKey']) ?></button>
    </div>
    <?php if ($admin || !empty($features['console'])): ?>
<dialog class="oc-console" aria-label="<?= $e($labels['consoleTitle']) ?>">
    <div class="oc-section-heading"><h3><?= $icon('monitor') ?><?= $e($labels['consoleTitle']) ?></h3><span data-console-state role="status" aria-live="polite"></span><button type="button" class="oc-icon-button" data-console-close title="<?= $e($labels['close']) ?>" aria-label="<?= $e($labels['close']) ?>"><?= $icon('x') ?></button></div>
    <div data-console-view="online"><div class="oc-actions"><button type="button" data-console-reconnect><?= $icon('plug') ?><?= $e($labels['reconnect']) ?></button><button type="button" data-console-disconnect><?= $icon('x') ?><?= $e($labels['disconnect']) ?></button><button type="button" data-console-fullscreen title="<?= $e($labels['fullscreen']) ?>" aria-label="<?= $e($labels['fullscreen']) ?>"><?= $icon('maximize') ?></button><button type="button" data-console-cad>Ctrl+Alt+Del</button></div><div class="oc-console-diagnostic" data-console-diagnostic hidden></div><div class="oc-console-screen"></div></div>
</dialog>
    <?php endif; ?>
    <?php if ($admin || !empty($features['firewall'])): ?><div class="oc-content" role="tabpanel" data-view="firewall" hidden>
        <template data-firewall-icons><?php foreach (['plus', 'trash-2', 'refresh-cw', 'save', 'shield', 'x'] as $symbol): ?><span data-fw-icon="<?= $symbol ?>"><?= $icon($symbol) ?></span><?php endforeach; ?></template>
        <div data-firewall-content></div>
    </div><?php endif; ?>
    <footer class="oc-footer"><span data-field="cache"><?= $e($labels['local']) ?></span></footer>
    <dialog class="oc-dialog"><h3><?= $icon('triangle-alert') ?><?= $e($labels['confirm']) ?></h3><p data-confirm-message></p><label class="oc-confirm-label" hidden><?= $e($labels['vmIdentifier']) ?> <bdi><?= $e($vmId) ?></bdi><input form="<?= $e($controlForm) ?>" type="text" dir="ltr" autocomplete="off"></label><div class="oc-actions"><button type="button" data-cancel><?= $e($labels['cancel']) ?></button><button class="oc-danger-fill" type="button" data-confirm><?= $e($labels['continue']) ?></button></div></dialog>
</section>
<script src="<?= $e($asset) ?>js/table-controls.js?v=1.0.0" defer></script>
<script src="<?= $e($asset) ?>js/firewall.js?v=1.0-final" defer></script>
<script src="<?= $e($asset) ?>js/panel.js?v=1.0-final" defer></script>
