<?php

/**
 * Offline test of src/DataQualityReader.php against an in-memory fake of GLPI's $DB.
 *
 *   C:\php\php.exe tests/dataquality_reader.php        (exit code 0 = all passed)
 *
 * The fake is seeded with production's TC Services column names, the dropdown values pasted from
 * production (2026-12-14) and appliance 27's real row, so the reader's data flow (column choice,
 * label resolution, missing-row handling, member visibility, skipped sources) is exercised without
 * a GLPI. It does NOT prove the SQL or the GLPI API calls: the fake accepts equality / IN criteria
 * only and ignores SELECT, ORDER and LIMIT. The GLPI-facing calls were read against the GLPI
 * 11.0.13 source; the first run on the real server remains the real test.
 */

namespace {
    function __(string $s, string $d = ''): string { return $s; }
    function getEntitiesRestrictCriteria(): array { return []; }
    function getTableForItemType(string $t): string { return 'glpi_' . strtolower($t) . 's'; }

    class Plugin
    {
        public static bool $fieldsActive = true;
        public static function isPluginActive(string $k): bool { return $k !== 'fields' || self::$fieldsActive; }
    }
    class PluginFieldsContainer
    {
        public static function getClassname(string $itemtype, string $name): string { return 'PluginFieldsApplianceTcservice'; }
    }
    class PluginFieldsApplianceTcservice
    {
        public static function getTable(): string { return 'glpi_plugin_fields_appliancetcservices'; }
    }
    class Computer
    {
        public static function getTable(): string { return 'glpi_computers'; }
    }

    class FakeDB
    {
        /** @param array<string,array{cols:list<string>,rows:list<array>}> $tables */
        public function __construct(public array $tables) {}
        public function tableExists(string $t): bool { return isset($this->tables[$t]); }
        public function fieldExists(string $t, string $c): bool { return isset($this->tables[$t]) && in_array($c, $this->tables[$t]['cols'], true); }
        public function request(array $p): array
        {
            $t = $p['FROM'];
            if (!isset($this->tables[$t])) {
                throw new \RuntimeException("no table $t");
            }
            $out = [];
            foreach ($this->tables[$t]['rows'] as $row) {
                $ok = true;
                foreach ($p['WHERE'] ?? [] as $col => $cond) {
                    if (!is_string($col)) { continue; }
                    $have = $row[$col] ?? null;
                    if (is_array($cond) ? !in_array($have, $cond) : $have != $cond) { $ok = false; break; }
                }
                if ($ok) { $out[] = $row; }
            }
            return $out;
        }
    }
}

namespace GlpiPlugin\Impact360 {
    // Real files, real code. VulnPriority is only needed for isProduction().
    require __DIR__ . '/../src/DataQuality.php';
    require __DIR__ . '/../src/VulnPriority.php';
    require __DIR__ . '/../src/DataQualityReader.php';

    $failed = 0;
    $count  = 0;
    $check  = function (string $name, $expected, $actual) use (&$failed, &$count): void {
        $count++;
        if ($expected !== $actual) {
            $failed++;
            echo "FAIL  $name\n      expected: " . var_export($expected, true) . "\n      actual:   " . var_export($actual, true) . "\n";
        }
    };

    $FT  = 'glpi_plugin_fields_appliancetcservices';
    $fcols = ['id', 'items_id', 'itemtype', 'plugin_fields_containers_id',
        'users_id_ownermanagementfield', 'plugin_fields_criticalitytierfielddropdowns_id',
        'plugin_fields_recoverytimeobjectivefielddropdowns_id', 'plugin_fields_recoverypointobjectivefielddropdowns_id',
        'isdisasterrecoveryfield', 'lastdisasterrecoverytestedfield', 'nextdisasterrecoveryplanningfield',
        'plugin_fields_drsolutiontypefielddropdowns_id', 'drdocumentationurlfield',
        'plugin_fields_blackteststatusfielddropdowns_id', 'blacktesteddatefield', 'users_id_blacktestedbyfield',
        // stale plain twins that must never be read:
        'recoverytimeobjectivefield', 'tierlevelfield'];

    $recent = date('Y-m-d', strtotime('-3 months'));
    $future = date('Y-m-d', strtotime('+6 months'));

    /** Fresh fake DB per scenario. */
    $make = function (array $over = []) use ($FT, $fcols, $recent, $future): \FakeDB {
        $tables = [
            'glpi_appliances' => ['cols' => ['id', 'appliancetypes_id', 'manufacturers_id', 'applianceenvironments_id'], 'rows' => [
                ['id' => 27, 'appliancetypes_id' => 0, 'manufacturers_id' => 0, 'applianceenvironments_id' => 1],   // Longview, PRD
                ['id' => 28, 'appliancetypes_id' => 4, 'manufacturers_id' => 2, 'applianceenvironments_id' => 0],   // never saved in TC Services
            ]],
            'glpi_applianceenvironments' => ['cols' => ['id', 'name'], 'rows' => [['id' => 1, 'name' => 'PRD']]],
            'glpi_groups_items' => ['cols' => ['id', 'groups_id', 'itemtype', 'items_id', 'type'], 'rows' => [
                ['id' => 1, 'groups_id' => 9, 'itemtype' => 'Appliance', 'items_id' => 28, 'type' => 2],
                ['id' => 2, 'groups_id' => 7, 'itemtype' => 'Appliance', 'items_id' => 27, 'type' => 1],           // normal group: must NOT count
            ]],
            'glpi_plugin_fields_containers' => ['cols' => ['id', 'name', 'itemtypes', 'is_active'], 'rows' => [
                ['id' => 24, 'name' => 'tcservice', 'itemtypes' => '["Appliance"]', 'is_active' => 1],
            ]],
            $FT => ['cols' => $fcols, 'rows' => [[
                'id' => 19, 'items_id' => 27, 'itemtype' => 'Appliance', 'plugin_fields_containers_id' => 24,
                'users_id_ownermanagementfield' => 129,
                'plugin_fields_criticalitytierfielddropdowns_id' => 3,
                'plugin_fields_recoverytimeobjectivefielddropdowns_id' => 0,
                'plugin_fields_recoverypointobjectivefielddropdowns_id' => 0,
                'isdisasterrecoveryfield' => 1,
                'lastdisasterrecoverytestedfield' => $recent, 'nextdisasterrecoveryplanningfield' => $future,
                'plugin_fields_drsolutiontypefielddropdowns_id' => 11, 'drdocumentationurlfield' => '',
                'plugin_fields_blackteststatusfielddropdowns_id' => 1,
                'blacktesteddatefield' => '2026-02-24', 'users_id_blacktestedbyfield' => 1455,
                'recoverytimeobjectivefield' => 6, 'tierlevelfield' => 5,                                           // stale twins, ignored
            ]]],
            'glpi_plugin_fields_criticalitytierfielddropdowns' => ['cols' => ['id', 'name'], 'rows' => [
                ['id' => 3, 'name' => 'Tier 2 - Business Critical (RTO 12Hr, RPO 24Hr)'],
            ]],
            'glpi_plugin_fields_recoverytimeobjectivefielddropdowns' => ['cols' => ['id', 'name'], 'rows' => [['id' => 6, 'name' => '12h']]],
            'glpi_plugin_fields_recoverypointobjectivefielddropdowns' => ['cols' => ['id', 'name'], 'rows' => [['id' => 4, 'name' => '12Hr']]],
            'glpi_plugin_fields_drsolutiontypefielddropdowns' => ['cols' => ['id', 'name'], 'rows' => [
                ['id' => 11, 'name' => 'VSAN Failover'], ['id' => 14, 'name' => 'No Redundancy Planned or Required'],
            ]],
            'glpi_plugin_fields_blackteststatusfielddropdowns' => ['cols' => ['id', 'name'], 'rows' => [
                ['id' => 1, 'name' => 'Success'],
                ['id' => 11, 'name' => 'Success - Hardware Required For Full Functionality'],
            ]],
            'glpi_plugin_webapplications_appliances' => ['cols' => ['id', 'appliances_id', 'version', 'editor', 'number_users'], 'rows' => [
                ['id' => 1, 'appliances_id' => 28, 'version' => '14.2', 'editor' => 5, 'number_users' => 250],
            ]],
            'glpi_appliances_items' => ['cols' => ['id', 'appliances_id', 'itemtype', 'items_id'], 'rows' => [
                ['id' => 100, 'appliances_id' => 27, 'itemtype' => 'Computer', 'items_id' => 1],
                ['id' => 101, 'appliances_id' => 27, 'itemtype' => 'Computer', 'items_id' => 2],
                ['id' => 102, 'appliances_id' => 27, 'itemtype' => 'Computer', 'items_id' => 3],
                ['id' => 103, 'appliances_id' => 27, 'itemtype' => 'Computer', 'items_id' => 4],    // not visible (not in glpi_computers)
                ['id' => 104, 'appliances_id' => 28, 'itemtype' => 'Computer', 'items_id' => 5],
            ]],
            'glpi_appliances_items_relations' => ['cols' => ['id', 'appliances_items_id', 'itemtype', 'items_id'], 'rows' => [
                ['id' => 1, 'appliances_items_id' => 104, 'itemtype' => 'Computer', 'items_id' => 9],
            ]],
            'glpi_computers' => ['cols' => ['id', 'name', 'entities_id'], 'rows' => [
                ['id' => 1, 'name' => 'lidsoradev05', 'entities_id' => 0],
                ['id' => 2, 'name' => 'N/A', 'entities_id' => 0],
                ['id' => 3, 'name' => 'lprdweb01', 'entities_id' => 0],
                ['id' => 5, 'name' => 'lprdsql01', 'entities_id' => 0],
            ]],
        ];
        foreach ($over as $t => $def) {
            if ($def === null) { unset($tables[$t]); } else { $tables[$t] = $def; }
        }
        return new \FakeDB($tables);
    };

    $run = function (array $over = []) use ($make): array {
        $GLOBALS['DB'] = $make($over);
        \Plugin::$fieldsActive = true;
        return DataQualityReader::evaluate([27, 28]);
    };

    // ── Longview-like appliance 27, everything readable ─────────────────────
    $out = $run();
    $r   = $out['results'][27];
    $R   = fn(string $id) => $r['rules'][$id]['status'];
    $check('27: both appliances evaluated', [27, 28], array_keys($out['results']));
    $check('27: no notes', [], $out['notes']);
    $check('27: tier read from the criticality dropdown, not the twin', 2, $r['tier']);
    $check('27: owner set', 'pass', $R('C01'));
    $check('27: group: the normal group does not count', 'fail', $R('C03'));
    $check('27: type 0 is empty', 'fail', $R('C04'));
    $check('27: RTO empty (stale twin 6 is ignored)', 'fail', $R('C09'));
    $check('27: RPO empty', 'fail', $R('C10'));
    $check('27: no webapplications row = empty version', 'fail', $R('C06'));
    $check('27: DR url empty', 'fail', $R('C11'));
    $check('27: H01 empty targets', 'fail', $R('H01'));
    $check('27: Black test success with date and tester', 'pass', $R('H02'));
    $check('27: DR complete and current', 'pass', $R('H03'));
    $check('27: PRD with a dev member', 'fail', $R('H04'));
    $check('27: N/A member', 'fail', $R('H05'));
    $check('27: hidden member dropped (3 of 3 visible have no relation)', '3 of 3 member(s) have no relation', $r['rules']['H06']['reason']);
    $check('27: red', 'red', $r['level']);

    // ── Appliance 28: no TC Services row, a webapplications row, a tech group ─
    $r = $out['results'][28];
    $check('28: no Fields row => owner empty => blocker', true, $r['blocker']);
    $check('28: red because of the blocker', 'red', $r['level']);
    $check('28: tier empty (not skipped)', 'fail', $r['rules']['C02']['status']);
    $check('28: tech group counts', 'pass', $r['rules']['C03']['status']);
    $check('28: version from webapplications', 'pass', $r['rules']['C06']['status']);
    $check('28: members all have relations', 'pass', $r['rules']['H06']['status']);
    $check('28: environment unset is not production', 'na', $r['rules']['H04']['status']);

    // ── Tiles ───────────────────────────────────────────────────────────────
    $tiles = DataQualityReader::tiles($out['results']);
    $check('tiles: score and level carried', ['red', true], [$tiles[27]['ql'], is_int($tiles[27]['q'])]);
    $check('tiles: failing count', count($out['results'][27]['fail']), $tiles[27]['qn']);
    $check('tiles: tooltip lists at most 8 rules + ellipsis', true, substr_count($tiles[27]['qt'], "\n") <= 8);

    // ── Skipped, never failed: sources that cannot be read ──────────────────
    $out = $run(['glpi_plugin_webapplications_appliances' => null]);
    $check('no webapplications table: C06 skipped', 'skipped', $out['results'][27]['rules']['C06']['status']);
    $check('no webapplications table: reported, so a partial score is never mistaken for a full one', true, (bool) preg_grep('/webapplications/', $out['notes']));

    $out = $run([$FT => null]);
    $check('no Fields data table: C01 skipped', 'skipped', $out['results'][27]['rules']['C01']['status']);
    $check('no Fields data table: tier rules skipped too', 'skipped', $out['results'][27]['rules']['C09']['status']);
    $check('no Fields data table: reported', true, $out['notes'] !== []);

    $out = $run(['glpi_plugin_fields_containers' => ['cols' => ['id', 'name', 'itemtypes', 'is_active'], 'rows' => []]]);
    $check('container missing: C02 skipped', 'skipped', $out['results'][27]['rules']['C02']['status']);
    $check('container missing: reported by name', true, (bool) preg_grep('/"tcservice"/', $out['notes']));

    $GLOBALS['DB'] = $make();
    \Plugin::$fieldsActive = false;
    $out = DataQualityReader::evaluate([27]);
    $check('Fields plugin inactive: skipped + reported', ['skipped', true], [$out['results'][27]['rules']['C01']['status'], $out['notes'] !== []]);
    \Plugin::$fieldsActive = true;

    // Environment label travels with the result (the CSV uses it).
    $check('env label from the core column', 'PRD', $run()['results'][27]['env_label']);
    $check('no environment => empty label', '', $run()['results'][28]['env_label']);

    // A dropdown value that no longer exists is unreadable, never an invented text such as "#24".
    $orphan = $make()->tables[$FT];
    $orphan['rows'][0]['plugin_fields_recoverytimeobjectivefielddropdowns_id'] = 24;      // no such option
    $out = $run([$FT => $orphan]);
    $check('orphan RTO id: C09 skipped, not passed', 'skipped', $out['results'][27]['rules']['C09']['status']);
    $check('orphan RTO id: H01 skipped, not judged on a made-up number', 'skipped', $out['results'][27]['rules']['H01']['status']);
    $check('orphan RTO id: reported', true, (bool) preg_grep('/no longer exists/', $out['notes']));
    $check('orphan RTO id: other rules unaffected', 'pass', $out['results'][27]['rules']['C01']['status']);

    $out = $run(['glpi_plugin_fields_recoverytimeobjectivefielddropdowns' => null]);
    $check('RTO dropdown table missing: rule skipped + reported', ['skipped', true], [$out['results'][27]['rules']['C09']['status'], (bool) preg_grep('/recoverytimeobjective/', $out['notes'])]);

    // DR declared but the solution type says there is none.
    $noDr = $make()->tables[$FT];
    $noDr['rows'][0]['plugin_fields_drsolutiontypefielddropdowns_id'] = 14;
    $out = $run([$FT => $noDr]);
    $check('DR = Yes with "No Redundancy Planned or Required" fails H03', 'fail', $out['results'][27]['rules']['H03']['status']);

    // A source that throws only costs its own rules; evaluate() never throws.
    $GLOBALS['DB'] = new class($make()->tables) extends \FakeDB {
        public function tableExists(string $t): bool
        {
            if ($t === 'glpi_groups_items') { throw new \RuntimeException('boom'); }
            return parent::tableExists($t);
        }
    };
    $out = DataQualityReader::evaluate([27, 28]);
    $check('a throwing source: results still returned', [27, 28], array_keys($out['results']));
    $check('a throwing source: its rule skipped', 'skipped', $out['results'][27]['rules']['C03']['status'] ?? 'missing');
    $check('a throwing source: reported', true, (bool) preg_grep('/group in charge/', $out['notes']));

    // Tooltip: the ellipsis only appears when something is really left out.
    $mk = static function (int $n): array {
        $rules = [];
        $fail  = [];
        for ($i = 1; $i <= $n; $i++) {
            $rules['R' . $i] = ['label' => 'Rule ' . $i, 'reason' => ''];
            $fail[] = 'R' . $i;
        }
        return [1 => ['score' => 10, 'level' => 'red', 'fail' => $fail, 'rules' => $rules]];
    };
    $check('tooltip: 8 rules, no ellipsis', 8, substr_count(DataQualityReader::tiles($mk(8))[1]['qt'], "\n") + 1);
    $check('tooltip: 8 rules end with a rule', '- Rule 8', substr(DataQualityReader::tiles($mk(8))[1]['qt'], -8));
    $check('tooltip: 9 rules, 8 + ellipsis', '...', substr(DataQualityReader::tiles($mk(9))[1]['qt'], -3));

    // A column that went missing skips only its own rule.
    $cols = array_values(array_diff($fcols, ['users_id_blacktestedbyfield']));
    $tbl  = $make()->tables[$FT];
    $tbl['cols'] = $cols;
    $out = $run([$FT => $tbl]);
    $check('missing bt_by column: H02 skipped, not passed', 'skipped', $out['results'][27]['rules']['H02']['status']);
    $check('missing bt_by column: other rules unaffected', 'pass', $out['results'][27]['rules']['C01']['status']);

    $out = $run(['glpi_appliances_items' => null]);
    $check('members unreadable: H04/H05/H06 skipped', ['skipped', 'skipped', 'skipped'],
        [$out['results'][27]['rules']['H04']['status'], $out['results'][27]['rules']['H05']['status'], $out['results'][27]['rules']['H06']['status']]);

    // ── Guards ──────────────────────────────────────────────────────────────
    $GLOBALS['DB'] = $make();
    $check('no ids', ['results' => [], 'notes' => [], 'truncated' => false], DataQualityReader::evaluate([]));
    $check('junk ids dropped', [], DataQualityReader::evaluate([0, -3, 'x'])['results']);
    $big = DataQualityReader::evaluate(range(1, DataQualityReader::MAX_IDS + 20));
    $check('over the cap: truncated flag', true, $big['truncated']);
    $check('unknown appliance ids are dropped, not invented', [27, 28], array_keys($big['results']));

    echo $failed === 0 ? "OK  $count assertions passed\n" : "FAILED  $failed of $count assertions\n";
    exit($failed === 0 ? 0 : 1);
}
