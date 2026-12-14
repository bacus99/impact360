<?php

/**
 * Impact360 - Appliance data-quality score (rule engine)
 *
 * "Can we trust what the record says?" — the dimension the Application Health
 * board does not show (that board answers "is the service working right now?").
 * Each Appliance is checked against a set of data-driven rules (completeness,
 * coherence, plus a freshness placeholder, see F01 below) and gets a 0-100 score, a
 * level and the list of failing rules. Design note: GLPI-Shared/ideas/appliance-data-quality-attestation.md.
 *
 * PURE LOGIC: no GLPI class, no database, no session. The caller (an adapter that
 * reads GLPI and the Fields container, written separately) hands over one
 * normalised snapshot per appliance:
 *
 *   [
 *     'values'   => [ key => scalar|null ],   // see RULES; a key that is ABSENT means
 *                                             // "this field could not be read" (container,
 *                                             // label or column not found) — the rules that
 *                                             // need it are SKIPPED, never counted as failures.
 *                                             // A key that is present but null/''/0/'0' is EMPTY.
 *     'env_prod' => ?bool,                    // environment looks like production; null = unknown
 *     'members'  => ?list<array{name:string, relations:?int}>,
 *                                             // null = members not readable
 *   ]
 *
 * Value conventions (the adapter normalises, the engine does not guess types):
 * a dropdown / user / yes-no value may be passed as its id (int) OR as its label
 * text — both count as SET when non-empty, and an id of 0 (or "0") is UNSET; text
 * = trimmed string; url = string; date = 'Y-m-d' (or 'Y-m-d H:i:s') string;
 * yes/no = bool. The RTO / RPO fields, the tier, the Black test status and the DR solution type
 * MUST be passed as label text (never ids): the rules read their wording. Production's tier names
 * already carry their targets ("Tier 2 - Business Critical (RTO 12Hr, RPO 24Hr)"), which is what
 * tierTargets() reads.
 *
 * Rule statuses: pass | fail | na (rule does not apply to this record) |
 * skipped (an input could not be read). Only pass and fail enter the score:
 * score = floor(100 * sum(weight of pass) / sum(weight of pass + fail)), in integer
 * arithmetic, so the level is always the one the displayed number implies (89.66
 * shows 89 and is orange, never "90, green").
 * Level: >= LEVEL_GREEN green, >= LEVEL_ORANGE orange, else red; a failing
 * rule of severity "blocker" forces red whatever the percentage. No scorable
 * rule at all gives a null score and level ("not scored").
 * A rule that can only be partly read (e.g. DR dates readable, DR solution type
 * not) FAILS when what can be read is wrong, and is SKIPPED otherwise — it never
 * passes on a partial read.
 *
 * Freshness (F01) is a placeholder: no attestation data exists in this phase, so it
 * is always "na". When it does, the design note's semantics are a LEVEL CAP, not a
 * weight (older than 12 months: at most orange; older than 15: red) — to be added to
 * evaluate() then, not modelled as an ordinary rule.
 *
 * Every number and convention below (weights, thresholds, non-production host
 * name pattern, tier scopes) is a first proposal to be confirmed — they live in
 * constants on purpose so changing one is a one-line, reviewable diff.
 *
 * @license   GPL-3.0-or-later
 */

namespace GlpiPlugin\Impact360;

class DataQuality
{
    public const LEVEL_GREEN  = 90;
    public const LEVEL_ORANGE = 70;

    /** A DR test older than this many months is stale. */
    public const DR_TEST_MAX_MONTHS = 12;

    /**
     * Strict tiers: the rules scoped to them (RULES column "tiers") apply to these
     * tiers and also when the tier is unknown (empty). If the tier field itself
     * cannot be read, those rules are skipped instead.
     */
    public const STRICT_TIERS = [0, 1, 2];

    /**
     * H01: true = RTO/RPO must EQUAL what the tier label states; false = they must not be LONGER than it
     * (a faster recovery than the tier requires is fine). False because the dropdowns cannot always
     * equal the tier: Tier 4 says RTO 72Hr but the RTO dropdown stops at 48h. To be confirmed.
     */
    public const TIER_TARGETS_EXACT = false;

    /**
     * Host-name convention for "not production" members (end of the short host
     * name, optional separator and up to three digits): lidsoradev05,
     * scorklx7trm01, app-dev-01. To be confirmed (design note, open question).
     */
    public const NONPROD_NAME_PATTERN = '/(?:dev|trm|qa|tst|uat)[-_]?\d{0,3}$/i';

    /** Member names that mean "nobody filled this in". */
    public const PLACEHOLDER_NAMES = ['', 'n/a', 'na', 'none', '-', 'tbd'];

    /**
     * A Black-test status that counts as a success: it STARTS with the word, so production's
     * "Success", "Success - Plant Access Required For Full Functionality" and "Success - Hardware
     * Required For Full Functionality" all match, while "Cannot Test ...", "Retest Required" and
     * "Removed from Black - Work around exists" do not.
     */
    public const SUCCESS_PATTERN = '/^\s*(?:success|successful|succeeded|passed?)\b/i';

    /** Unit word (lower case) => minutes in one unit; '' = no unit written (a bare number is hours). */
    public const UNIT_MINUTES = [
        ''  => 60,
        'h' => 60, 'hr' => 60, 'hrs' => 60, 'hour' => 60, 'hours' => 60, 'heure' => 60, 'heures' => 60,
        'm' => 1, 'min' => 1, 'mins' => 1, 'minute' => 1, 'minutes' => 1,
        'd' => 1440, 'day' => 1440, 'days' => 1440, 'j' => 1440, 'jour' => 1440, 'jours' => 1440,
    ];

    /**
     * A DR solution type that contradicts "Is Disaster Recovery = Yes": production's "No Redundancy Planned or
     * Required". Matched on the start of the label; to be confirmed by the owner of the data.
     */
    public const NO_DR_SOLUTION_PATTERN = '/^\s*no\s+redundancy/i';

    /** Values that mean "yes" in a yes/no or text field. */
    public const YES_WORDS = ['1', 'yes', 'y', 'true', 'oui'];

    /**
     * id => [dimension, severity, weight, tiers|null, label, needs]
     *  - tiers: tiers the rule applies to (self::STRICT_TIERS, see there); null = all
     *  - needs: value keys that must be readable, else the rule is "skipped"
     */
    public const RULES = [
        'C01' => ['completeness', 'blocker', 5, null,     'Owner (management) is set',            ['owner']],
        'C02' => ['completeness', 'warn',    4, null,     'Criticality tier is set',              ['tier']],
        'C03' => ['completeness', 'warn',    3, null,     'Group in charge is set',               ['group']],
        'C04' => ['completeness', 'warn',    2, null,     'Appliance type is set',                ['type']],
        'C05' => ['completeness', 'info',    1, null,     'Manufacturer is set',                  ['manufacturer']],
        'C06' => ['completeness', 'warn',    2, null,     'Installed version is set',             ['version']],
        'C07' => ['completeness', 'info',    1, self::STRICT_TIERS, 'Referent editor is set',               ['editor']],
        'C08' => ['completeness', 'info',    1, self::STRICT_TIERS, 'Number of users is set',               ['users']],
        'C09' => ['completeness', 'warn',    3, self::STRICT_TIERS, 'RTO is set',                           ['rto']],
        'C10' => ['completeness', 'warn',    3, self::STRICT_TIERS, 'RPO is set',                           ['rpo']],
        'C11' => ['completeness', 'warn',    2, self::STRICT_TIERS, 'DR documentation URL is set and valid', ['dr_url']],
        'H01' => ['coherence',    'warn',    3, null,     'RTO and RPO are within what the tier allows',           ['tier', 'rto', 'rpo']],
        'H02' => ['coherence',    'warn',    3, null,     'A successful Black test has a date and a tester', ['bt_status', 'bt_date']],
        'H03' => ['coherence',    'warn',    3, null,     'Disaster recovery data is complete and current',  ['dr_flag']],
        'H04' => ['coherence',    'warn',    3, null,     'No non-production member in a production appliance', ['members', 'env_prod']],
        'H05' => ['coherence',    'warn',    2, null,     'No member left unnamed (N/A)',         ['members']],
        'H06' => ['coherence',    'info',    1, null,     'Every member has a relation',          ['members']],
        'F01' => ['freshness',    'warn',    3, self::STRICT_TIERS, 'Owner attested the data within 12 months', []],
    ];

    // ── Public API ──────────────────────────────────────────────────────────

    /**
     * @param array{values?:array<string,mixed>, env_prod?:?bool, members?:?array} $snap
     * @return array{score:?int, level:?string, blocker:bool, tier:?int,
     *               rules:array<string,array{dimension:string,severity:string,weight:int,label:string,status:string,reason:string}>,
     *               fail:list<string>}
     */
    public static function evaluate(array $snap, ?\DateTimeImmutable $now = null): array
    {
        // Date rules compare whole days: a time of day on $now must not move the 12-month edge.
        $now      = ($now ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $values  = is_array($snap['values'] ?? null) ? $snap['values'] : [];
        $envProd  = array_key_exists('env_prod', $snap) ? $snap['env_prod'] : null;
        $members  = array_key_exists('members', $snap) && is_array($snap['members']) ? array_values($snap['members']) : null;
        $tier     = array_key_exists('tier', $values) ? self::parseTier(self::str($values['tier'])) : null;

        $rules = [];
        $earned = 0;
        $total  = 0;
        $blocker = false;
        $fail    = [];

        foreach (self::RULES as $id => [$dimension, $severity, $weight, $tiers, $label, $needs]) {
            [$status, $reason] = self::check($id, $values, $members, $envProd, $tier, $tiers, $needs, $now);

            $rules[$id] = [
                'dimension' => $dimension,
                'severity'  => $severity,
                'weight'    => $weight,
                'label'     => $label,
                'status'    => $status,
                'reason'    => $reason,
            ];
            if ($status === 'pass') {
                $earned += $weight;
                $total  += $weight;
            } elseif ($status === 'fail') {
                $total += $weight;
                $fail[] = $id;
                $blocker = $blocker || $severity === 'blocker';
            }
        }

        // Integer floor (not round): 89.66 % must read 89 and be orange, never "90, green".
        $score = $total > 0 ? intdiv(100 * $earned, $total) : null;

        return [
            'score'   => $score,
            'level'   => $score === null ? null : self::levelFor($score, $blocker),
            'blocker' => $blocker,
            'tier'    => $tier,
            'rules'   => $rules,
            'fail'    => $fail,
        ];
    }

    public static function levelFor(int $score, bool $blocker): string
    {
        if ($blocker || $score < self::LEVEL_ORANGE) {
            return 'red';
        }
        return $score >= self::LEVEL_GREEN ? 'green' : 'orange';
    }

    /**
     * "Tier 2", "Tiers 2", "Tier 2 - Business Critical (RTO 12Hr, RPO 24Hr)", "Tier 0 - Shared Services", "T2",
     * "2" => the number (0 to 5; a bare "0" is NOT tier 0, it is an unset id); anything else => null.
     */
    public static function parseTier(?string $text): ?int
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        if (preg_match('/\btiers?\s*[-_:]?\s*([0-5])\b/i', $text, $m) === 1
            || preg_match('/^\s*t\s*([0-5])\b/i', $text, $m) === 1
            || preg_match('/^\s*([1-5])\b/', $text, $m) === 1) {
            return (int) $m[1];
        }
        return null;
    }

    /** RTO / RPO in hours written in a tier label ("RTO 12Hr, RPO 24Hr"), or null if the label gives none. */
    public static function tierTargets(?string $text): ?array
    {
        $text = (string) $text;
        $rto  = preg_match('/\bRTO\b\s*[:=]?\s*([^,;|\/]+)/i', $text, $a) === 1 ? self::parseHours($a[1]) : null;
        $rpo  = preg_match('/\bRPO\b\s*[:=]?\s*([^,;|\/]+)/i', $text, $b) === 1 ? self::parseHours($b[1]) : null;
        return ($rto === null || $rpo === null) ? null : ['rto' => $rto, 'rpo' => $rpo];
    }

    /**
     * "12Hr", "12", "12 hours", "30 min", "1 day", "1,5h" => hours (a bare number is hours).
     * Any other unit word ("1 week", "3 months", "90 s"), a unit glued to more digits
     * ("12h30") or no number at all => null: an unreadable value is never guessed.
     */
    public static function parseHours(?string $text): ?float
    {
        if (preg_match('/(?<![\d\p{L}])(\d+(?:[.,]\d+)?)\s*(\p{L}+)?(?![\d\p{L}])/u', (string) $text, $m) !== 1) {
            return null;
        }
        $unit = mb_strtolower($m[2] ?? '');
        if (!array_key_exists($unit, self::UNIT_MINUTES)) {
            return null;
        }
        return (float) str_replace(',', '.', $m[1]) * self::UNIT_MINUTES[$unit] / 60;
    }

    /** True for a member name that looks like a non-production host. */
    public static function isNonProdName(string $name): bool
    {
        $short = strtolower(trim($name));
        $dot   = strpos($short, '.');
        if ($dot !== false) {
            $short = substr($short, 0, $dot);
        }
        return $short !== '' && preg_match(self::NONPROD_NAME_PATTERN, $short) === 1;
    }

    public static function isPlaceholderName(string $name): bool
    {
        return in_array(strtolower(trim($name)), self::PLACEHOLDER_NAMES, true);
    }

    // ── Rule evaluation ─────────────────────────────────────────────────────

    /** @return array{0:string,1:string} [status, reason] */
    private static function check(
        string $id,
        array $v,
        ?array $members,
        ?bool $envProd,
        ?int $tier,
        ?array $tiers,
        array $needs,
        \DateTimeImmutable $now
    ): array {
        if ($id === 'F01') {
            return ['na', 'No attestation data yet (owner attestation is a later phase)'];
        }

        if ($tiers !== null) {
            if (!array_key_exists('tier', $v)) {
                return ['skipped', 'Cannot read "tier" (needed to know whether this rule applies)'];
            }
            if ($tier !== null && !in_array($tier, $tiers, true)) {
                return ['na', sprintf('Not required for tier %d', $tier)];
            }
        }

        foreach ($needs as $key) {
            $unreadable = match ($key) {
                'members'  => $members === null,
                'env_prod' => $envProd === null && $id === 'H04',   // unknown environment: cannot judge
                default    => !array_key_exists($key, $v),
            };
            if ($unreadable) {
                return ['skipped', sprintf('Cannot read "%s" (field not found or not readable)', $key)];
            }
        }

        return match ($id) {
            'C01' => self::present($v['owner'], 'id'),
            'C02' => self::present($v['tier'], 'text'),
            'C03' => self::present($v['group'], 'id'),
            'C04' => self::present($v['type'], 'id'),
            'C05' => self::present($v['manufacturer'], 'id'),
            'C06' => self::present($v['version'], 'text'),
            'C07' => self::present($v['editor'], 'id'),
            'C08' => self::present($v['users'], 'int'),
            'C09' => self::present($v['rto'], 'text'),
            'C10' => self::present($v['rpo'], 'text'),
            'C11' => self::present($v['dr_url'], 'url'),
            'H01' => self::rtoRpoVsTier($v, $tier === null || in_array($tier, self::STRICT_TIERS, true)),
            'H02' => self::blackTest($v),
            'H03' => self::drConsistency($v, $now),
            'H04' => self::prodHasNonProd($members ?? [], $envProd),
            'H05' => self::unnamedMembers($members ?? []),
            'H06' => self::membersWithoutRelation($members ?? []),
            default => ['skipped', 'Unknown rule'],
        };
    }

    /** @return array{0:string,1:string} */
    private static function present(mixed $value, string $kind): array
    {
        $ok = $kind === 'url'
            ? ($s = self::str($value)) !== '' && self::isHttpUrl($s)
            : self::isSet($value);
        if ($ok) {
            return ['pass', ''];
        }
        $invalid = $kind === 'url' && self::str($value) !== '';
        return ['fail', $invalid ? 'Not a valid http(s) URL: ' . self::cut(self::str($value)) : 'Empty'];
    }

    /** @return array{0:string,1:string} */
    private static function rtoRpoVsTier(array $v, bool $strict): array
    {
        $targets = self::tierTargets(self::str($v['tier']));
        if ($targets === null) {
            return ['na', 'The tier label gives no RTO/RPO to compare with'];
        }
        $problems = [];
        $judged   = 0;
        foreach (['rto' => 'RTO', 'rpo' => 'RPO'] as $key => $name) {
            $raw = self::str($v[$key]);
            if ($raw === '') {
                // An empty value is only a defect where RTO/RPO are required (tiers 1-2 or unknown,
                // as C09/C10); on a relaxed tier only a value that contradicts the label counts.
                if ($strict) {
                    $judged++;
                    $problems[] = $name . ' empty (tier says ' . self::hours($targets[$key]) . ')';
                }
                continue;
            }
            $judged++;
            $hours = self::parseHours($raw);
            if ($hours === null) {
                $problems[] = $name . ' unreadable: ' . self::cut($raw);
            } elseif (self::TIER_TARGETS_EXACT ? abs($hours - $targets[$key]) > 0.001 : $hours > $targets[$key] + 0.001) {
                $problems[] = self::TIER_TARGETS_EXACT
                    ? $name . ' ' . self::hours($hours) . ' but tier says ' . self::hours($targets[$key])
                    : $name . ' ' . self::hours($hours) . ' is longer than the tier allows (' . self::hours($targets[$key]) . ')';
            }
        }
        if ($judged === 0) {
            return ['na', 'RTO and RPO are not filled and not required for this tier'];
        }
        return $problems === [] ? ['pass', ''] : ['fail', implode('; ', $problems)];
    }

    /** @return array{0:string,1:string} */
    private static function blackTest(array $v): array
    {
        if (preg_match(self::SUCCESS_PATTERN, self::str($v['bt_status'])) !== 1) {
            return ['na', 'Black test status is not "success"'];
        }
        $missing = [];
        if (self::parseDate(self::str($v['bt_date'])) === null) {
            $missing[] = 'tested date';
        }
        $unread = !array_key_exists('bt_by', $v);
        if (!$unread && !self::isSet($v['bt_by'])) {
            $missing[] = 'tested by';
        }
        if ($missing !== []) {
            return ['fail', 'Success recorded but missing: ' . implode(', ', $missing)];
        }
        return $unread ? ['skipped', 'Cannot read "bt_by" (Black tested by)'] : ['pass', ''];
    }

    /** @return array{0:string,1:string} */
    private static function drConsistency(array $v, \DateTimeImmutable $now): array
    {
        $flag = $v['dr_flag'];
        $yes  = $flag === true || (is_int($flag) && $flag === 1)
            || (is_string($flag) && in_array(strtolower(trim($flag)), self::YES_WORDS, true));
        if (!$yes) {
            return ['na', 'Disaster recovery is not declared'];
        }

        $problems = [];
        $unread   = [];

        if (!array_key_exists('dr_last', $v)) {
            $unread[] = 'dr_last';
        } else {
            $last = self::parseDate(self::str($v['dr_last']));
            if ($last === null) {
                $problems[] = 'last DR test missing';
            } elseif ($last > $now) {
                $problems[] = 'last DR test is in the future';
            } elseif ($last < self::monthsBefore($now, self::DR_TEST_MAX_MONTHS)) {
                $problems[] = 'last DR test older than ' . self::DR_TEST_MAX_MONTHS . ' months';
            }
        }
        if (!array_key_exists('dr_next', $v)) {
            $unread[] = 'dr_next';
        } else {
            $next = self::parseDate(self::str($v['dr_next']));
            if ($next === null) {
                $problems[] = 'next DR test not planned';
            } elseif ($next <= $now) {
                $problems[] = 'next DR test is not in the future';
            }
        }
        if (!array_key_exists('dr_solution', $v)) {
            $unread[] = 'dr_solution';
        } elseif (!self::isSet($v['dr_solution'])) {
            $problems[] = 'DR solution type empty';
        } elseif (is_string($v['dr_solution']) && preg_match(self::NO_DR_SOLUTION_PATTERN, $v['dr_solution']) === 1) {
            $problems[] = 'DR is declared but the solution type says "' . self::cut(self::str($v['dr_solution'])) . '"';
        }

        // What can be read and is wrong fails; a pass needs everything read.
        if ($problems !== []) {
            return ['fail', implode('; ', $problems)];
        }
        return $unread !== [] ? ['skipped', 'Cannot read ' . implode(', ', $unread)] : ['pass', ''];
    }

    /** @return array{0:string,1:string} */
    private static function prodHasNonProd(array $members, ?bool $envProd): array
    {
        if ($envProd !== true) {
            return ['na', 'Appliance environment is not production'];
        }
        if ($members === []) {
            return ['na', 'No members'];
        }
        $bad = [];
        foreach ($members as $m) {
            $name = self::str($m['name'] ?? '');
            if (self::isNonProdName($name)) {
                $bad[] = $name;
            }
        }
        return $bad === []
            ? ['pass', '']
            : ['fail', count($bad) . ' non-production member(s): ' . self::listNames($bad)];
    }

    /** @return array{0:string,1:string} */
    private static function unnamedMembers(array $members): array
    {
        if ($members === []) {
            return ['na', 'No members'];
        }
        $n = 0;
        foreach ($members as $m) {
            if (self::isPlaceholderName(self::str($m['name'] ?? ''))) {
                $n++;
            }
        }
        return $n === 0 ? ['pass', ''] : ['fail', sprintf('%d of %d member(s) have no real name', $n, count($members))];
    }

    /** @return array{0:string,1:string} */
    private static function membersWithoutRelation(array $members): array
    {
        $known = array_filter($members, static fn($m) => isset($m['relations']) && $m['relations'] !== null);
        if ($members === []) {
            return ['na', 'No members'];
        }
        if ($known === []) {
            return ['skipped', 'Cannot read member relations'];
        }
        $n = count(array_filter($known, static fn($m) => (int) $m['relations'] === 0));
        return $n === 0 ? ['pass', ''] : ['fail', sprintf('%d of %d member(s) have no relation', $n, count($known))];
    }

    // ── Small helpers ───────────────────────────────────────────────────────

    private static function str(mixed $v): string
    {
        return is_scalar($v) ? trim((string) $v) : '';
    }

    private static function cut(string $s): string
    {
        return mb_strlen($s) > 60 ? mb_substr($s, 0, 57) . '...' : $s;
    }

    private static function listNames(array $names): string
    {
        $shown = array_slice($names, 0, 5);
        return implode(', ', $shown) . (count($names) > 5 ? ', ...' : '');
    }

    private static function hours(float $h): string
    {
        return rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.') . 'h';
    }

    /**
     * http(s) scheme and a host with no blank in it. Deliberately NOT filter_var(FILTER_VALIDATE_URL):
     * that rejects links browsers and SharePoint accept (spaces, accented characters in the path,
     * an underscore in a host name), which would flag good DR documentation as invalid.
     */
    private static function isHttpUrl(string $s): bool
    {
        return preg_match('#^https?://[^\s/?\#]+(?:[/?\#].*)?$#iu', $s) === 1;
    }

    /** A value someone actually filled in: not null/false/''/0/'0' (an unset id is 0), text and labels count. */
    private static function isSet(mixed $v): bool
    {
        if ($v === null || $v === false) {
            return false;
        }
        if (is_int($v) || is_float($v)) {
            return $v > 0;
        }
        $s = self::str($v);
        return $s !== '' && !(is_numeric($s) && (float) $s <= 0);
    }

    /** $months calendar months before $d, clamped to the end of that month (2028-02-29 - 12 months = 2027-02-28). */
    private static function monthsBefore(\DateTimeImmutable $d, int $months): \DateTimeImmutable
    {
        $first = $d->modify('first day of this month')->modify('-' . $months . ' months');
        $day   = min((int) $d->format('j'), (int) $first->format('t'));
        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day);
    }

    /** Strict 'Y-m-d' (a trailing ' H:i:s' is ignored); anything else, including 0000-00-00, => null. */
    private static function parseDate(string $s): ?\DateTimeImmutable
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/', $s, $m) !== 1) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $m[1]);
        return ($d !== false && $d->format('Y-m-d') === $m[1]) ? $d : null;
    }
}
