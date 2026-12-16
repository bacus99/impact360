<?php

/**
 * Impact360 - Appliance data-quality CSV export (GET)
 *
 * The fix list behind the Application Health board's quality badge: one row per
 * (appliance, rule) that FAILED or could not be READ (status "skipped": a source
 * column / table / plugin missing, so the rule was not judged). Passing and
 * not-applicable rules are not listed; an appliance with none is simply absent.
 *
 * Same appliance set, entity scoping and gate as front/portfolio.php
 * (ImpactMap::portfolio() + Appliance READ). Read-only.
 *
 * @license   GPL-3.0-or-later
 */

use GlpiPlugin\Impact360\Config;
use GlpiPlugin\Impact360\DataQualityReader;
use GlpiPlugin\Impact360\ImpactMap;

// No include of GLPI's inc/includes.php: the kernel has already booted before a plugin script runs (GLPI 11 and 12); the relative path fails when the plugin lives in a marketplace directory outside the GLPI root.

$plugin = new Plugin();
if (!$plugin->isInstalled('impact360') || !$plugin->isActivated('impact360')) {
    Html::displayNotFoundError();
}
if (!Config::isModuleEnabled('impactmap')) {
    Html::displayNotFoundError();
}

Session::checkLoginUser();
if (!Appliance::canView()) {
    Html::displayRightError();
}

$apps    = ImpactMap::portfolio();
$byId    = [];
foreach ($apps as $a) {
    $byId[(int) $a['id']] = $a;
}
try {
    $quality = DataQualityReader::evaluate(array_keys($byId));
} catch (\Throwable $e) {
    // Nothing has been sent yet: answer with a plain error instead of a half-written file.
    error_log('[Impact360] data quality export failed: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo __('The data quality could not be computed. See the GLPI logs.', 'impact360');
    exit;
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="appliance-data-quality_' . date('Ymd') . '.csv"');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // UTF-8 BOM for Excel

fputcsv($out, [
    __('Appliance', 'impact360'), __('ID', 'impact360'), __('Entity', 'impact360'), __('Environment', 'impact360'),
    __('Score', 'impact360'), __('Level', 'impact360'),
    __('Rule', 'impact360'), __('Dimension', 'impact360'), __('Severity', 'impact360'),
    __('What is checked', 'impact360'), __('Status', 'impact360'), __('Detail', 'impact360'),
]);

$status = [
    'fail'    => __('Failed', 'impact360'),
    'skipped' => __('Could not be read', 'impact360'),
];

// Level wording as on the board (Good / Fair / Poor), not the internal colour names.
$levelLabel = [
    'green'  => __('Good', 'impact360'),
    'orange' => __('Fair', 'impact360'),
    'red'    => __('Poor', 'impact360'),
];
$levelRank = ['red' => 0, 'orange' => 1, 'green' => 2];

// Worst first: Poor (a blocker forces it whatever the score) before Fair before Good, then the
// lowest score, then the name; unscored appliances last.
$ids = array_keys($quality['results']);
usort($ids, static function (int $x, int $y) use ($quality, $byId, $levelRank): int {
    $rx = $levelRank[$quality['results'][$x]['level'] ?? ''] ?? 3;
    $ry = $levelRank[$quality['results'][$y]['level'] ?? ''] ?? 3;
    $sx = $quality['results'][$x]['score'] ?? 101;
    $sy = $quality['results'][$y]['score'] ?? 101;
    return ($rx <=> $ry) ?: ($sx <=> $sy) ?: strcasecmp((string) $byId[$x]['name'], (string) $byId[$y]['name']);
});

foreach ($ids as $id) {
    $res = $quality['results'][$id];
    $app = $byId[$id];
    foreach ($res['rules'] as $ruleId => $rule) {
        if (!isset($status[$rule['status']])) {
            continue;                                   // pass / na are not part of the fix list
        }
        $line = [
            // The reader's environment comes from the core column; the board's own label is the fallback.
            $app['name'], $id, $app['entity'] ?? '', ($res['env_label'] ?? '') !== '' ? $res['env_label'] : ($app['env'] ?? ''),
            $res['score'] === null ? '' : $res['score'],
            $res['level'] === null ? '' : $levelLabel[$res['level']],
            $ruleId, $rule['dimension'], $rule['severity'],
            __($rule['label'], 'impact360'), $status[$rule['status']], $rule['reason'],
        ];

        // Neutralise spreadsheet formula injection in free-text cells (appliance / member names, details).
        // A leading tab or carriage return is neutralised too (OWASP list), not only = + - @.
        $line = array_map(static function ($v) {
            $v = (string) $v;
            return ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v;
        }, $line);

        fputcsv($out, $line, ',', '"', '');         // empty escape char: plain RFC 4180 quoting
    }
}

fclose($out);
exit;
