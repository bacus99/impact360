<?php

/**
 * UX Customizer - Application Health board ("wall of apps")
 *
 * Every Appliance (business service) rendered as a health tile, worst-first.
 * The SquaredUp landing screen — but grounded in GLPI's CMDB + observed
 * dependencies (roll-up Phase 4).
 *
 * An appliance selector (the same dropdown the webapplications dashboard uses)
 * sits at the top. Selecting an application — or clicking its tile — opens it:
 *   - when the webapplications plugin is active → its dashboard, focused on that
 *     appliance (dashboard.php?appliances_id=…);
 *   - otherwise → the Appliance form's Impact Map tab.
 *
 * Read-only. Entity-scoped (ImpactMap::portfolio) + Appliance READ gate, so a
 * technician sees only the services + health in their entities.
 *
 * @license   GPL-3.0-or-later
 */

use GlpiPlugin\Impact360\Config;
use GlpiPlugin\Impact360\DataQualityReader;
use GlpiPlugin\Impact360\ImpactMap;

// No include of GLPI's inc/includes.php: the kernel has already booted before a plugin script runs (GLPI 11 and 12); the relative path fails when the plugin lives in a marketplace directory outside the GLPI root.

global $CFG_GLPI;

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

Html::header(
    __('Application Health', 'impact360'),
    $_SERVER['PHP_SELF'],
    'plugins',
    'impact360'
);

$root     = $CFG_GLPI['root_doc'] ?? '';
$waActive = Plugin::isPluginActive('webapplications');

/**
 * Where clicking an appliance goes:
 *   - webapplications active → its dashboard, focused on that appliance;
 *   - otherwise → the Appliance form's Impact Map tab.
 */
$applianceUrl = static function (int $id) use ($root, $waActive): string {
    if ($waActive) {
        return $root . '/plugins/webapplications/front/dashboard.php?appliances_id=' . $id;
    }
    return $root . '/front/Appliance.form.php?id=' . $id
        . '&forcetab=' . rawurlencode('GlpiPlugin\\Impact360\\ImpactMapTab$1');
};

$apps = ImpactMap::portfolio();

// Data quality ("can the record be trusted?") is a second, separate signal next to the health colour:
// each row gains q (score), ql (green|orange|red|null), qn (failing rules), qt (tooltip). A failure
// here must never take the board down, so it is optional: no $quality = no badge, nothing else changes.
$quality = null;
if ($apps !== []) {
    try {
        $quality = DataQualityReader::evaluate(array_map(static fn(array $a): int => (int) $a['id'], $apps));
        $tiles   = DataQualityReader::tiles($quality['results']);
        foreach ($apps as &$app) {
            if (isset($tiles[(int) $app['id']])) {
                $app += $tiles[(int) $app['id']];
            }
        }
        unset($app);
    } catch (\Throwable $e) {
        error_log('[Impact360] data quality could not be computed: ' . $e->getMessage());
        $quality = null;
    }
}

echo '<link rel="stylesheet" type="text/css" href="' . $root
    . '/plugins/impact360/public/css/portfolio.css?v=' . PLUGIN_IMPACT360_VERSION . '">';

echo '<div class="container-fluid mt-3 uxc-pf">';

// ── Heading ─────────────────────────────────────────────────────────────────
echo '<div class="d-flex align-items-center mb-1">';
echo '<i class="ti ti-heartbeat me-2" style="font-size:1.6rem"></i>';
echo '<h2 class="m-0">' . __('Application Health', 'impact360') . '</h2>';
echo '<span class="uxc-pf-muted ms-3" id="uxc-pf-count">'
    . sprintf(_n('%d application', '%d applications', count($apps), 'impact360'), count($apps))
    . '</span>';
if ($quality !== null) {
    echo '<a class="btn btn-outline-secondary btn-sm ms-auto" href="' . $root
        . '/plugins/impact360/front/quality_export.php" title="'
        . htmlspecialchars(__('One row per failed or unreadable data-quality rule, worst appliance first.', 'impact360'), ENT_QUOTES, 'UTF-8') . '">'
        . '<i class="ti ti-file-spreadsheet me-1"></i>' . __('Export data quality', 'impact360') . '</a>';
}
echo '</div>';

// Severity breakdown (counts + share), filled by portfolio.js from the same data.
echo '<div class="uxc-pf-breakdown mb-3" id="uxc-pf-breakdown"></div>';

// What the quality score could not read (a missing plugin / column / table), so a partial score is never mistaken for a full one.
if ($quality !== null && ($quality['notes'] !== [] || $quality['truncated'])) {
    echo '<div class="alert alert-warning py-2 small"><strong>' . __('Data quality is partial:', 'impact360') . '</strong><ul class="mb-0">';
    foreach ($quality['notes'] as $note) {
        echo '<li>' . htmlspecialchars($note, ENT_QUOTES, 'UTF-8') . '</li>';
    }
    if ($quality['truncated']) {
        echo '<li>' . htmlspecialchars(sprintf(
            __('Only the first %d applications were scored.', 'impact360'),
            DataQualityReader::MAX_IDS
        ), ENT_QUOTES, 'UTF-8') . '</li>';
    }
    echo '</ul></div>';
}

// ── Appliance selector (mirrors the webapplications dashboard dropdown) ───────
// Selecting an application opens it (dashboard when webapplications is active,
// else the Appliance Impact Map tab) — same destination as clicking its tile.
echo '<div class="mb-3" style="max-width:32rem">';
echo '<label class="form-label small mb-1">' . __('Select an application', 'impact360') . '</label>';
$rand = Appliance::dropdown([
    'name'  => 'applianceDropdown',
    'value' => 0,
    'width' => '100%',
]);
// Build the destination URL client-side (the base + suffix depend on whether
// webapplications is active — decided server-side above).
if ($waActive) {
    $jsUrl = "'" . $root . "/plugins/webapplications/front/dashboard.php?appliances_id=' + v";
} else {
    $jsUrl = "'" . $root . "/front/Appliance.form.php?id=' + v + '&forcetab="
        . rawurlencode('GlpiPlugin\\Impact360\\ImpactMapTab$1') . "'";
}
echo Html::scriptBlock(
    "$(function () {"
    . " $('#dropdown_applianceDropdown{$rand}').on('change', function () {"
    . "   var v = parseInt(this.value, 10) || 0;"
    . "   if (v > 0) { window.location = {$jsUrl}; }"
    . " });"
    . "});"
);
echo '</div>';

if ($apps === []) {
    echo '<div class="alert alert-info">'
        . __('No applications (Appliances) are visible. Group CIs into an Appliance to see its rolled-up health here.', 'impact360')
        . '</div>';
} else {
    // Data + strings handed to portfolio.js as attributes (no inline script, so
    // nothing to nonce); the JS escapes via textContent, never innerHTML.
    $sentinel = 987654321;
    $cfg = [
        'apps'    => $apps,
        'quality' => $quality !== null,
        'url'    =>str_replace((string) $sentinel, '__ID__', $applianceUrl($sentinel)),
        'i18n'   => [
            'crit'        => __('Critical', 'impact360'),
            'warn'        => __('Warning', 'impact360'),
            'ok'          => __('Healthy', 'impact360'),
            'unknown'     => __('No data', 'impact360'),
            'groupBy'     => __('Group by', 'impact360'),
            'groupOrder'  => __('Group order', 'impact360'),
            'segmentBy'   => __('Segment each group by', 'impact360'),
            'asc'         => __('Ascending', 'impact360'),
            'desc'        => __('Descending', 'impact360'),
            'env'         => __('Environment', 'impact360'),
            'type'        => __('Type', 'impact360'),
            'entity'      => __('Entity', 'impact360'),
            'none'        => __('None', 'impact360'),
            'severity'    => __('Severity', 'impact360'),
            'notSet'      => __('Not set', 'impact360'),
            'all'         => __('All applications', 'impact360'),
            'search'      => __('Search applications', 'impact360'),
            'noMatch'     => __('No application matches.', 'impact360'),
            'less'        => __('Show less', 'impact360'),
            'degradedTip' => __('Degraded = open ticket(s) on the CI and/or its agent silent for more than 2 days. Both at once = critical.', 'impact360'),
            'degraded'    => __('%1$d of %2$d components degraded', 'impact360'),
            'depOne'      => __('1 dependency at risk', 'impact360'),
            'depMany'     => __('%d dependencies at risk', 'impact360'),
            'quality'     => __('Data quality', 'impact360'),
            'qAll'        => __('All', 'impact360'),
            'green'       => __('Good', 'impact360'),
            'orange'      => __('Fair', 'impact360'),
            'red'         => __('Poor', 'impact360'),
            'qnone'       => __('Not scored', 'impact360'),
            'qTipHint'    => __('Data quality says whether the record can be trusted (complete, coherent), not whether the service is up. Click the export for the full fix list.', 'impact360'),
        ],
    ];
    echo '<div id="uxc-pf-root" data-config="'
        . htmlspecialchars(json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8')
        . '"></div>';
    echo '<script src="' . $root . '/plugins/impact360/public/js/portfolio.js?v='
        . PLUGIN_IMPACT360_VERSION . '"></script>';
}

echo '</div>';           // container

Html::footer();
