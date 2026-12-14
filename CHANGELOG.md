# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- **Appliance data-quality score on the Application Health board.** A second signal next to the health
  colour (never blended with it): each tile gets a 0-100 badge coloured Good (>= 90) / Fair (70-89) /
  Poor (< 70), the header counts how many applications are Poor / Fair / Good / Not scored, a
  **Data quality** filter narrows the board, and the tile tooltip lists the failing rules. A failing
  *blocker* rule (no owner) forces Poor whatever the percentage. Rules (`DataQuality`): completeness
  (owner, tier, group in charge, type, manufacturer, installed version, referent editor, number of users,
  RTO, RPO, DR documentation URL; the last five only for tiers 0-2 or an unset tier), coherence (RTO/RPO
  not longer than the tier label allows, a successful Black test has a date and a tester, DR data
  complete and under 12 months old when DR is declared, no non-production host in a production
  appliance, no unnamed member, every member has a relation). A rule whose source cannot be read is
  *skipped*, never scored as a failure, and the board says what could not be read.
- **Export data quality** button (`front/quality_export.php`): one CSV row per failed or unreadable rule,
  lowest score first (the fix list). Levels print as Good / Fair / Poor; cells starting with `= + - @` or a
  tab/CR are neutralised against spreadsheet formula injection.
- Reads the TC Services Fields container (`tcservice`), `webapplications` (version, editor, number of
  users), the core appliance, group and member tables. Read-only, entity-scoped, no schema change.
  `DataQualityReader` (GLPI adapter) + `DataQuality` (pure engine), 166 + 56 offline assertions
  (`tests/dataquality.php`, `tests/dataquality_reader.php`) and a front-end smoke test
  (`tests/portfolio_smoke.js`). **Not yet run against a live GLPI.** `tools/fields_probe*.{php,sql}` are
  temporary read-only schema probes, not part of the plugin. A DR declared with the "No Redundancy…"
  solution fails the DR check; a dropdown value that no longer exists is reported as unreadable, never
  invented; every skipped source adds a line to the board's "Data quality is partial" banner. The
  freshness rule (F01) is a placeholder until the attestation phase.

### Changed
- **Coverage Gaps: sources only count where they can apply.** Only a Computer can run a GLPI agent, and
  Armis does not scan computers, so for the other asset types (agent) / computers (Armis) the column shows
  *not applicable* (dashed icon, pattern bit `-`) instead of "No agent" / "Not found". It no longer
  inflates "Not seen by GLPI agent (computers only)" / "Not seen by Armis (computers excluded)" (percentages
  are over the applicable assets) and no longer blocks "Seen by every source"; coverage patterns split the
  two populations. A real sighting still shows (an agent row on a printer, an Armis match on a computer);
  a scanner's "not found" placeholder on a computer is not a gap. Non-computers keep their "Armis only"
  membership. Deleted and template assets stay excluded. `tests/coverage.php` (52 assertions).
- **Application Health board redesigned as a grouped status wall.** A severity
  breakdown header (Critical / Warning / Healthy / No data with counts and
  share), **Group by** (Environment / Type / Entity / None), **Group order**
  (ascending / descending, "Not set" last), **Segment each group by** severity,
  compact colour-coded tiles with a "+N" overflow for healthy/no-data runs, and
  a search box. Grouping, ordering, segmenting and search are client-side
  (`public/js/portfolio.js`, `public/css/portfolio.css`). Tiles keep the same
  open-destination and tooltip detail (degraded components, dependencies at
  risk) as the old cards. `ImpactMap::portfolio()` rows gain `env`, `type`,
  `entity` labels (batched lookups, field/table-guarded). No schema change.
  GLPI has no business-criticality field on Appliances, so grouping uses the
  axes GLPI does store.

## [1.5.0] - 2026-12-04

### Added
- **Vuln Priority: honest about what it didn't see.** The tab now says when the
  score is *partial* (a scanner source isn't installed or isn't available to
  the viewer — without naming the missing source) and how many CVEs were scored
  with neutral exploitability because they have no KEV/EPSS data yet.
- **Threat-intel freshness is judged on the last success, not the last
  attempt.** `VulnIntel` now records `kev_ok` / `epss_ok` (advanced only when
  that feed succeeded). The tab warns when a feed has never succeeded or hasn't
  for 3+ days (`VulnIntel::STALE_DAYS`); the config page shows both the last
  attempt and the last success per feed. No schema change (extra keys in the
  existing `intel_last_refresh` config JSON; older values fall back safely).
- Scoring weights and tiers are unchanged.
- **Scanner sync health on Vuln Priority and Coverage Gaps.** When nexposesync
  or defendersync report (via their `Plugin<X>Exposure::sourceHealth()`) that
  their cron sync is stale, failing, interrupted or has never completed, both
  pages show a notice naming the source and its last success, so a dead sync
  no longer looks like "nothing found" / "not found". Read-only, guarded
  (`class_exists` + `method_exists`, per-source rights, errors swallowed). A
  plugin without the accessor (armissync today) shows nothing — unknown, not
  "fine". State `unknown` (the scanner's runs table unreadable) shows nothing,
  per that plugin's contract; `interrupted` only warns when the sync is also
  stale (defendersync's `sourceHealth()` uses a 3 h stuck window against its
  own 12 h, so a long healthy pass reads as interrupted).

### Fixed
- `VulnIntel`: a 200 EPSS response without a `data` list now fails the feed
  instead of recording a success; a failed first refresh after upgrading no
  longer erases the previous last-success time (shared `lastOk()` helper).
- Vuln Priority notices no longer claim a fixed ×0.6, no longer repeat when the
  cache is empty, and say what each never-refreshed feed actually affects.

## [1.4.0] - 2026-11-04

### Added
- **"Vuln Priority" tab** on Computer, Network device, Printer and Phone: one
  de-duplicated CVE list per CI merging the **open** findings of Armis,
  Nexpose and Defender (same CVE from several scanners = one row with every
  source shown), enriched with **CISA KEV** (listed, due date, known
  ransomware use) and **EPSS** (probability + percentile), and ranked by a
  **contextual priority score** 0–100:
  `CVSS/10 × exploit × Armis risk × business criticality`, tiers P1–P4.
  The CI's priority is its highest CVE score; hovering a score shows the four
  factors behind it. Business criticality (1–5) is **derived from the impact
  graph**: application membership, whether an application is production
  (Appliance environment), and downstream dependents (1 hop). Read-only; same
  fail-closed source gating as CVE Exposure. Toggle under Setup → Plugins →
  Impact360 → Modules.
- **Threat-intel cache** `glpi_plugin_impact360_cve_intel` + daily automatic
  action **VulnIntel** pulling the CISA KEV feed and FIRST EPSS scores (EPSS
  only for CVEs present in the scanner catalogs). Uses GLPI's HTTP client, so
  the proxy set in Setup → General applies. A "Refresh threat intel now"
  button on the config page runs the same refresh on demand. Needs outbound
  HTTPS to `www.cisa.gov` and `api.first.org`; without it the tab still works
  and treats exploitability as unknown (neutral).

- **Coverage Gaps board** (Plugins → Coverage Gaps, `front/coverage.php`):
  for every asset, which sources actually see it — **Armis, GLPI agent,
  Defender, Nexpose**. Headline tiles (Armis-only "unmanaged attack surface",
  not seen by each source, seen by none, fully covered), a **coverage-pattern
  matrix** (every Armis/agent/Defender/Nexpose combination with its asset
  count — click to list), and a paginated asset table with a per-source
  state: *seen*, *checked but not found*, *never checked* (the scanner
  plugin hasn't looked at that asset/type), *stale* (agent silent, or Armis/
  Defender not seen, for 30 days; Nexpose not scanned for 90 days) and, for
  Defender, *discovered but not onboarded* (Defender knows the device from
  network discovery but there is no EDR sensor on it). Only *seen* counts as
  covered. GLPI 11 custom asset types are each limited to their own asset
  definition; the name search runs in SQL, before the 50,000-asset cap. Also counts GLPI
  "Unmanaged" devices that armissync's classification identified in Armis —
  Armis-only devices not even inventoried yet. CSV export of the current
  filter. Entity-scoped; each source is fail-closed on its plugin + right
  (the agent column on GLPI's own Agent view right). One indexed read per
  source per asset type, merged in PHP — no cross-source SQL aggregate.
  Toggle under Setup → Plugins → Impact360 → Modules.

### Changed
- **All Impact360 dashboards follow the GLPI colour palette you select** in
  My Settings (light, dark, or a custom palette such as the uxcustomizer TC
  Transcontinental one): Computer Dashboard, CVE Exposure, Vuln Priority,
  Coverage Gaps, Application Health and the Impact Map (including the
  canvas-drawn labels/edges, which read the palette at load). Previously
  most of them used fixed dark colours with a light-theme swap. Vendor logo
  colours and the Impact Map's per-asset-type colours are intentionally kept.

### Notes
- Upgrading from 1.3.x creates the new table and registers the automatic
  action (GLPI prompts for the plugin update because the version changed).
- Uninstall drops the new table and removes the automatic action.

## [1.3.0] - 2026-10-28

### Added
- **CVE Exposure now includes Pentest-Tools.com website findings** as a fourth
  source column ("Pentest-Tools"), next to Armis / Nexpose / Defender. The
  "Websites" custom asset appears in the results (Type = Websites) when a
  website has an **open** finding carrying the CVE. Read-only, same
  soft-dependency rules as the other sources: `pentesttoolssync` active, its
  tables present, and READ on its `plugin_pentesttoolssync_vulnerability`
  right — a session without that right never sees the column or the data.
  The CSV export gets the column too.
  - Matching differs from the other sources: Pentest-Tools.com keeps the CVE
    ids on the finding row (`cve`, comma-separated), not on the shared
    catalog row, so the lookup is an exact element match on that list
    (`FIND_IN_SET`), not a substring match, and uses Pentest-Tools.com's own
    `open` status instead of `vulnerable`. Findings synced before
    pentesttoolssync 1.2.5 have no per-finding CVE until their next nightly
    sync, so they appear after that sync runs.
  - When one asset has several findings with the same CVE, the widest
    first-seen / last-seen window is kept (applies to every source).
- **Click-to-sort on the CVE Exposure table.** Click a column header to sort
  by it; click again to reverse. The source columns (Armis, Nexpose, Defender,
  Pentest-Tools) put "Yes" first on the first click, so the assets flagged by
  that tool come to the top; Asset and Type sort A to Z (numeric-aware). Ties
  fall back to the asset name. Client-side only (`public/js/cve-sort.js`), no
  extra request; the CSV export order is unchanged.

## [1.2.1] - 2026-10-01

### Changed
- **GLPI compatibility widened to all of 11.x**: `PLUGIN_IMPACT360_MAX_GLPI_VERSION`
  goes from `11.0.99` to `11.99.99`, so the plugin now installs on 11.1+.
  GLPI 12 is still out of range until it has been tested.
- **CSRF hook registered with the literal `'csrf_compliant'` key** instead of
  `Hooks::CSRF_COMPLIANT`. GLPI 12 removes that constant, and referencing it
  is a fatal error at plugin load, which shows up as the misleading
  "function plugin_impact360_install is missing". GLPI 11 reads the string key
  the same way, so nothing changes on 11.x.

### Fixed
- The 1.2.0 CHANGELOG entry below wrongly said the CVE Exposure lookup was
  limited to Computers. As committed in 1.2.0 (`5798f65`), it already covered every itemtype the
  scanners report on. The entry has been corrected; the code is unchanged.

## [1.2.0] - 2026-08-19

### Added
- **"CVE Exposure" lookup** (`front/cve.php`, Plugins → CVE Exposure) — enter
  a CVE id, see every **asset** currently open (vulnerable) for it, across
  every itemtype the scanners cover (Computer, NetworkEquipment, Phone,
  Printer, OT/custom asset types), with a Type column and a per-source Yes/No
  column across **all three** security scanners (Armis, Nexpose, Defender).
  Membership isn't uniform (an asset may be Nexpose+Defender, another
  Defender only), so this is a per-asset, per-source view, not a single count.
- **`src/CveExposure.php`** — the data layer. A `SOURCES` registry describes
  each scanner's tables/rights. For each usable source, `assetsFor($cve)`
  first finds which itemtypes are present with a `GROUP BY itemtype` on the
  findings table. That query reads `KEY item (itemtype, items_id)`, so it
  needs no temp table. It then runs one indexed equality lookup per
  (source, itemtype) pair (`v.cve = ?`, `KEY cve` on the catalog table) and
  merges the results in PHP. There is no UNION and no aggregate across the
  whole catalog. A session missing a source's
  right never sees that source's data at all (fail-closed), not just a
  hidden column.
  - *Originally shipped as a fleet-wide "every CVE, one row each" aggregate
    (`COUNT`/`GROUP BY` over a `QueryUnion` of all three sources). That hit
    MySQL error 1114 ("the table is full" on an on-disk temp table) in
    production — a single widespread CVE touched 5,700+ assets, and grouping
    across the whole catalog needed more temp-table capacity than the server
    has. The aggregate was removed rather than left in place unused.*
  - Because every query is index-backed, it could cover every itemtype
    without bringing that temp-table risk back. Itemtypes found in the
    findings table are filtered by `class_exists`, `canView()` and whether
    they resolve to a table.
  - **Deliberately reduced scope:** no entity scoping
    (`getEntitiesRestrictCriteria` was dropped) — every visible asset shows
    regardless of the session's active entities. This is an explicit,
    requested trade-off — see the class docblock.
- **`front/cve_fleet_export.php`** — CSV export of the same lookup (one row
  per asset, per-source Yes/No), mirroring the existing per-computer
  `cve_export.php`.
- New **Plugins → CVE Exposure** menu entry (`src/CveMenu.php`), gated on
  holding READ on at least one scanner's right.
- New module toggle **`cve`** (Setup → Impact360 → Modules), defaulting on.

(The per-computer CVE table on the Computer Dashboard tab,
`ComputerDashboard::gatherCves()`, is unchanged — it still unions Nexpose +
Defender only, scoped to one Computer.)

## [1.0.0] - 2026-06-30

Initial release — extracted from **uxcustomizer** (the Impact Map module, the
Computer Dashboard, and everything built on them), now its own plugin.

### Added
- **Computer Dashboard tab** — a CI insight tab on the Computer form
  (connectivity, antivirus, health checks, software / hardware / lifecycle
  summary). Moved here because it shares the health concept with the impact
  roll-up. (`src/ComputerDashboard.php` + `templates/computer_dashboard.html.php`
  + `public/css/dashboard.css`.)
- **Dashboard tab placed first** on the Computer form — a small client-side
  reorder (`public/js/dashboard-first.js`, self-guarded to `Computer.form.php`),
  since GLPI 11 has no server-side tab-order hook and plugin tabs otherwise land
  last.
- **Settings reachable under Setup** — both as a **Setup → Impact360** menu entry
  (`ConfigMenu`) and the wrench on Setup → Plugins (`config_page`).
- **Configurable Computer Dashboard health** — a config page (Setup → Impact360)
  to choose which signals count toward a computer's health roll-up
  (connectivity, antivirus, AV up-to-date, open tickets, OS inventoried, asset
  retention) and set thresholds (agent-online days, max open tickets). Stored in
  `glpi_plugin_impact360_configs` via `src/Config.php` (key/value + module
  toggles). Disabled checks are ignored, not counted as failing.
- **Asset retention stays in uxcustomizer.** The dashboard's retirement-date /
  retention check consumes `uxcustomizer`'s `Lifecycle` **only when that plugin
  is active** (`Plugin::isPluginActive` + `class_exists` guard); absent, the
  retirement date is simply not shown. No duplication, no hard dependency.
- **Impact Map tab** on Computer, Appliance, and ITIL objects (Ticket / Change /
  Problem), with a dagre "flow" layout, health overlays, clustering/compounds,
  what-if failure preview, path tracing, search, and export (PNG/SVG/PDF).
- **Observed-traffic overlay** from the `netstatconnections` plugin — real
  TCP/UDP dependency edges merged with native impact relations (solid =
  confirmed, dashed = observed-only), port-labelled and weight-thickened, with
  a depth-1 + per-host fan-out cap to avoid sprawl. Soft dependency
  (`tableExists`-guarded).
- **Explore mode** — progressive expand-on-click (seed + reveal next hop);
  focused CI never clustered; outlier-robust Fit.
- **Application health roll-up** on Appliances — worst-of members, and
  **dependency-aware** (folds in the health of CIs the members depend on, from
  native impact + observed traffic).
- **Application Health board** (`front/portfolio.php`) — every Appliance as a
  health tile, worst-first; entity-scoped + `Appliance::canView()` gate.

(Corresponds to uxcustomizer 2.2.0–2.6.0, repackaged under the
`GlpiPlugin\Impact360` namespace.)
