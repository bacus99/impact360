<?php

/**
 * Impact360 — TEMPORARY, READ-ONLY schema probe for the Appliance data-quality score.
 *
 * NOT part of the plugin: it lives in tools/ (never served). To use it, copy it to
 *   <glpi>/plugins/impact360/front/fields_probe.php
 * open  https://<glpi>/plugins/impact360/front/fields_probe.php[?id=27]
 * with a profile that has the "config" UPDATE right (only Super-Admin by default; a custom
 * profile granted it would also get in), save the plain-text output, then DELETE the copy
 * from front/. It is not entity-scoped: it reads whatever the database holds.
 *
 * It answers the facts the data-quality design cannot assume (95% rule):
 *   1. section "FIELDS"   — every Fields container attached to Appliance: its real name/label,
 *                           data table, and for each field: label, name, type, the physical
 *                           column(s) it resolves to, whether they exist, how many appliances
 *                           have a value, and the top 3 values (dropdown ids resolved to names).
 *   2. section "TABLES"   — columns of the two non-Fields tables the rules may read
 *                           (webapplications' glpi_plugin_webapplications_appliances and
 *                           glpi_appliances_items_relations), or "MISSING".
 *   3. section "ROW"      — with ?id=<appliance id> (e.g. 27 = Longview): that appliance's
 *                           raw row in each of those tables, to compare with the UI.
 *
 * Writes nothing. Values shown can include business data: admin only (config UPDATE).
 *
 * @license   GPL-3.0-or-later
 */

global $DB;

Session::checkLoginUser();
Session::checkRight('config', UPDATE);

if (!Plugin::isPluginActive('fields') || !class_exists('PluginFieldsContainer')) {
    header('Content-Type: text/plain; charset=utf-8');
    echo "Fields plugin is not active.\n";
    exit;
}

$q    = static fn(string $name): string => $DB->quoteName($name);
$tsv  = static fn(array $cells): string => implode("\t", array_map(
    static fn($c) => str_replace(["\t", "\r", "\n"], ' ', (string) $c),
    $cells
)) . "\n";
$only = isset($_GET['id']) ? (int) $_GET['id'] : 0;

header('Content-Type: text/plain; charset=utf-8');

// ── 1. FIELDS ────────────────────────────────────────────────────────────────
echo "== FIELDS (containers attached to Appliance) ==\n";
echo $tsv(['container_label', 'container_name', 'container_type', 'c_active', 'table', 'rows',
    'field_label', 'field_name', 'type', 'multiple', 'f_active', 'readonly',
    'resolved_columns', 'ref_table', 'colcheck', 'non_empty', 'top_values']);

$containerTables = [];   // for section 3
foreach ($DB->request(['FROM' => 'glpi_plugin_fields_containers']) as $c) {
    $itemtypes = json_decode((string) $c['itemtypes'], true);
    if (!is_array($itemtypes) || !in_array('Appliance', $itemtypes, true)) {
        continue;
    }

    $class = PluginFieldsContainer::getClassname('Appliance', (string) $c['name']);
    $table = class_exists($class) ? $class::getTable() : null;
    $ok    = $table !== null && $DB->tableExists($table);
    $rows  = $ok ? (int) countElementsInTable($table, ['plugin_fields_containers_id' => (int) $c['id']]) : 0;
    if ($ok) {
        $containerTables[] = $table;
    }

    $fields = $DB->request([
        'FROM'  => 'glpi_plugin_fields_fields',
        'WHERE' => ['plugin_fields_containers_id' => (int) $c['id']],
        'ORDER' => 'ranking',
    ]);

    foreach ($fields as $f) {
        $type  = (string) $f['type'];
        $name  = (string) $f['name'];
        $multi = (int) $f['multiple'];
        $cols  = [];     // physical columns
        $ref   = '';     // lookup table used to turn an id into a label

        if ($type === 'header') {
            // no data column
        } elseif ($type === 'dropdown') {
            $cols = ['plugin_fields_' . $name . 'dropdowns_id'];
            $ref  = 'glpi_plugin_fields_' . $name . 'dropdowns';
        } elseif (str_starts_with($type, 'dropdown-')) {
            $cols = [$name];                                  // name already carries any users_id_ prefix
            $ref  = (string) getTableForItemType(substr($type, 9));
        } elseif ($type === 'glpi_item') {
            $cols = ['itemtype_' . $name, 'items_id_' . $name];
        } else {
            $cols = [$name];
        }

        $present = $ok ? array_values(array_filter($cols, static fn($col) => $DB->fieldExists($table, $col))) : [];
        $check   = $cols === [] ? '' : ($ok && count($present) === count($cols) ? 'ok' : 'COLUMN MISSING');
        $filled  = '';
        $sample  = '';

        if ($check === 'ok') {
            $main  = $q($present[count($present) - 1]);
            $where = match (true) {
                $type === 'yesno'                         => "$main = 1",
                $type === 'glpi_item'                     => "$main > 0",
                $type === 'dropdown',
                str_starts_with($type, 'dropdown-')       => $multi ? "COALESCE($main,'') NOT IN ('','[]')" : "$main > 0",
                default                                   => "COALESCE($main,'') <> ''",
            };
            $base = ' FROM ' . $q($table) . ' WHERE ' . $q('plugin_fields_containers_id') . ' = ' . (int) $c['id']
                  . " AND $where";

            $res    = $DB->doQuery('SELECT COUNT(*) AS n' . $base);
            $filled = (int) ($DB->fetchAssoc($res)['n'] ?? 0);

            $res   = $DB->doQuery("SELECT $main AS v, COUNT(*) AS n" . $base . " GROUP BY $main ORDER BY n DESC LIMIT 3");
            $parts = [];
            while ($row = $DB->fetchAssoc($res)) {
                $v = (string) $row['v'];
                if ($ref !== '' && !$multi && ctype_digit($v) && $DB->tableExists($ref)) {
                    $hit = $DB->request(['SELECT' => 'name', 'FROM' => $ref, 'WHERE' => ['id' => (int) $v]])->current();
                    $v  .= '=' . ($hit['name'] ?? '?');
                }
                $parts[] = mb_substr($v, 0, 60) . ' x' . $row['n'];
            }
            $sample = implode(' | ', $parts);
        }

        echo $tsv([(string) $c['label'], (string) $c['name'], (string) $c['type'], (int) $c['is_active'],
            $table ?? 'NO CLASS', $rows, (string) $f['label'], $name, $type, $multi,
            (int) $f['is_active'], (int) $f['is_readonly'], implode('+', $cols), $ref, $check, $filled, $sample]);
    }
}

// ── 2. TABLES ────────────────────────────────────────────────────────────────
echo "\n== TABLES (columns) ==\n";
$others = ['glpi_plugin_webapplications_appliances', 'glpi_appliances_items_relations'];
foreach ($others as $t) {
    if (!$DB->tableExists($t)) {
        echo $t . "\tMISSING\n";
        continue;
    }
    $cols = [];
    foreach ($DB->listFields($t) as $col) {
        $cols[] = $col['Field'] . ':' . $col['Type'];
    }
    echo $t . "\t" . implode(', ', $cols) . "\n";
}

// ── 3. ROW ───────────────────────────────────────────────────────────────────
if ($only > 0) {
    echo "\n== ROW for appliance #$only ==\n";

    $own = ['glpi_appliances' => ['id' => $only]];
    foreach ($containerTables as $t) {
        $own[$t] = ['items_id' => $only, 'itemtype' => 'Appliance'];
    }
    if ($DB->tableExists('glpi_plugin_webapplications_appliances')) {
        $own['glpi_plugin_webapplications_appliances'] = ['appliances_id' => $only];
    }
    foreach ($own as $t => $where) {
        $hit = $DB->request(['FROM' => $t, 'WHERE' => $where, 'LIMIT' => 1])->current();
        echo '-- ' . $t . ($hit ? '' : ' : no row') . "\n";
        foreach ((array) $hit as $col => $val) {
            echo $col . "\t" . mb_substr((string) $val, 0, 200) . "\n";
        }
    }

    // member count, plus relation rows per member (appliances_items.id keys the relations table)
    $members = iterator_to_array($DB->request(['FROM' => 'glpi_appliances_items', 'WHERE' => ['appliances_id' => $only]]), false);
    echo '-- members: ' . count($members) . "\n";
    if ($members !== [] && $DB->tableExists('glpi_appliances_items_relations')) {
        $ids = array_map(static fn($m) => (int) $m['id'], $members);
        $n   = (int) countElementsInTable('glpi_appliances_items_relations', ['appliances_items_id' => $ids]);
        echo '-- relation rows across those members: ' . $n . "\n";
    }
}
