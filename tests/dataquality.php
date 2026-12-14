<?php

/**
 * Offline tests for src/DataQuality.php (pure logic, no GLPI, no database).
 *
 *   C:\php\php.exe tests/dataquality.php        (exit code 0 = all passed)
 *
 * Plain assertions on purpose: the plugin has no test framework and the engine
 * needs none.
 */

require __DIR__ . '/../src/DataQuality.php';

use GlpiPlugin\Impact360\DataQuality as DQ;

$failed = 0;
$count  = 0;

function check(string $name, mixed $expected, mixed $actual): void
{
    global $failed, $count;
    $count++;
    if ($expected !== $actual) {
        $failed++;
        echo "FAIL  $name\n      expected: " . var_export($expected, true) . "\n      actual:   " . var_export($actual, true) . "\n";
    }
}

$now = new DateTimeImmutable('2026-12-13');

// ── Parsers ──────────────────────────────────────────────────────────────────
check('tier "Tier 2"', 2, DQ::parseTier('Tier 2'));
check('tier with targets', 2, DQ::parseTier('Tier 2 - RTO 12Hr, RPO 24Hr'));
check('tier "T3"', 3, DQ::parseTier('T3'));
check('tier "1"', 1, DQ::parseTier('1'));
check('tier "Tier-4"', 4, DQ::parseTier('Tier-4'));
check('tier empty', null, DQ::parseTier(''));
check('tier null', null, DQ::parseTier(null));
check('tier out of range', null, DQ::parseTier('Tier 9'));
check('tier plural (production wording)', 2, DQ::parseTier('Tiers 2'));
check('tier plural 1', 1, DQ::parseTier('Tiers 1'));
check('tier 5 exists', 5, DQ::parseTier('Tiers 5'));
check('tier 6 does not', null, DQ::parseTier('Tiers 6'));
check('tier 0', 0, DQ::parseTier('Tier 0'));
check('tier 0 sub-type (html entity kept)', 0, DQ::parseTier('Tier 0 - Backup &#38; Storage'));
check('bare 0 is an unset id, not tier 0', null, DQ::parseTier('0'));
check('deprecated service is no tier', null, DQ::parseTier('Deprecated Service in process of decommissioning'));
// The exact production labels (glpi_plugin_fields_criticalitytierfielddropdowns).
foreach ([
    ['Tier 1 - Mission Critical (RTO 4Hr, RPO 15 Min)', 1, 4.0, 0.25],
    ['Tier 2 - Business Critical (RTO 12Hr, RPO 24Hr)', 2, 12.0, 24.0],
    ['Tier 3 - Important (RTO 24HR, RPO 24Hr)', 3, 24.0, 24.0],
    ['Tier 4 - Deferrable (RTO 72Hr, RPO 48Hr)', 4, 72.0, 48.0],
] as [$label, $tier, $rtoH, $rpoH]) {
    check("prod label tier: $label", $tier, DQ::parseTier($label));
    check("prod label targets: $label", ['rto' => $rtoH, 'rpo' => $rpoH], DQ::tierTargets($label));
}
check('tier 0 label has no targets', null, DQ::tierTargets('Tier 0 - Shared Services'));
foreach (['4h' => 4.0, '24h' => 24.0, '1h' => 1.0, '48h' => 48.0, '2h' => 2.0, '12h' => 12.0] as $opt => $h) {
    check("prod RTO option $opt", $h, DQ::parseHours($opt));
}
check('tier prose', null, DQ::parseTier('Critical'));

check('hours 12Hr', 12.0, DQ::parseHours('12Hr'));
check('hours bare', 24.0, DQ::parseHours('24'));
check('hours words', 4.0, DQ::parseHours('4 hours'));
check('hours minutes', 0.5, DQ::parseHours('30 min'));
check('hours days', 48.0, DQ::parseHours('2 days'));
check('hours french', 24.0, DQ::parseHours('1 jour'));
check('hours decimal comma', 1.5, DQ::parseHours('1,5h'));
check('hours garbage', null, DQ::parseHours('12hx'));
check('hours none', null, DQ::parseHours('soon'));
check('hours empty', null, DQ::parseHours(''));

check('targets', ['rto' => 12.0, 'rpo' => 24.0], DQ::tierTargets('Tier 2 - RTO 12Hr, RPO 24Hr'));
check('targets colon', ['rto' => 4.0, 'rpo' => 1.0], DQ::tierTargets('RTO: 4h; RPO: 60 min'));
check('targets absent', null, DQ::tierTargets('Tier 2'));
check('targets half', null, DQ::tierTargets('RTO 4h'));

foreach (['lidsoradev05', 'scorklx7trm01', 'lmagoradev005', 'app-dev-01', 'LVSLORADEV05.corp.local', 'xqa1', 'host_tst'] as $n) {
    check("nonprod: $n", true, DQ::isNonProdName($n));
}
foreach (['lprdsql01', 'devops-gw', 'advent01', 'N/A', '', 'scorklx7prd01'] as $n) {
    check("prod-ish: $n", false, DQ::isNonProdName($n));
}
foreach (['', 'N/A', ' n/a ', 'TBD', '-'] as $n) {
    check("placeholder: '$n'", true, DQ::isPlaceholderName($n));
}
check('placeholder real name', false, DQ::isPlaceholderName('scorklx7prd01'));

check('level green', 'green', DQ::levelFor(95, false));
check('level orange edge', 'orange', DQ::levelFor(70, false));
check('level red below', 'red', DQ::levelFor(69, false));
check('level blocker', 'red', DQ::levelFor(100, true));

// ── A fully healthy Tier 1 record ────────────────────────────────────────────
$good = [
    'values' => [
        'owner' => 12, 'tier' => 'Tier 1 - RTO 4Hr, RPO 1Hr', 'group' => 3, 'type' => 7, 'manufacturer' => 2,
        'version' => '14.2', 'editor' => 5, 'users' => 250, 'rto' => '4Hr', 'rpo' => '1Hr',
        'dr_url' => 'https://wiki.example.com/dr/app',
        'bt_status' => 'Success', 'bt_date' => '2026-09-01', 'bt_by' => 'jdoe',
        'dr_flag' => true, 'dr_last' => '2026-08-15', 'dr_next' => '2027-02-15', 'dr_solution' => 'Warm standby',
    ],
    'env_prod' => true,
    'members'  => [['name' => 'lprdsql01', 'relations' => 2], ['name' => 'lprdweb01', 'relations' => 1]],
];
$r = DQ::evaluate($good, $now);
check('good: score', 100, $r['score']);
check('good: level', 'green', $r['level']);
check('good: no failures', [], $r['fail']);
check('good: tier', 1, $r['tier']);
check('good: F01 is n/a', 'na', $r['rules']['F01']['status']);

// ── Longview (ID 27), the design note's evidence ─────────────────────────────
// Tier 2, env PRD, owner set; empty: RTO, RPO, DR URL, type, group, editor, version, users, manufacturer.
// Black test = Success but no date. 14 members: 3 named N/A, 5 non-prod hosts, no relations.
// Is Disaster Recovery is not stated in the note, so it is left "no".
$members = [];
foreach (['lidsoradev05', 'scorklx7dev01', 'lvsloradev05', 'lmagoradev005', 'scorklx7trm01', 'lprdora01', 'lprdweb01', 'lprdweb02', 'lprdapp01'] as $n) {
    $members[] = ['name' => $n, 'relations' => 0];
}
foreach (['N/A', 'N/A', 'N/A'] as $n) {
    $members[] = ['name' => $n, 'relations' => 0];
}
$members[] = ['name' => 'lprdbat01', 'relations' => 0];
$members[] = ['name' => 'lprdfs01', 'relations' => 0];

$longview = [
    'values' => [
        'owner' => 44, 'tier' => 'Tier 2 - RTO 12Hr, RPO 24Hr', 'group' => 0, 'type' => 0, 'manufacturer' => 0,
        'version' => '', 'editor' => 0, 'users' => 0, 'rto' => '', 'rpo' => '', 'dr_url' => '',
        'bt_status' => 'Success', 'bt_date' => null, 'bt_by' => '',
        'dr_flag' => false, 'dr_last' => null, 'dr_next' => null, 'dr_solution' => 0,
    ],
    'env_prod' => true,
    'members'  => $members,
];
$r = DQ::evaluate($longview, $now);
// passing: C01 (5) + C02 (4) = 9 ; failing: C03 3 C04 2 C05 1 C06 2 C07 1 C08 1 C09 3 C10 3 C11 2
// H01 3 H02 3 H04 3 H05 2 H06 1 = 30 ; H03 is n/a. 9 / 39 = 23 %.
check('longview: score', 23, $r['score']);
check('longview: level', 'red', $r['level']);
check('longview: not a blocker case', false, $r['blocker']);
check('longview: H03 n/a', 'na', $r['rules']['H03']['status']);
check('longview: H04 fails', 'fail', $r['rules']['H04']['status']);
check('longview: H05 counts 3 of 14', '3 of 14 member(s) have no real name', $r['rules']['H05']['reason']);
check('longview: H01 explains', 'RTO empty (tier says 12h); RPO empty (tier says 24h)', $r['rules']['H01']['reason']);
check('longview: H02', 'Success recorded but missing: tested date, tested by', $r['rules']['H02']['reason']);

// ── Behaviours worth pinning ─────────────────────────────────────────────────
// No owner: blocker, red even with everything else perfect.
$noOwner = $good;
$noOwner['values']['owner'] = 0;
$r = DQ::evaluate($noOwner, $now);
check('blocker: level red', 'red', $r['level']);
check('blocker: flag', true, $r['blocker']);
check('blocker: score still high', true, $r['score'] > 70);

// A field that cannot be read is skipped, never a failure.
$noRto = $good;
unset($noRto['values']['rto']);
$r = DQ::evaluate($noRto, $now);
check('unreadable RTO: C09 skipped', 'skipped', $r['rules']['C09']['status']);
check('unreadable RTO: H01 skipped', 'skipped', $r['rules']['H01']['status']);
check('unreadable RTO: still 100', 100, $r['score']);

// Nothing readable at all => not scored.
$r = DQ::evaluate(['values' => [], 'env_prod' => null, 'members' => null], $now);
check('empty snapshot: score null', null, $r['score']);
check('empty snapshot: level null', null, $r['level']);

// Tier scoping: Tier 3 drops the tier 1-2 rules.
$t3 = $good;
$t3['values']['tier'] = 'Tier 3';
$t3['values']['rto'] = '';
$r = DQ::evaluate($t3, $now);
check('tier 3: C09 n/a', 'na', $r['rules']['C09']['status']);
check('tier 3: H01 n/a (label gives no targets)', 'na', $r['rules']['H01']['status']);
check('tier 3: C03 still applies', 'pass', $r['rules']['C03']['status']);

// Unknown tier keeps the strict rules.
$noTier = $good;
$noTier['values']['tier'] = '';
$noTier['values']['rto'] = '';
$r = DQ::evaluate($noTier, $now);
check('no tier: C02 fails', 'fail', $r['rules']['C02']['status']);
check('no tier: tier is null', null, $r['tier']);
check('no tier: C09 still applies', 'fail', $r['rules']['C09']['status']);

// RTO that disagrees with the tier.
$bad = $good;
$bad['values']['rto'] = '12Hr';
$r = DQ::evaluate($bad, $now);
check('H01 too slow', 'RTO 12h is longer than the tier allows (4h)', $r['rules']['H01']['reason']);
$fast = $good;
$fast['values']['rto'] = '1Hr';
check('H01 faster than the tier is fine', 'pass', DQ::evaluate($fast, $now)['rules']['H01']['status']);

// DR: stale, unplanned.
$dr = $good;
$dr['values']['dr_last'] = '2025-10-01';
$dr['values']['dr_next'] = '2026-01-01';
$r = DQ::evaluate($dr, $now);
check('H03 stale and unplanned', 'last DR test older than 12 months; next DR test is not in the future', $r['rules']['H03']['reason']);

// Non-production environment: non-prod members are fine.
$stage = $good;
$stage['env_prod'] = false;
$stage['members'][] = ['name' => 'lstgdev01', 'relations' => 1];
$r = DQ::evaluate($stage, $now);
check('H04 n/a outside production', 'na', $r['rules']['H04']['status']);

// Unknown environment: cannot judge H04.
$unk = $good;
$unk['env_prod'] = null;
check('H04 skipped when env unknown', 'skipped', DQ::evaluate($unk, $now)['rules']['H04']['status']);

// Invalid DR URL is reported as such.
$url = $good;
$url['values']['dr_url'] = 'ftp://x/y';
check('C11 invalid url', 'Not a valid http(s) URL: ftp://x/y', DQ::evaluate($url, $now)['rules']['C11']['reason']);

// Member relations unknown (null) => H06 skipped.
$rel = $good;
$rel['members'] = [['name' => 'lprdsql01', 'relations' => null]];
check('H06 skipped when relations unknown', 'skipped', DQ::evaluate($rel, $now)['rules']['H06']['status']);

// Black Test Status as stored in production: every "Success..." counts, nothing else does.
foreach ([
    'Success' => 'fail', 'Success - Plant Access Required For Full Functionality' => 'fail',
    'Success - Hardware Required For Full Functionality' => 'fail',
    'Retest Required' => 'na', 'Cannot Test Awaiting Disks' => 'na', 'Scheduled For Test' => 'na',
    'Removed from Black - Work around exists' => 'na', 'Successor plan' => 'na', '' => 'na',
] as $status => $want) {
    $b = $good;
    $b['values']['bt_status'] = $status;
    $b['values']['bt_date'] = null;     // a recorded success without a date is the defect H02 exists for
    check("H02 status '$status'", $want, DQ::evaluate($b, $now)['rules']['H02']['status']);
}
// The RPO options of production all read as hours.
foreach (['24h' => 24.0, '15 Min' => 0.25, '48h' => 48.0, '12Hr' => 12.0, '30 Min' => 0.5, '2 h' => 2.0] as $opt => $h) {
    check("prod RPO option $opt", $h, DQ::parseHours($opt));
}

// DR declared, but the solution type is the "none" option.
$nd = $good;
$nd['values']['dr_solution'] = 'No Redundancy Planned or Required';
check('H03 DR=Yes with "No Redundancy" fails', 'fail', DQ::evaluate($nd, $now)['rules']['H03']['status']);
$nd['values']['dr_solution'] = 'VSAN Failover';
check('H03 DR=Yes with a real solution passes', 'pass', DQ::evaluate($nd, $now)['rules']['H03']['status']);

// Strict dates: an impossible date is "missing", not accepted.
$d = $good;
$d['values']['bt_date'] = '2026-02-31';
check('H02 impossible date', 'fail', DQ::evaluate($d, $now)['rules']['H02']['status']);

// ── Regressions from the adversarial review (each was a confirmed defect) ────
// parseHours never guesses an unknown unit.
foreach (['1 week', '2 weeks', '3 months', '1 business day', '90 s', '24x7', '12h30', '5 hourly'] as $t) {
    check("hours rejects '$t'", null, DQ::parseHours($t));
}
check('hours 2 hours', 2.0, DQ::parseHours('2 hours'));

// An unset id / zero is EMPTY for every rule, as int or as string; a label text is SET.
$z = $good;
$z['values']['tier'] = 0;
$z['values']['version'] = 0;
$z['values']['rto'] = 0;
$r = DQ::evaluate($z, $now);
check('zero tier is empty', 'fail', $r['rules']['C02']['status']);
check('zero version is empty', 'fail', $r['rules']['C06']['status']);
check('zero rto is empty', 'fail', $r['rules']['C09']['status']);
$lab = $good;
$lab['values']['owner'] = 'Jane Doe';
$lab['values']['group'] = 'IT Ops';
$lab['values']['type'] = 'Oracle';
$r = DQ::evaluate($lab, $now);
check('label owner is set', 'pass', $r['rules']['C01']['status']);
check('label group is set', 'pass', $r['rules']['C03']['status']);
check('label type is set', 'pass', $r['rules']['C04']['status']);
$s0 = $good;
$s0['values']['bt_by'] = '0';
check("bt_by '0' is empty", 'fail', DQ::evaluate($s0, $now)['rules']['H02']['status']);
$s0 = $good;
$s0['values']['dr_solution'] = '0';
check("dr_solution '0' is empty", 'fail', DQ::evaluate($s0, $now)['rules']['H03']['status']);

// A partly unreadable rule never passes: wrong-on-what-is-readable fails, otherwise skipped.
$p = $good;
unset($p['values']['bt_by']);
check('H02 bt_by unreadable => skipped', 'skipped', DQ::evaluate($p, $now)['rules']['H02']['status']);
$p['values']['bt_date'] = null;
check('H02 bt_by unreadable but date missing => fail', 'fail', DQ::evaluate($p, $now)['rules']['H02']['status']);
$p = $good;
unset($p['values']['dr_last'], $p['values']['dr_next']);
check('H03 dates unreadable => skipped', 'skipped', DQ::evaluate($p, $now)['rules']['H03']['status']);
$p['values']['dr_solution'] = '';
check('H03 dates unreadable but solution empty => fail', 'fail', DQ::evaluate($p, $now)['rules']['H03']['status']);

// An unreadable tier skips the tier-scoped rules instead of judging them.
$p = $good;
unset($p['values']['tier']);
$p['values']['rto'] = '';
$r = DQ::evaluate($p, $now);
foreach (['C07', 'C08', 'C09', 'C10', 'C11', 'C02', 'H01'] as $id) {
    check("tier unreadable: $id skipped", 'skipped', $r['rules'][$id]['status']);
}

// H01: on a relaxed tier an EMPTY rto/rpo is not penalised twice, a contradicting one still is.
$t3 = $good;
$t3['values']['tier'] = 'Tier 3 - RTO 72Hr, RPO 72Hr';
$t3['values']['rto'] = '';
$t3['values']['rpo'] = '';
check('H01 tier 3 empty => n/a', 'na', DQ::evaluate($t3, $now)['rules']['H01']['status']);
$t3['values']['rto'] = '96Hr';
check('H01 tier 3 rto slower than the tier => fail', 'fail', DQ::evaluate($t3, $now)['rules']['H01']['status']);

// The level follows the displayed score: 26/29 = 89.66 % shows 89 and is orange.
$edge = $good;
$edge['values']['tier'] = 'Tier 3';
$edge['values']['group'] = 0;
$r = DQ::evaluate($edge, $now);
check('edge: score floors', 89, $r['score']);
check('edge: orange not green', 'orange', $r['level']);

// Tier 0 is strict: its RTO is required like tiers 1-2.
$t0 = $good;
$t0['values']['tier'] = 'Tier 0 - Shared Services';
$t0['values']['rto'] = '';
check('tier 0: C09 applies', 'fail', DQ::evaluate($t0, $now)['rules']['C09']['status']);
check('tier 0: tier parsed', 0, DQ::evaluate($t0, $now)['tier']);

// Date edges: time of day on $now and the leap-day month overflow do not move the 12-month limit.
$dd = $good;
$dd['values']['dr_last'] = '2025-12-13';
check('12 months exactly, midnight', 'pass', DQ::evaluate($dd, new DateTimeImmutable('2026-12-13 00:00:00'))['rules']['H03']['status']);
check('12 months exactly, 3 pm', 'pass', DQ::evaluate($dd, new DateTimeImmutable('2026-12-13 15:00:00'))['rules']['H03']['status']);
check('one day over 12 months', 'fail', DQ::evaluate(array_replace_recursive($dd, ['values' => ['dr_last' => '2025-12-12']]), $now)['rules']['H03']['status']);
$leap = $good;
$leap['values']['dr_last'] = '2027-02-28';
$leap['values']['dr_next'] = '2029-01-01';
check('leap day -12 months', 'pass', DQ::evaluate($leap, new DateTimeImmutable('2028-02-29'))['rules']['H03']['status']);

// DR URLs people really store.
foreach ([
    'https://x.sharepoint.com/sites/TI/Documents partagés/Plan DR.docx' => 'pass',
    'https://exemple.ca/été.pdf'   => 'pass',
    'https://my_host.corp/x'       => 'pass',
    'http://intranet/x'            => 'pass',
    'ftp://x/y'                    => 'fail',
    'https://'                     => 'fail',
    'not a url'                    => 'fail',
] as $u => $want) {
    $c = $good;
    $c['values']['dr_url'] = $u;
    check("C11 url '$u'", $want, DQ::evaluate($c, $now)['rules']['C11']['status']);
}

echo $failed === 0 ? "OK  $count assertions passed\n" : "FAILED  $failed of $count assertions\n";
exit($failed === 0 ? 0 : 1);
