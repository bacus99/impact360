<?php

/**
 * Offline test of the applicability rules (GLPI agent: computers only; Armis: not computers) and the deleted/template exclusion in
 * src/CoverageMatrix.php, against an in-memory fake of $DB.
 *
 *   C:\php\php.exe tests/coverage.php        (exit code 0 = all passed)
 *
 * The fake accepts equality criteria only. It does not prove the SQL; it proves the data flow.
 */

namespace {
    function __(string $s, string $d = ''): string { return $s; }
    function getEntitiesRestrictCriteria(): array { return []; }
    function getTableForItemType(string $t): string { return 'glpi_' . strtolower($t) . 's'; }
    class Computer { public static function getTable(): string { return 'glpi_computers'; } }
    class Printer  { public static function getTable(): string { return 'glpi_printers'; } }

    class FakeDB
    {
        public function __construct(public array $tables) {}
        public function tableExists(string $t): bool { return isset($this->tables[$t]); }
        public function fieldExists(string $t, string $c): bool { return isset($this->tables[$t]) && in_array($c, $this->tables[$t]['cols'], true); }
        public function request(array $p): array
        {
            $t = $p['FROM'];
            if (!isset($this->tables[$t])) { throw new \RuntimeException("no table $t"); }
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
    require __DIR__ . '/../src/CoverageMatrix.php';

    $failed = 0;
    $count  = 0;
    $check  = function (string $name, $expected, $actual) use (&$failed, &$count): void {
        $count++;
        if ($expected !== $actual) {
            $failed++;
            echo "FAIL  $name\n      expected: " . var_export($expected, true) . "\n      actual:   " . var_export($actual, true) . "\n";
        }
    };

    $recent = date('Y-m-d H:i:s', strtotime('-1 day'));
    $old    = date('Y-m-d H:i:s', strtotime('-90 days'));
    $acols  = ['id', 'name', 'entities_id', 'is_deleted', 'is_template'];
    $GLOBALS['DB'] = new \FakeDB([
        'glpi_computers' => ['cols' => $acols, 'rows' => [
            ['id' => 1, 'name' => 'pc-agent',   'entities_id' => 0, 'is_deleted' => 0, 'is_template' => 0],   // fresh agent
            ['id' => 2, 'name' => 'pc-noagent', 'entities_id' => 0, 'is_deleted' => 0, 'is_template' => 0],   // no agent row
            ['id' => 3, 'name' => 'pc-stale',   'entities_id' => 0, 'is_deleted' => 0, 'is_template' => 0],   // silent agent
            ['id' => 4, 'name' => 'pc-deleted', 'entities_id' => 0, 'is_deleted' => 1, 'is_template' => 0],   // must be excluded
            ['id' => 5, 'name' => 'pc-template', 'entities_id' => 0, 'is_deleted' => 0, 'is_template' => 1],  // must be excluded
        ]],
        'glpi_printers' => ['cols' => $acols, 'rows' => [
            ['id' => 10, 'name' => 'prn',          'entities_id' => 0, 'is_deleted' => 0, 'is_template' => 0],
            ['id' => 11, 'name' => 'prn-deleted',  'entities_id' => 0, 'is_deleted' => 1, 'is_template' => 0],   // must be excluded
            ['id' => 12, 'name' => 'prn-w-agent',  'entities_id' => 0, 'is_deleted' => 0, 'is_template' => 0],   // odd: has an agent row
        ]],
        'glpi_agents' => ['cols' => ['id', 'itemtype', 'items_id', 'last_contact'], 'rows' => [
            ['id' => 1, 'itemtype' => 'Computer', 'items_id' => 1, 'last_contact' => $recent],
            ['id' => 2, 'itemtype' => 'Computer', 'items_id' => 3, 'last_contact' => $old],
            ['id' => 3, 'itemtype' => 'Computer', 'items_id' => 4, 'last_contact' => $recent],   // agent of a deleted computer
            ['id' => 4, 'itemtype' => 'Printer',  'items_id' => 12, 'last_contact' => $recent],
        ]],
        'glpi_plugin_armissync_assets' => ['cols' => ['id', 'itemtype', 'items_id', 'armis_device_id', 'last_seen'], 'rows' => [
            ['id' => 1, 'itemtype' => 'Printer',  'items_id' => 10, 'armis_device_id' => 77, 'last_seen' => $recent],
            ['id' => 2, 'itemtype' => 'Printer',  'items_id' => 11, 'armis_device_id' => 78, 'last_seen' => $recent],
            ['id' => 3, 'itemtype' => 'Computer', 'items_id' => 2,  'armis_device_id' => 79, 'last_seen' => $recent],   // Armis really matched a computer
            ['id' => 4, 'itemtype' => 'Computer', 'items_id' => 3,  'armis_device_id' => 0,  'last_seen' => null],      // "not found" placeholder
            ['id' => 5, 'itemtype' => 'Printer',  'items_id' => 12, 'armis_device_id' => 0,  'last_seen' => null],      // placeholder on a printer: a real gap
        ]],
    ]);

    $sources = [
        'armis' => CoverageMatrix::SOURCES['armis'],
        'agent' => CoverageMatrix::SOURCES['agent'],
    ];
    $keys = array_keys($sources);
    $data = CoverageMatrix::build($sources, ['Computer', 'Printer']);
    $by   = [];
    foreach ($data['rows'] as $r) { $by[$r['name']] = $r; }

    // ── deleted / template assets never enter the matrix ──
    $names = array_keys($by);
    sort($names);
    $check('only the live assets are returned', ['pc-agent', 'pc-noagent', 'pc-stale', 'prn', 'prn-w-agent'], $names);
    $check('deleted computer excluded', false, isset($by['pc-deleted']));
    $check('template computer excluded', false, isset($by['pc-template']));
    $check('deleted printer excluded (even though Armis has it)', false, isset($by['prn-deleted']));
    $check('exactly 5 live assets', 5, count($data['rows']));

    // ── agent column: only computers can have an agent ──
    $check('computer with a fresh agent: seen', 'S', $by['pc-agent']['s']['agent']);
    $check('computer with no agent row: "no agent" (a real gap)', 'A', $by['pc-noagent']['s']['agent']);
    $check('computer with a silent agent: stale', 'T', $by['pc-stale']['s']['agent']);
    $check('printer: agent not applicable', 'N', $by['prn']['s']['agent']);
    $check('printer that nevertheless has an agent row: shown as seen', 'S', $by['prn-w-agent']['s']['agent']);

    // ── Armis column: it does not scan computers ──
    $check('computer without an Armis row: not applicable', 'N', $by['pc-agent']['s']['armis']);
    $check('computer with an Armis "not found" placeholder: still not applicable (no gap)', 'N', $by['pc-stale']['s']['armis']);
    $check('computer Armis really matched: shown as seen', 'S', $by['pc-noagent']['s']['armis']);
    $check('printer seen by Armis', 'S', $by['prn']['s']['armis']);
    $check('printer with only an Armis placeholder: not found (a gap)', 'A', $by['prn-w-agent']['s']['armis']);
    $check('applies(): agent', [true, false], [CoverageMatrix::applies($sources['agent'], 'Computer'), CoverageMatrix::applies($sources['agent'], 'Printer')]);
    $check('applies(): armis', [false, true], [CoverageMatrix::applies($sources['armis'], 'Computer'), CoverageMatrix::applies($sources['armis'], 'Printer')]);
    $check('applies(): unrestricted source', true, CoverageMatrix::applies(CoverageMatrix::SOURCES['nexpose'], 'Printer'));

    // ── bits / views ──
    $b = fn(string $n): string => CoverageMatrix::bits($by[$n], $keys);
    $check('bits computer seen by Armis only', '10', $b('pc-noagent'));
    $check('bits printer seen by Armis', '1-', $b('prn'));
    $check('bits computer: armis n/a, agent seen', '-1', $b('pc-agent'));
    $check('bits computer: armis n/a, agent stale', '-0', $b('pc-stale'));
    $check('bits printer: armis placeholder, agent row', '01', $b('prn-w-agent'));
    $check('bits printer, nothing', '0-', CoverageMatrix::bits(['s' => ['armis' => 'A', 'agent' => 'N']], $keys));
    $m = fn(string $bits, string $view, string $src = '', string $p = ''): bool => CoverageMatrix::matches($bits, $keys, $view, $src, $p);
    $check('missing agent: computer without agent', true, $m($b('pc-noagent'), 'missing', 'agent'));
    $check('missing agent: stale agent counts', true, $m($b('pc-stale'), 'missing', 'agent'));
    $check('missing agent: printer is NOT a gap', false, $m($b('prn'), 'missing', 'agent'));
    $check('missing agent: covered computer is not', false, $m($b('pc-agent'), 'missing', 'agent'));
    $check('missing armis: seen printer is not', false, $m($b('prn'), 'missing', 'armis'));
    $check('missing armis: printer with a placeholder is a gap', true, $m($b('prn-w-agent'), 'missing', 'armis'));
    $check('missing armis: computers are never a gap (n/a)', false, $m($b('pc-agent'), 'missing', 'armis') || $m($b('pc-stale'), 'missing', 'armis'));
    $check('full: computer, armis n/a + agent seen', true, $m('-1', 'full'));
    $check('armis_only: a computer (armis n/a) is not', false, $m('-1', 'armis_only') || $m('-0', 'armis_only'));
    $check('armis_only: a computer Armis really saw, nothing else', true, $m($b('pc-noagent'), 'armis_only'));
    $check('full: printer seen by every source that can apply', true, $m('1-', 'full'));
    $check('full: computer missing the agent is not full', false, $m('10', 'full'));
    $check('full: nothing seen and nothing applicable is not full', false, $m('--', 'full'));
    $check('none: printer seen by nobody', true, $m('0-', 'none'));
    $check('armis_only: computer', true, $m('10', 'armis_only'));
    $check('armis_only: printer keeps its membership (agent n/a is no gap)', true, $m('1-', 'armis_only'));
    $check('armis_only: armis + agent is not', false, $m('11', 'armis_only'));
    $check('pattern with n/a bit', true, $m('1-', 'pattern', '', '1-'));

    // ── request validation accepts the n/a bit ──
    $f = fn(string $p): string => CoverageMatrix::filters(['view' => 'pattern', 'p' => $p], $keys, [])['p'];
    $check('filters: pattern 1- accepted', '1-', $f('1-'));
    $check('filters: pattern with junk rejected', '', $f('1x'));
    $check('filters: wrong length rejected', '', $f('1-0'));

    // ── labels ──
    $check('label: n/a for the agent', 'Not applicable (only computers run a GLPI agent)', CoverageMatrix::stateLabel('N', $sources['agent']));
    $check('label: no agent stays for computers', 'No agent', CoverageMatrix::stateLabel('A', $sources['agent']));
    $check('label: n/a for armis', 'Not applicable (Armis does not scan computers)', CoverageMatrix::stateLabel('N', $sources['armis']));
    $check('label: n/a for an unrestricted source', 'Not applicable', CoverageMatrix::stateLabel('N', CoverageMatrix::SOURCES['nexpose']));

    // ── patterns ──
    $pc = CoverageMatrix::patternCounts($data['rows'], $keys);
    $pairs = [];
    foreach ($pc as $bits => $n) { $pairs[] = (string) $bits . '=' . $n; }   // (PHP turns the key '10' into int 10)
    sort($pairs);
    $check('pattern counts separate printers (1-) from computers (10)', ['-0=1', '-1=1', '01=1', '1-=1', '10=1'], $pairs);

    // ── without the agent source nothing changes ──
    $d2 = CoverageMatrix::build(['armis' => $sources['armis']], ['Computer', 'Printer']);
    $check('armis-only sources: 5 assets, 1-char bits', 5, count($d2['rows']));
    $check('armis-only sources: computers n/a, printers 0/1', true, array_reduce($d2['rows'], fn($ok, $r) => $ok && ($r['t'] === 'Computer' ? CoverageMatrix::bits($r, ['armis']) !== '0' : preg_match('/^[01]$/', CoverageMatrix::bits($r, ['armis'])) === 1), true));

    echo $failed === 0 ? "OK  $count assertions passed\n" : "FAILED  $failed of $count\n";
    exit($failed === 0 ? 0 : 1);
}
