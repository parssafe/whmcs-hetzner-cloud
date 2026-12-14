<?php
namespace WHMCS\Module\Addon\HetznerCloud;
use WHMCS\Database\Capsule;

final class ServiceInventory
{
    private static function e($value) { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    public static function render($url)
    {
        $search = is_string($_GET['search'] ?? null) ? trim(substr($_GET['search'], 0, 100)) : '';
        $page = max(1, min(100000, (int) ($_GET['list_page'] ?? 1)));
        $query = Capsule::table('tblhosting AS h')->join('tblproducts AS p', 'p.id', '=', 'h.packageid')
            ->leftJoin('mod_hetznercloud_services AS b', 'b.service_id', '=', 'h.id')
            ->leftJoin('mod_hetznercloud_accounts AS a', 'a.id', '=', 'b.account_id')->where('p.servertype', 'HetznerCloud');
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('h.domain', 'like', '%' . $search . '%')->orWhere('b.server_id', $search);
                if (ctype_digit($search)) { $q->orWhere('h.id', (int) $search)->orWhere('h.userid', (int) $search); }
            });
        }
        $total = (clone $query)->count(); $pages = max(1, (int) ceil($total / 50)); $page = min($page, $pages);
        $rows = $query->select('h.*', 'p.name AS product_name', 'b.server_id', 'b.account_id', 'a.name AS account_name', 'b.terminated AS binding_terminated')
            ->orderBy('h.id', 'desc')->offset(($page - 1) * 50)->limit(50)->get();
        echo '<h2>Client Services</h2><form method="get" action="addonmodules.php" class="hc-toolbar"><input type="hidden" name="module" value="hetznercloud"><input type="hidden" name="page" value="services"><label>Search <input name="search" maxlength="100" value="' . self::e($search) . '" placeholder="Service, client, hostname or VM ID"></label><button type="submit">Search</button></form>';
        echo '<div class="hc-scroll"><table><thead><tr>';
        foreach (['Service', 'Client', 'Product', 'Hostname', 'IP', 'Account', 'VM ID', 'Status', 'Next due date', 'Actions'] as $label) { echo '<th scope="col">' . self::e($label) . '</th>'; }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $link = 'clientsservices.php?userid=' . (int) $row->userid . '&id=' . (int) $row->id;
            echo '<tr>';
            foreach (['#' . $row->id, '#' . $row->userid, $row->product_name, $row->domain, $row->dedicatedip,
                $row->account_name ?: '-', $row->server_id ?: 'Not assigned', $row->domainstatus, $row->nextduedate ?? '-'] as $value) { echo '<td>' . self::e($value) . '</td>'; }
            echo '<td><a class="hc-button" href="' . self::e($link) . '">Manage</a></td></tr>';
        }
        if (!$total) { echo '<tr><td colspan="10">No services found.</td></tr>'; }
        echo '</tbody></table></div><nav class="hc-actions" aria-label="Service pages"><span>' . $total . ' services | ' . $page . ' / ' . $pages . '</span>';
        foreach (['Previous' => $page - 1, 'Next' => $page + 1] as $label => $target) {
            if ($target >= 1 && $target <= $pages) { echo '<a class="hc-button" href="' . self::e($url . '&page=services&search=' . rawurlencode($search) . '&list_page=' . $target) . '">' . $label . '</a>'; }
        }
        echo '</nav>';
    }
}
