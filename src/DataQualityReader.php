<?php

/**
 * Impact360 - Appliance data-quality reader (GLPI adapter for DataQuality)
 *
 * Builds the normalised snapshot DataQuality::evaluate() expects, for a batch of
 * Appliances, and returns the evaluated results. Read-only, owns no schema.
 *
 * Sources (all names verified against the production schema, 2026-12-14; see
 * GLPI-Shared/ideas/appliance-data-quality-attestation.md, "Production schema"):
 *   - Fields container `tcservice` on Appliance (table glpi_plugin_fields_appliancetcservices):
 *     owner, tier, RTO, RPO, DR flag / dates / solution / URL, Black test status / date / tester.
 *     Dropdown values are read from the plugin_fields_<name>dropdowns_id column (the column Fields
 *     itself uses), never from the stale plain twin column of the same field.
 *   - glpi_plugin_webapplications_appliances: installed version, referent editor, number of users.
 *   - glpi_appliances: type, manufacturer, environment (core column applianceenvironments_id).
 *   - glpi_groups_items (type 2 = technician group): group in charge.
 *   - glpi_appliances_items (+ _relations): members, their names, their relations.
 *
 * Failure policy: every source is read inside its own try/catch and behind tableExists /
 * fieldExists. A source (or column) that cannot be read leaves its keys OUT of the snapshot, so
 * the rules that need them are SKIPPED, never scored as failures; evaluate() reports what was
 * unreadable in `notes`. An appliance with no Fields / webapplications row is EMPTY (the row is
 * only created when somebody saves the form), which is a real finding, not an error.
 *
 * Scoping: appliances are re-restricted with getEntitiesRestrictCriteria (callers pass ids that
 * were already entity-scoped, this is defence in depth); members the session cannot see are
 * dropped, as ImpactMap's roll-up does. The Fields container is read directly, so Fields' own
 * container rights are not applied: the gate is Appliance READ, like the board.
 *
 * Reads are batched (one query per source and chunk), never one per appliance, and capped at
 * MAX_IDS appliances.
 *
 * NOT RUN AGAINST A LIVE GLPI when written (none available locally): syntax-checked only. The
 * DataQuality rules it feeds are covered by tests/dataquality.php.
 *
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Impact360;

class DataQualityReader
{
    public const CONTAINER_NAME = 'tcservice';
    public const MAX_IDS        = 500;
    private const CHUNK         = 500;
    private const TIP_LINES     = 8;       // failing rules listed in a tile tooltip

    /** Fields column => key, kind. kinds: int, text, yesno, label (dropdown id resolved to its name via $table). */
    private const FIELDS = [
        'owner'       => ['users_id_ownermanagementfield', 'int', null],
        'tier'        => ['plugin_fields_criticalitytierfielddropdowns_id', 'label', 'glpi_plugin_fields_criticalitytierfielddropdowns'],
        'rto'         => ['plugin_fields_recoverytimeobjectivefielddropdowns_id', 'label', 'glpi_plugin_fields_recoverytimeobjectivefielddropdowns'],
        'rpo'         => ['plugin_fields_recoverypointobjectivefielddropdowns_id', 'label', 'glpi_plugin_fields_recoverypointobjectivefielddropdowns'],
        'dr_flag'     => ['isdisasterrecoveryfield', 'yesno', null],
        'dr_last'     => ['lastdisasterrecoverytestedfield', 'text', null],
        'dr_next'     => ['nextdisasterrecoveryplanningfield', 'text', null],
        'dr_solution' => ['plugin_fields_drsolutiontypefielddropdowns_id', 'label', 'glpi_plugin_fields_drsolutiontypefielddropdowns'],
        'dr_url'      => ['drdocumentationurlfield', 'text', null],
        'bt_status'   => ['plugin_fields_blackteststatusfielddropdowns_id', 'label', 'glpi_plugin_fields_blackteststatusfielddropdowns'],
        'bt_date'     => ['blacktesteddatefield', 'text', null],
        'bt_by'       => ['users_id_blacktestedbyfield', 'int', null],
    ];

    /** glpi_plugin_webapplications_appliances column => key, kind. */
    private const WEBAPP = [
        'version'      => ['version', 'text'],
        'editor'       => ['editor', 'int'],
        'users'        => ['number_users', 'int'],
    ];

    /** glpi_groups_items.type of the technician ("in charge") group, Group_Item::GROUP_TYPE_TECH in core 11. */
    private const GROUP_TYPE_TECH = 2;

    /**
     * @param int[] $ids appliance ids (already entity-scoped by the caller)
     * @return array{results:array<int,array>, notes:list<string>, truncated:bool}
     *         results: appliance id => DataQuality::evaluate() result
     */
    public static function evaluate(array $ids): array
    {
        $notes     = [];
        $ids       = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
        $truncated = count($ids) > self::MAX_IDS;
        if ($truncated) {
            $ids = array_slice($ids, 0, self::MAX_IDS);
        }
        if ($ids === []) {
            return ['results' => [], 'notes' => [], 'truncated' => false];
        }

        $values   = array_fill_keys($ids, []);
        $envProd  = array_fill_keys($ids, null);
        $envLabel = array_fill_keys($ids, '');
        $members  = array_fill_keys($ids, null);

        // Each source is read behind its own guard: whatever throws (a missing table check included)
        // only costs the rules that source feeds, which are then skipped and reported.
        $guard = static function (string $what, callable $read) use (&$notes) {
            try {
                return $read();
            } catch (\Throwable $e) {
                error_log('[Impact360] DataQualityReader ' . $what . ' failed: ' . $e->getMessage());
                $notes[] = 'Could not read ' . $what . ': the rules that need it were skipped.';
                return null;
            }
        };

        // The native read re-applies entity scoping: appliances the session cannot see are dropped
        // here, once, so no other source is read for them. null = the read itself failed, keep all
        // (the caller's ids were already scoped) and let the type / manufacturer / environment rules skip.
        $visible = $guard('the appliances', static function () use ($ids, &$values, &$envProd, &$envLabel, &$notes) {
            return self::readNative($ids, $values, $envProd, $envLabel, $notes);
        });
        if ($visible !== null) {
            $ids = array_values(array_filter($ids, static fn(int $i): bool => isset($visible[$i])));
            if ($ids === []) {
                return ['results' => [], 'notes' => array_values(array_unique($notes)), 'truncated' => $truncated];
            }
        }
        $guard('the group in charge', static function () use ($ids, &$values, &$notes) {
            self::readGroups($ids, $values, $notes);
        });
        $guard('the TC Services fields', static function () use ($ids, &$values, &$notes) {
            self::readFields($ids, $values, $notes);
        });
        $guard('webapplications', static function () use ($ids, &$values, &$notes) {
            self::readWebapp($ids, $values, $notes);
        });
        $guard('the appliance members', static function () use ($ids, &$members, &$notes) {
            self::readMembers($ids, $members, $notes);
        });

        $results = [];
        foreach ($ids as $id) {
            $results[$id] = DataQuality::evaluate([
                'values'   => $values[$id],
                'env_prod' => $envProd[$id],
                'members'  => $members[$id],
            ]) + ['env_label' => $envLabel[$id]];
        }
        return ['results' => $results, 'notes' => array_values(array_unique($notes)), 'truncated' => $truncated];
    }

    /**
     * Compact per-appliance data for the board tiles.
     *
     * @param array<int,array> $results from evaluate()['results']
     * @return array<int,array{q:?int, ql:?string, qn:int, qt:string}>
     *         q score, ql level (green|orange|red|null), qn failing rules, qt tooltip text
     */
    public static function tiles(array $results): array
    {
        $out = [];
        foreach ($results as $id => $r) {
            $lines = [];
            foreach ($r['fail'] as $ruleId) {
                $rule    = $r['rules'][$ruleId];
                $lines[] = '- ' . __($rule['label'], 'impact360') . ($rule['reason'] !== '' ? ': ' . $rule['reason'] : '');
            }
            if (count($lines) > self::TIP_LINES) {
                $lines   = array_slice($lines, 0, self::TIP_LINES);
                $lines[] = '...';                       // only when something is really left out
            }
            $out[(int) $id] = [
                'q'  => $r['score'],
                'ql' => $r['level'],
                'qn' => count($r['fail']),
                'qt' => implode("\n", $lines),
            ];
        }
        return $out;
    }

    // ── Sources ─────────────────────────────────────────────────────────────

    /**
     * Type, manufacturer, environment (production or not).
     *
     * @return array<int,true>|null the appliance ids the session may see, or null if the read failed
     */
    private static function readNative(array $ids, array &$values, array &$envProd, array &$envLabel, array &$notes): ?array
    {
        global $DB;

        $table = 'glpi_appliances';
        if (!$DB->tableExists($table)) {
            $notes[] = 'The Appliances table is not readable.';
            return null;
        }
        $cols = [];
        foreach (['appliancetypes_id' => 'type', 'manufacturers_id' => 'manufacturer'] as $col => $key) {
            if ($DB->fieldExists($table, $col)) {
                $cols[$col] = $key;
            } else {
                $notes[] = 'Appliance column "' . $col . '" not found: its rule was skipped.';
            }
        }
        $envCol  = $DB->fieldExists($table, 'applianceenvironments_id') ? 'applianceenvironments_id' : null;
        if ($envCol === null) {
            $notes[] = 'Appliance environment column not found: the production check was skipped.';
        }
        $envName = [];

        $rows = [];
        try {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                foreach ($DB->request([
                    'SELECT' => array_merge(['id'], array_keys($cols), $envCol ? [$envCol] : []),
                    'FROM'   => $table,
                    'WHERE'  => array_merge(['id' => $chunk], \getEntitiesRestrictCriteria($table, '', '', true)),
                ]) as $r) {
                    $rows[(int) $r['id']] = $r;
                }
            }
            if ($envCol && $DB->tableExists('glpi_applianceenvironments')) {
                $envIds = array_values(array_unique(array_filter(array_map(
                    static fn(array $r): int => (int) ($r[$envCol] ?? 0),
                    $rows
                ))));
                if ($envIds !== []) {
                    foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_applianceenvironments', 'WHERE' => ['id' => $envIds]]) as $e) {
                        $envName[(int) $e['id']] = self::plain($e['name']);
                    }
                }
            } else {
                $envCol  = null;
                $notes[] = 'The appliance environments table is not readable: the production check was skipped.';
            }
        } catch (\Throwable $e) {
            error_log('[Impact360] DataQualityReader native read failed: ' . $e->getMessage());
            $notes[] = 'Appliance type / manufacturer / environment could not be read.';
            return null;
        }

        $visible = [];
        foreach ($ids as $id) {
            if (!isset($rows[$id])) {
                continue;                       // not visible to this session
            }
            $visible[$id] = true;
            foreach ($cols as $col => $key) {
                $values[$id][$key] = (int) $rows[$id][$col];
            }
            if ($envCol) {
                $envLabel[$id] = $envName[(int) $rows[$id][$envCol]] ?? '';
                $envProd[$id]  = VulnPriority::isProduction($envLabel[$id]);
            }
        }
        return $visible;
    }

    /** Group in charge: the technician group of the appliance (glpi_groups_items). */
    private static function readGroups(array $ids, array &$values, array &$notes): void
    {
        global $DB;

        if (!$DB->tableExists('glpi_groups_items')) {
            $notes[] = 'The group table is not readable: the group in charge rule was skipped.';
            return;
        }
        $found = [];
        try {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                foreach ($DB->request([
                    'SELECT' => ['items_id', 'groups_id'],
                    'FROM'   => 'glpi_groups_items',
                    'WHERE'  => ['itemtype' => 'Appliance', 'type' => self::GROUP_TYPE_TECH, 'items_id' => $chunk],
                    'ORDER'  => ['id ASC'],
                ]) as $r) {
                    $found[(int) $r['items_id']] ??= (int) $r['groups_id'];
                }
            }
        } catch (\Throwable $e) {
            error_log('[Impact360] DataQualityReader groups read failed: ' . $e->getMessage());
            $notes[] = 'The group in charge could not be read.';
            return;
        }
        foreach ($ids as $id) {
            $values[$id]['group'] = $found[$id] ?? 0;
        }
    }

    /** The TC Services (Fields) container. */
    private static function readFields(array $ids, array &$values, array &$notes): void
    {
        global $DB;

        if (!class_exists(\Plugin::class) || !\Plugin::isPluginActive('fields') || !class_exists('PluginFieldsContainer')) {
            $notes[] = 'The Fields plugin is not active: the TC Services rules were skipped.';
            return;
        }

        try {
            $containerId = 0;
            foreach ($DB->request([
                'SELECT' => ['id', 'itemtypes'],
                'FROM'   => 'glpi_plugin_fields_containers',
                'WHERE'  => ['name' => self::CONTAINER_NAME, 'is_active' => 1],
            ]) as $c) {
                $types = json_decode((string) $c['itemtypes'], true);
                if (is_array($types) && in_array('Appliance', $types, true)) {
                    $containerId = (int) $c['id'];
                    break;
                }
            }
            if ($containerId === 0) {
                $notes[] = 'The Fields container "' . self::CONTAINER_NAME . '" is missing or inactive: the TC Services rules were skipped.';
                return;
            }

            $class = \PluginFieldsContainer::getClassname('Appliance', self::CONTAINER_NAME);
            $table = class_exists($class) ? $class::getTable() : '';
            if ($table === '' || !$DB->tableExists($table)) {
                $notes[] = 'The TC Services data table is not readable: the TC Services rules were skipped.';
                return;
            }

            // Only the columns that really exist; a missing one skips its rules.
            $cols = [];
            foreach (self::FIELDS as $key => [$col]) {
                if ($DB->fieldExists($table, $col)) {
                    $cols[$key] = $col;
                } else {
                    $notes[] = 'TC Services column "' . $col . '" not found: its rule was skipped.';
                }
            }
            if ($cols === []) {
                return;
            }

            $rows = [];
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                foreach ($DB->request([
                    'SELECT' => array_merge(['items_id'], array_values($cols)),
                    'FROM'   => $table,
                    'WHERE'  => ['itemtype' => 'Appliance', 'plugin_fields_containers_id' => $containerId, 'items_id' => $chunk],
                ]) as $r) {
                    $rows[(int) $r['items_id']] = $r;
                }
            }

            // Dropdown ids -> names, one batched read per dropdown table.
            $labels = [];
            foreach ($cols as $key => $col) {
                $table2 = self::FIELDS[$key][2];
                if (self::FIELDS[$key][1] !== 'label' || $table2 === null) {
                    continue;
                }
                if (!$DB->tableExists($table2)) {
                    // No way to turn the stored id into its text: leave the key out so its rule is skipped.
                    unset($cols[$key]);
                    $notes[] = 'The TC Services dropdown table "' . $table2 . '" is not readable: its rule was skipped.';
                    continue;
                }
                $want = [];
                foreach ($rows as $r) {
                    if ((int) $r[$col] > 0) {
                        $want[(int) $r[$col]] = true;
                    }
                }
                if ($want === []) {
                    continue;
                }
                foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $table2, 'WHERE' => ['id' => array_keys($want)]]) as $d) {
                    $labels[$key][(int) $d['id']] = self::plain($d['name']);
                }
            }
        } catch (\Throwable $e) {
            error_log('[Impact360] DataQualityReader Fields read failed: ' . $e->getMessage());
            $notes[] = 'The TC Services fields could not be read: their rules were skipped.';
            return;
        }

        $orphan = false;
        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;                       // no row = nothing filled in yet
            foreach ($cols as $key => $col) {
                $raw  = $row[$col] ?? null;
                $kind = self::FIELDS[$key][1];
                if ($kind === 'label' && (int) $raw > 0 && !isset($labels[$key][(int) $raw])) {
                    // The stored id points at a dropdown value that no longer exists. Inventing a text for
                    // it would be scored as a real value ("#24" reads as 24 hours), so leave it unreadable.
                    $orphan = true;
                    continue;
                }
                $values[$id][$key] = match ($kind) {
                    'int'   => (int) $raw,
                    'yesno' => $raw === null ? null : ((int) $raw === 1),
                    'label' => (int) $raw > 0 ? $labels[$key][(int) $raw] : '',
                    default => trim((string) $raw),
                };
            }
        }
        if ($orphan) {
            $notes[] = 'Some TC Services dropdown values point at an option that no longer exists: those rules were skipped for the appliances concerned.';
        }
    }

    /** Installed version, referent editor, number of users (webapplications). */
    private static function readWebapp(array $ids, array &$values, array &$notes): void
    {
        global $DB;

        $table = 'glpi_plugin_webapplications_appliances';
        if (!$DB->tableExists($table)) {
            $notes[] = 'The webapplications table is not there: the installed version, referent editor and number of users rules were skipped.';
            return;
        }
        $cols = [];
        foreach (self::WEBAPP as $key => [$col]) {
            if ($DB->fieldExists($table, $col)) {
                $cols[$key] = $col;
            }
        }
        if (!$DB->fieldExists($table, 'appliances_id') || $cols === []) {
            $notes[] = 'The webapplications table has none of the expected columns: its rules were skipped.';
            return;
        }

        $rows = [];
        try {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                foreach ($DB->request([
                    'SELECT' => array_merge(['appliances_id'], array_values($cols)),
                    'FROM'   => $table,
                    'WHERE'  => ['appliances_id' => $chunk],
                ]) as $r) {
                    $rows[(int) $r['appliances_id']] = $r;
                }
            }
        } catch (\Throwable $e) {
            error_log('[Impact360] DataQualityReader webapplications read failed: ' . $e->getMessage());
            $notes[] = 'Installed version / editor / number of users could not be read.';
            return;
        }
        foreach ($ids as $id) {
            foreach ($cols as $key => $col) {
                $raw = $rows[$id][$col] ?? null;
                $values[$id][$key] = self::WEBAPP[$key][1] === 'int' ? (int) $raw : trim((string) $raw);
            }
        }
    }

    /** Members (names the session can see) and how many relations each has. */
    private static function readMembers(array $ids, array &$members, array &$notes): void
    {
        global $DB;

        if (!$DB->tableExists('glpi_appliances_items')) {
            $notes[] = 'The appliance members could not be read.';
            return;
        }

        try {
            $links  = [];                                     // appliance id => list<[link id, itemtype, items_id]>
            $byType = [];                                     // itemtype => items_id => true
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                foreach ($DB->request([
                    'SELECT' => ['id', 'appliances_id', 'itemtype', 'items_id'],
                    'FROM'   => 'glpi_appliances_items',
                    'WHERE'  => ['appliances_id' => $chunk],
                ]) as $r) {
                    $links[(int) $r['appliances_id']][] = [(int) $r['id'], (string) $r['itemtype'], (int) $r['items_id']];
                    $byType[(string) $r['itemtype']][(int) $r['items_id']] = true;
                }
            }

            // Names of the members the session may see (fail closed: unknown = dropped).
            $names       = [];
            $unnameable  = false;
            foreach ($byType as $itemtype => $set) {
                $table = self::tableFor($itemtype);
                if ($table === null || !$DB->fieldExists($table, 'name')) {
                    $unnameable = true;
                    continue;                                 // cannot name it: not judged (never counted as "unnamed")
                }
                $crit = $DB->fieldExists($table, 'entities_id') ? \getEntitiesRestrictCriteria($table, '', '', true) : [];
                foreach (array_chunk(array_keys($set), self::CHUNK) as $chunk) {
                    foreach ($DB->request([
                        'SELECT' => ['id', 'name'],
                        'FROM'   => $table,
                        'WHERE'  => array_merge(['id' => $chunk], $crit),
                    ]) as $r) {
                        $names[$itemtype][(int) $r['id']] = self::plain($r['name']);
                    }
                }
            }

            // Relations per member link, if the table is there.
            $relCount = null;
            if ($DB->tableExists('glpi_appliances_items_relations')) {
                $relCount = [];
                $linkIds  = [];
                foreach ($links as $list) {
                    foreach ($list as [$linkId]) {
                        $linkIds[] = $linkId;
                    }
                }
                foreach (array_chunk($linkIds, self::CHUNK) as $chunk) {
                    foreach ($DB->request([
                        'SELECT' => ['appliances_items_id'],
                        'FROM'   => 'glpi_appliances_items_relations',
                        'WHERE'  => ['appliances_items_id' => $chunk],
                    ]) as $r) {
                        $relCount[(int) $r['appliances_items_id']] = ($relCount[(int) $r['appliances_items_id']] ?? 0) + 1;
                    }
                }
            } else {
                $notes[] = 'The member relations table is not readable: the relation rule was skipped.';
            }
            if ($unnameable) {
                $notes[] = 'Some member types cannot be named: those members were not judged.';
            }
        } catch (\Throwable $e) {
            error_log('[Impact360] DataQualityReader members read failed: ' . $e->getMessage());
            $notes[] = 'The appliance members could not be read.';
            return;
        }

        foreach ($ids as $id) {
            $list = [];
            foreach ($links[$id] ?? [] as [$linkId, $itemtype, $itemsId]) {
                if (!isset($names[$itemtype][$itemsId])) {
                    continue;                                 // not visible, or cannot be named
                }
                $list[] = [
                    'name'      => $names[$itemtype][$itemsId],
                    'relations' => $relCount === null ? null : ($relCount[$linkId] ?? 0),
                ];
            }
            $members[$id] = $list;
        }
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** Table of an itemtype, or null when it cannot be resolved (same rule as ImpactMap::tableFor). */
    private static function tableFor(string $itemtype): ?string
    {
        global $DB;

        if ($itemtype === '' || !class_exists($itemtype)) {
            return null;
        }
        try {
            $table = method_exists($itemtype, 'getTable')
                ? $itemtype::getTable()
                : (\getTableForItemType($itemtype) ?: null);
        } catch (\Throwable $e) {
            return null;
        }
        return ($table && $DB->tableExists($table)) ? $table : null;
    }

    /** GLPI stores names HTML-escaped ("Backup &#38; Storage"); the engine and the CSV want plain text. */
    private static function plain(mixed $s): string
    {
        return trim(html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
