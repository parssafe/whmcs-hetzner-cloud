<?php
if (!defined('WHMCS')) { exit; }
if (!class_exists('WhmcsProviderUiV1', false)) {
    final class WhmcsProviderUiV1
    {
        private static function e($value) { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
        public static function resources(array $labels, callable $icon, array $enabled = [])
        {
            $html = '<div class="oc-resources">';
            foreach (['cpu' => 'cpu', 'ram' => 'memory-stick', 'disk' => 'hard-drive', 'quota' => 'arrow-down-up', 'location' => 'map-pin'] as $key => $symbol) {
                if (array_key_exists($key, $enabled) && !$enabled[$key]) { continue; }
                $html .= '<article class="oc-resource oc-resource-' . $key . '" data-resource="' . $key . '"><div class="oc-resource-heading"><span class="oc-resource-icon">' . $icon($symbol) . '</span><span>' . self::e($labels[$key]) . '</span></div>';
                $html .= $key === 'location' ? '<strong class="oc-location"><img class="oc-flag" alt="" width="22" height="16" hidden><span data-field="location">...</span></strong>' : '<strong data-field="' . $key . '">...</strong>';
                $html .= '<small data-resource-note="' . $key . '">' . self::e(in_array($key, ['cpu', 'ram', 'disk'], true) ? $labels['allocated'] : $labels['loading']) . '</small>';
                if ($key !== 'location') { $html .= '<div class="oc-resource-line" aria-hidden="true"><span></span></div><progress hidden max="100" aria-label="' . self::e($labels['used']) . '"></progress>'; }
                $html .= '</article>';
            }
            return $html . '<article class="oc-resource oc-resource-network" data-resource="nic" hidden><div class="oc-resource-heading"><span class="oc-resource-icon">' . $icon('network') . '</span><span>' . self::e($labels['networkSpeed'] ?? 'Network') . '</span></div><strong><bdi data-field="nic" dir="ltr"></bdi></strong></article></div>';
        }
        public static function tabs(array $labels, callable $icon, array $tabs, $id = '')
        {
            $html = '<nav class="oc-tabs" role="tablist" aria-label="' . self::e($labels['title'] ?? $labels['overview']) . '">';
            $symbols = ['overview' => 'layout-dashboard', 'network' => 'network', 'traffic' => 'chart-no-axes-combined', 'reinstall' => 'disc-3', 'settings' => 'settings-2', 'firewall' => 'shield', 'logs' => 'list', 'ssh' => 'key-round'];
            foreach ($tabs as $key) {
                if (!isset($symbols[$key])) { continue; }
                $attrs = $id !== '' ? ' id="' . self::e($id . '-tab-' . $key) . '" aria-controls="' . self::e($id . '-view-' . $key) . '"' : '';
                $html .= '<button type="button" role="tab" data-tab="' . $key . '" aria-selected="' . ($key === 'overview' ? 'true' : 'false') . '" tabindex="' . ($key === 'overview' ? '0' : '-1') . '"' . $attrs . '>' . $icon($symbols[$key]) . self::e($labels[$key]) . '</button>';
            }
            return $html . '</nav>';
        }
    }
}
