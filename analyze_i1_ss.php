<?php
/**
 * Paragliding Safety Framework — server-side I1→I2 analysis (CLI).
 *
 * @version 1.0.4
 *
 * Accepts one I1-SS 2.0 or 2.1 window (JSON) and emits I2 JSON (schema 0.1).
 * Analysis is two stages in one process: Stage 1 labels movement
 * (walk, flight, strong sink, still, gap); Stage 2 writes the judgement
 * (level, indicators, modifiers, uncertainty, action_class).
 * Optional fields such as speed_kmh and imok may be omitted. That is still 2.0.
 *
 * Designed as a stateless worker: no database, no HTTP. Intended for cron jobs, batch
 * pipelines, or ad-hoc inspection. Use --verbose for a Stage 1 movement summary on STDERR;
 * use --self-test to run the bundled fixture suite.
 *
 * Detection and decision logic versions are exported separately in output JSON as
 * algo_version (see ALGO_VERSION) and in the Stage 1 trace as version (see STAGE1_VERSION).
 * Bump those constants when behaviour changes; bump @version when the CLI script itself
 * changes (packaging, I/O, or self-tests) without altering emitted algorithm identifiers.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

const ALGO_VERSION = 'ss-v0.3';
const STAGE2_TRAILING_GAP_IGNORE_S = 60;
/** Default I1-SS window length (seconds) for feeders; analysis always uses package window.duration_s. */
const DEFAULT_WINDOW_DURATION_S = 300;
const STAGE1_VERSION = 'ss-stage1-v0.3';

const SPEED_FLIGHT_KMH = 13.0;
const SPEED_WALK_KMH = 2.0;
/** Walk phases with bbox extent below this are re-labelled still (GPS jitter). */
const WALK_MIN_EXTENT_M = 40.0;
const SINK_STRONG_MPS = -4.0;
const GAP_INTERIOR_S = 15;
const MIN_PHASE_S = 15;
const MIN_SINK_PHASE_S = 5;
const JUMP_M = 400.0;

// --- CLI ---

/** Print CLI usage on STDERR. */
function cli_help(): void
{
    $text = <<<'HELP'
Usage:
  php analyze_i1_ss.php --in=C:\path\i1.json
  php analyze_i1_ss.php --in=C:\path\i1.json --out=C:\path\i2.json
  php analyze_i1_ss.php --self-test
  php analyze_i1_ss.php --help

Options:
  --in=       Input I1-SS JSON file (required unless --self-test or --help)
  --out=      Write I2 JSON to file; one status line on STDERR
  --verbose   Include optional debug object in each I2 result
  --self-test Run built-in fixture checks
  --help      Show this message
HELP;
    fwrite(STDERR, $text . "\n");
}

// --- geometry ---

/** Earth radius in meters (WGS84 mean). */
function earth_radius_m(): float
{
    return 6371008.8;
}

/**
 * Distance in meters between two WGS84 points (equirectangular approximation).
 * Relative error vs. haversine < 1e-5 for distances up to a few 100 km; ~4x cheaper.
 */
function distance_m(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $mPerDeg = earth_radius_m() * (M_PI / 180.0);
    $dLng = $lng2 - $lng1;
    if ($dLng > 180.0) {
        $dLng -= 360.0;
    } elseif ($dLng < -180.0) {
        $dLng += 360.0;
    }
    $dx = $dLng * cos(deg2rad(($lat1 + $lat2) / 2.0)) * $mPerDeg;
    $dy = ($lat2 - $lat1) * $mPerDeg;

    return sqrt($dx * $dx + $dy * $dy);
}

/**
 * Axis-aligned bounding box extent in meters (max of N–S and E–W span).
 *
 * @param list<array{t: int, lat: float, lng: float}> $points
 */
function bbox_extent_m(array $points): float
{
    if ($points === []) {
        return 0.0;
    }
    $minLat = $maxLat = $points[0]['lat'];
    $minLng = $maxLng = $points[0]['lng'];
    foreach ($points as $p) {
        if ($p['lat'] < $minLat) {
            $minLat = $p['lat'];
        } elseif ($p['lat'] > $maxLat) {
            $maxLat = $p['lat'];
        }
        if ($p['lng'] < $minLng) {
            $minLng = $p['lng'];
        } elseif ($p['lng'] > $maxLng) {
            $maxLng = $p['lng'];
        }
    }
    $centerLat = ($minLat + $maxLat) / 2.0;
    $centerLng = ($minLng + $maxLng) / 2.0;
    $ns = distance_m($minLat, $centerLng, $maxLat, $centerLng);
    $ew = distance_m($centerLat, $minLng, $centerLat, $maxLng);

    return max($ns, $ew);
}

/**
 * @param list<array{t: int, lat: float, lng: float}> $points
 * @return list<array{t: int, lat: float, lng: float}>
 */
function points_in_time_range(array $points, int $rangeStart, int $rangeEnd): array
{
    $out = [];
    foreach ($points as $p) {
        if ($p['t'] >= $rangeStart && $p['t'] <= $rangeEnd) {
            $out[] = $p;
        }
    }

    return $out;
}

// --- I1 validate / load ---

/**
 * Validate and normalize one I1-SS package.
 *
 * @throws InvalidArgumentException
 */
function validate_i1_ss(mixed $pkg): array
{
    if (!is_array($pkg)) {
        throw new InvalidArgumentException('I1 package must be a JSON object.');
    }
    $i1Version = $pkg['i1_version'] ?? null;
    if ($i1Version !== '2.0' && $i1Version !== '2.1') {
        throw new InvalidArgumentException('Invalid or missing i1_version (expected "2.0" or "2.1").');
    }
    if (($pkg['pipeline'] ?? null) !== 'ss') {
        throw new InvalidArgumentException('Invalid or missing pipeline (expected "ss").');
    }
    if (!isset($pkg['session_id']) || !is_string($pkg['session_id']) || $pkg['session_id'] === '') {
        throw new InvalidArgumentException('Missing or invalid session_id.');
    }
    if (!isset($pkg['window']) || !is_array($pkg['window'])) {
        throw new InvalidArgumentException('Missing window object.');
    }
    $endUnix = $pkg['window']['end_unix'] ?? null;
    $durationS = $pkg['window']['duration_s'] ?? null;
    if (!is_int($endUnix) && !(is_numeric($endUnix) && (int) $endUnix == $endUnix)) {
        throw new InvalidArgumentException('window.end_unix must be an integer Unix timestamp.');
    }
    if (!is_int($durationS) && !(is_numeric($durationS) && (int) $durationS == $durationS)) {
        throw new InvalidArgumentException('window.duration_s must be an integer.');
    }
    $endUnix = (int) $endUnix;
    $durationS = (int) $durationS;
    if ($durationS <= 0) {
        throw new InvalidArgumentException('window.duration_s must be positive.');
    }
    if (!array_key_exists('points', $pkg) || !is_array($pkg['points'])) {
        throw new InvalidArgumentException('Missing points array.');
    }
    $windowStart = $endUnix - $durationS;
    $prevT = null;
    $normalizedPoints = [];
    foreach ($pkg['points'] as $idx => $pt) {
        if (!is_array($pt)) {
            throw new InvalidArgumentException("Point at index {$idx} must be an object.");
        }
        foreach (['t', 'lat', 'lng'] as $key) {
            if (!array_key_exists($key, $pt)) {
                throw new InvalidArgumentException("Point at index {$idx} missing {$key}.");
            }
        }
        $t = $pt['t'];
        if (!is_int($t) && !(is_numeric($t) && (int) $t == $t)) {
            throw new InvalidArgumentException("Point at index {$idx}: t must be integer Unix seconds.");
        }
        $t = (int) $t;
        if (!is_numeric($pt['lat']) || !is_numeric($pt['lng'])) {
            throw new InvalidArgumentException("Point at index {$idx}: lat/lng must be numeric.");
        }
        if ($t < $windowStart || $t > $endUnix) {
            throw new InvalidArgumentException("Point at index {$idx}: t outside window.");
        }
        if ($prevT !== null && $t < $prevT) {
            throw new InvalidArgumentException('points must be in non-decreasing time order.');
        }
        $prevT = $t;
        $norm = [
            't' => $t,
            'lat' => (float) $pt['lat'],
            'lng' => (float) $pt['lng'],
        ];
        if (array_key_exists('alt_m', $pt) && $pt['alt_m'] !== null && is_numeric($pt['alt_m'])) {
            $norm['alt_m'] = (float) $pt['alt_m'];
        }
        if (array_key_exists('speed_kmh', $pt) && $pt['speed_kmh'] !== null && is_numeric($pt['speed_kmh'])) {
            $norm['speed_kmh'] = (float) $pt['speed_kmh'];
        }
        $normalizedPoints[] = $norm;
    }

    $normalizedImok = null;
    if (array_key_exists('imok', $pkg) && $pkg['imok'] !== null) {
        if (!is_array($pkg['imok'])) {
            throw new InvalidArgumentException('imok must be an object.');
        }
        if (!array_key_exists('t', $pkg['imok'])) {
            throw new InvalidArgumentException('imok missing t.');
        }
        $imokT = $pkg['imok']['t'];
        if (!is_int($imokT) && !(is_numeric($imokT) && (int) $imokT == $imokT)) {
            throw new InvalidArgumentException('imok.t must be integer Unix seconds.');
        }
        $normalizedImok = ['t' => (int) $imokT];
        if (array_key_exists('ok', $pkg['imok'])) {
            if (!is_bool($pkg['imok']['ok'])) {
                throw new InvalidArgumentException('imok.ok must be a JSON boolean.');
            }
            $normalizedImok['ok'] = $pkg['imok']['ok'];
        }
    }

    $out = [
        'i1_version' => $i1Version,
        'pipeline' => 'ss',
        'session_id' => $pkg['session_id'],
        'window' => ['end_unix' => $endUnix, 'duration_s' => $durationS],
        'points' => $normalizedPoints,
    ];
    if ($normalizedImok !== null) {
        $out['imok'] = $normalizedImok;
    }

    return $out;
}

/**
 * True for a JSON array (keys 0..n-1), false for a JSON object.
 * Same rule as array_is_list(), which needs PHP 8.1.
 *
 * @param array<mixed> $value
 */
function is_json_list(array $value): bool
{
    if ($value === []) {
        return true;
    }
    $i = 0;
    foreach ($value as $key => $_) {
        if ($key !== $i) {
            return false;
        }
        $i++;
    }

    return true;
}

/**
 * @return list<array<string, mixed>>
 */
function load_i1_ss(string $path): array
{
    if (!is_readable($path)) {
        throw new RuntimeException('Cannot read input file: ' . $path);
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException('Failed to read input file.');
    }
    $decoded = json_decode($raw, true);
    if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
        throw new InvalidArgumentException('Invalid JSON: ' . json_last_error_msg());
    }
    if (is_array($decoded) && is_json_list($decoded)) {
        $packages = [];
        foreach ($decoded as $item) {
            $packages[] = validate_i1_ss($item);
        }

        return $packages;
    }

    return [validate_i1_ss($decoded)];
}

function emit_json(array $results, ?string $outPath): void
{
    $json = json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('JSON encode failed: ' . json_last_error_msg());
    }
    $json .= "\n";
    if ($outPath !== null) {
        if (file_put_contents($outPath, $json) === false) {
            throw new RuntimeException('Failed to write output file.');
        }
        fwrite(STDERR, 'Wrote ' . count($results) . ' I2 object(s) to ' . $outPath . "\n");
    } else {
        echo $json;
    }
}

// --- Stage 1: movement channel (observation, not safety) ---

/** Tempo label from speed in km/h (flight / walk / still). */
function stage1_speed_label(float $speedKmh): string
{
    if ($speedKmh >= SPEED_FLIGHT_KMH) {
        return 'flight';
    }
    if ($speedKmh >= SPEED_WALK_KMH) {
        return 'walk';
    }

    return 'still';
}

/**
 * Resolve speed km/h and source for a span between two points.
 *
 * @param ?float $dist Distance p1→p2 in meters if the caller already has it (avoids recomputation).
 * @return array{speed_kmh: float, source: string}
 */
function stage1_interval_speed(array $p1, array $p2, int $dt, ?float $dist = null): array
{
    if ($dt <= 0) {
        return ['speed_kmh' => 0.0, 'source' => 'none'];
    }
    if (isset($p2['speed_kmh'])) {
        return ['speed_kmh' => (float) $p2['speed_kmh'], 'source' => 'device'];
    }
    if (isset($p1['speed_kmh'])) {
        return ['speed_kmh' => (float) $p1['speed_kmh'], 'source' => 'device'];
    }
    $dist ??= distance_m($p1['lat'], $p1['lng'], $p2['lat'], $p2['lng']);

    return ['speed_kmh' => ($dist / $dt) * 3.6, 'source' => 'implied'];
}

/**
 * Label one interior interval between two consecutive points (not trailing/leading edge).
 * Only label and jump distance are returned; speed/vs details are recomputed by stage1_trace().
 *
 * @return array{0: string, 1: ?float} [label, jump_m]
 */
function stage1_label_interval(array $p1, array $p2): array
{
    $dt = $p2['t'] - $p1['t'];
    if ($dt <= 0) {
        return ['gap', null];
    }

    $dist = distance_m($p1['lat'], $p1['lng'], $p2['lat'], $p2['lng']);
    if ($dist >= JUMP_M) {
        return ['gap', $dist];
    }

    if ($dt > GAP_INTERIOR_S) {
        return ['gap', null];
    }

    $tempo = stage1_speed_label(stage1_interval_speed($p1, $p2, $dt, $dist)['speed_kmh']);
    if ($tempo === 'flight' && isset($p1['alt_m'], $p2['alt_m'])
        && ((float) $p2['alt_m'] - (float) $p1['alt_m']) / $dt <= SINK_STRONG_MPS) {
        return ['sink_strong', null];
    }

    return [$tempo, null];
}

/**
 * @param list<array{label: string, t_start: int, t_end: int, jump_m: ?float}> $raw
 * @return list<array{label: string, t_start: int, t_end: int, jump_m: ?float}>
 */
function stage1_merge_adjacent_labels(array $raw): array
{
    $out = [];
    $k = -1;
    foreach ($raw as $seg) {
        if ($k >= 0 && $seg['label'] === $out[$k]['label']) {
            $out[$k]['t_end'] = $seg['t_end'];
            if ($seg['jump_m'] !== null) {
                $out[$k]['jump_m'] = $seg['jump_m'];
            }
        } else {
            $out[] = $seg;
            $k++;
        }
    }

    return $out;
}

function stage1_min_phase_for_label(string $label): int
{
    if ($label === 'sink_strong') {
        return MIN_SINK_PHASE_S;
    }

    return MIN_PHASE_S;
}

/**
 * Absorb interior segments shorter than min phase; trailing gap at end_unix is never absorbed.
 *
 * Single linear pass: a short segment extends its predecessor; a short leading segment
 * (no predecessor) is carried into its successor. Absorbing only ever lengthens a segment, so
 * segments already accepted never need re-checking.
 *
 * @param list<array{label: string, t_start: int, t_end: int, jump_m: ?float}> $segments
 * @return list<array{label: string, t_start: int, t_end: int, jump_m: ?float}>
 */
function stage1_enforce_min_phases(array $segments, int $endUnix): array
{
    $out = [];
    $carry = null;
    $lastIdx = count($segments) - 1;
    foreach ($segments as $i => $seg) {
        if ($carry !== null) {
            $seg['t_start'] = $carry['t_start'];
            if ($carry['jump_m'] !== null) {
                $seg['jump_m'] = $carry['jump_m'];
            }
            $carry = null;
        }
        $isTrailingGap = $seg['label'] === 'gap' && $seg['t_end'] === $endUnix;
        if ($seg['t_end'] - $seg['t_start'] >= stage1_min_phase_for_label($seg['label']) || $isTrailingGap) {
            $out[] = $seg;
        } elseif ($out !== []) {
            $k = count($out) - 1;
            $out[$k]['t_end'] = $seg['t_end'];
            if ($seg['jump_m'] !== null) {
                $out[$k]['jump_m'] = $seg['jump_m'];
            }
        } elseif ($i < $lastIdx) {
            $carry = $seg;
        } else {
            $out[] = $seg; // sole remaining segment is never absorbed
        }
    }

    return $out;
}

/**
 * Re-label compact walk phases as still (implied speed from GPS jitter without real displacement).
 *
 * @param list<array{label: string, t_start: int, t_end: int, jump_m: ?float}> $segments
 * @param list<array{t: int, lat: float, lng: float}> $points
 * @return list<array{label: string, t_start: int, t_end: int, jump_m: ?float}>
 */
function stage1_demote_compact_walk(array $segments, array $points): array
{
    foreach ($segments as &$seg) {
        if ($seg['label'] !== 'walk') {
            continue;
        }
        $segPoints = points_in_time_range($points, $seg['t_start'], $seg['t_end']);
        if (count($segPoints) < 2 || bbox_extent_m($segPoints) < WALK_MIN_EXTENT_M) {
            $seg['label'] = 'still';
        }
    }
    unset($seg);

    return stage1_merge_adjacent_labels($segments);
}

/**
 * Build raw labeled segments for the movement channel.
 *
 * @param list<array{t: int, lat: float, lng: float, alt_m?: float, speed_kmh?: float}> $points
 * @return list<array{label: string, t_start: int, t_end: int, jump_m: ?float}>
 */
function stage1_movement_segments(array $points, int $windowStart, int $endUnix): array
{
    if ($points === []) {
        return [['label' => 'gap', 't_start' => $windowStart, 't_end' => $endUnix, 'jump_m' => null]];
    }

    $raw = [];
    $firstT = $points[0]['t'];
    if ($firstT > $windowStart) {
        $raw[] = ['label' => 'gap', 't_start' => $windowStart, 't_end' => $firstT, 'jump_m' => null];
    }

    $n = count($points);
    for ($i = 0; $i < $n - 1; $i++) {
        $p1 = $points[$i];
        $p2 = $points[$i + 1];
        [$label, $jumpM] = stage1_label_interval($p1, $p2);
        $raw[] = ['label' => $label, 't_start' => $p1['t'], 't_end' => $p2['t'], 'jump_m' => $jumpM];
    }

    $lastT = $points[$n - 1]['t'];
    if ($lastT < $endUnix) {
        $raw[] = ['label' => 'gap', 't_start' => $lastT, 't_end' => $endUnix, 'jump_m' => null];
    }

    if ($raw === []) {
        $raw[] = ['label' => 'still', 't_start' => $windowStart, 't_end' => $endUnix, 'jump_m' => null];
    }

    $merged = stage1_merge_adjacent_labels($raw);
    $enforced = stage1_enforce_min_phases($merged, $endUnix);
    $merged = stage1_merge_adjacent_labels($enforced);

    return stage1_demote_compact_walk($merged, $points);
}

function stage1_median(array $values): ?float
{
    if ($values === []) {
        return null;
    }
    sort($values);
    $c = count($values);
    $mid = (int) floor($c / 2);
    if ($c % 2 === 1) {
        return $values[$mid];
    }

    return ($values[$mid - 1] + $values[$mid]) / 2.0;
}

/**
 * @param list<array{t: int, lat: float, lng: float, alt_m?: float, speed_kmh?: float}> $points
 * @param list<array{label: string, t_start: int, t_end: int}> $segments
 * @return array<string, mixed>
 */
function stage1_trace(array $points, array $segments): array
{
    $outSegments = [];
    foreach ($segments as $seg) {
        $segPoints = points_in_time_range($points, $seg['t_start'], $seg['t_end']);
        $evidence = ['n_points' => count($segPoints)];
        $speeds = [];
        $speedSources = [];
        $vsList = [];
        foreach ($segPoints as $idx => $p) {
            if (isset($p['speed_kmh'])) {
                $speeds[] = (float) $p['speed_kmh'];
                $speedSources[] = 'device';
            } elseif ($idx > 0) {
                $prev = $segPoints[$idx - 1];
                $dt = $p['t'] - $prev['t'];
                if ($dt > 0) {
                    $sp = stage1_interval_speed($prev, $p, $dt);
                    $speeds[] = $sp['speed_kmh'];
                    $speedSources[] = $sp['source'];
                }
            }
            if ($idx > 0 && isset($segPoints[$idx - 1]['alt_m'], $p['alt_m'])) {
                $dt = $p['t'] - $segPoints[$idx - 1]['t'];
                if ($dt > 0) {
                    $vsList[] = ((float) $p['alt_m'] - (float) $segPoints[$idx - 1]['alt_m']) / $dt;
                }
            }
        }
        if ($speedSources !== []) {
            $allDevice = !in_array('implied', $speedSources, true) && !in_array('none', $speedSources, true);
            $allImplied = !in_array('device', $speedSources, true);
            if ($allDevice) {
                $evidence['speed_source'] = 'device';
            } elseif ($allImplied) {
                $evidence['speed_source'] = 'implied';
            } else {
                $evidence['speed_source'] = 'implied';
            }
        } else {
            $evidence['speed_source'] = 'none';
        }
        $medSpeed = stage1_median($speeds);
        if ($medSpeed !== null) {
            $evidence['speed_kmh_median'] = round($medSpeed, 1);
        }
        $medVs = stage1_median($vsList);
        if ($medVs !== null) {
            $evidence['vs_mps_median'] = round($medVs, 1);
        }
        $ext = bbox_extent_m($segPoints);
        if ($segPoints !== [] && $ext > 0) {
            $evidence['bbox_extent_m'] = round($ext, 1);
        }
        if (isset($seg['jump_m']) && $seg['jump_m'] !== null && $seg['jump_m'] >= JUMP_M) {
            $evidence['jump_m'] = round((float) $seg['jump_m'], 1);
        }

        $outSegments[] = [
            'label' => $seg['label'],
            't_start' => $seg['t_start'],
            't_end' => $seg['t_end'],
            'duration_s' => $seg['t_end'] - $seg['t_start'],
            'evidence' => $evidence,
        ];
    }

    return [
        'version' => STAGE1_VERSION,
        'channel' => 'movement',
        'segments' => $outSegments,
    ];
}

/** STDERR summary for Stage 1 movement segments. */
function stage1_print_verbose(array $i1, array $segments): void
{
    $endUnix = $i1['window']['end_unix'];
    $durationS = $i1['window']['duration_s'];
    fwrite(STDERR, sprintf(
        "session_id=%s  i1=%s  window=%ds\n",
        $i1['session_id'],
        $i1['i1_version'],
        $durationS
    ));
    $parts = [];
    foreach ($segments as $seg) {
        $dur = $seg['t_end'] - $seg['t_start'];
        $parts[] = $seg['label'] . ' ' . $dur . 's';
    }
    fwrite(STDERR, 'movement: ' . implode(' | ', $parts) . "\n");
}

// --- Stage 2: I2 from Stage 1 movement segments (concept §8) ---

/** Active movement labels used for last_active (not still/gap). */
function stage2_is_active_label(string $label): bool
{
    return $label === 'flight' || $label === 'walk' || $label === 'sink_strong';
}

/**
 * Apply §8.1–8.2 to Stage-1 segments; returns decision inputs (does not alter Stage 1 trace).
 *
 * @param list<array{label: string, t_start: int, t_end: int}> $segments
 * @return array{
 *   ignored_trailing_gap: bool,
 *   inactive_tail_empty: bool,
 *   last_active: ?string,
 *   tail_end_label: ?string,
 *   imok_in_tail: bool
 * }
 */
/**
 * §8.1: ignore technical trailing gap at end of window for Stage 2 only (segment duration <= 60s).
 *
 * @param list<array{label: string, t_start: int, t_end: int}> $segments
 */
function stage2_strip_trailing_upload_gap(array $segments, int $endUnix): array
{
    if ($segments === []) {
        return [false, $segments];
    }
    $last = $segments[count($segments) - 1];
    if ($last['label'] !== 'gap' || $last['t_end'] !== $endUnix) {
        return [false, $segments];
    }
    $dur = $last['t_end'] - $last['t_start'];
    if ($dur <= STAGE2_TRAILING_GAP_IGNORE_S) {
        $segments = array_slice($segments, 0, -1);

        return [true, $segments];
    }

    return [false, $segments];
}

function stage2_analyze_segments(array $segments, int $endUnix, ?int $imokT): array
{
    [$ignoredTrailingGap, $work] = stage2_strip_trailing_upload_gap($segments, $endUnix);

    $tailEndLabel = null;
    $tailStart = null;
    if ($work !== []) {
        $tailEndLabel = $work[count($work) - 1]['label'];
        if ($tailEndLabel === 'still' || $tailEndLabel === 'gap') {
            $tailStart = $work[count($work) - 1]['t_start'];
            for ($i = count($work) - 2; $i >= 0; $i--) {
                $lab = $work[$i]['label'];
                if ($lab === 'still' || $lab === 'gap') {
                    $tailStart = $work[$i]['t_start'];
                } else {
                    break;
                }
            }
        }
    }

    $inactiveTailEmpty = $tailStart === null;
    $lastActive = null;
    foreach ($work as $seg) {
        if ($tailStart !== null && $seg['t_start'] >= $tailStart) {
            break;
        }
        if (stage2_is_active_label($seg['label'])) {
            $lastActive = $seg['label'];
        }
    }

    $imokInTail = false;
    if ($imokT !== null && $tailStart !== null && $imokT >= $tailStart && $imokT <= $endUnix) {
        $imokInTail = true;
    }

    return [
        'ignored_trailing_gap' => $ignoredTrailingGap,
        'inactive_tail_empty' => $inactiveTailEmpty,
        'last_active' => $lastActive,
        'tail_end_label' => $inactiveTailEmpty ? null : $tailEndLabel,
        'imok_in_tail' => $imokInTail,
    ];
}

/**
 * @param array{
 *   ignored_trailing_gap: bool,
 *   inactive_tail_empty: bool,
 *   last_active: ?string,
 *   tail_end_label: ?string,
 *   imok_in_tail: bool,
 *   imok_notok: bool
 * } $ctx
 * @return array{level: string, indicators: list<string>, modifiers: list<string>, uncertainty: string, action_class: string}
 */
function stage2_gps_decision(array $ctx): array
{
    if ($ctx['inactive_tail_empty']) {
        return [
            'level' => 'normal',
            'indicators' => ['movement'],
            'modifiers' => [],
            'uncertainty' => 'low',
            'action_class' => 'none',
        ];
    }

    $tailEnd = $ctx['tail_end_label'];
    $lastActive = $ctx['last_active'];

    if ($lastActive === null) {
        if ($tailEnd === 'gap') {
            return [
                'level' => 'watch',
                'indicators' => ['no_data'],
                'modifiers' => [],
                'uncertainty' => 'high',
                'action_class' => 'review',
            ];
        }

        return [
            'level' => 'watch',
            'indicators' => ['standstill'],
            'modifiers' => [],
            'uncertainty' => 'high',
            'action_class' => 'review',
        ];
    }

    if ($lastActive === 'walk') {
        return [
            'level' => 'normal',
            'indicators' => ['movement'],
            'modifiers' => [],
            'uncertainty' => 'low',
            'action_class' => 'none',
        ];
    }

    if ($lastActive === 'sink_strong') {
        if ($tailEnd === 'still') {
            return [
                'level' => 'critical_suspect',
                'indicators' => ['standstill'],
                'modifiers' => [],
                'uncertainty' => 'medium',
                'action_class' => 'escalate',
            ];
        }

        return [
            'level' => 'critical_suspect',
            'indicators' => ['no_data'],
            'modifiers' => [],
            'uncertainty' => 'medium',
            'action_class' => 'escalate',
        ];
    }

    if ($tailEnd === 'still') {
        return [
            'level' => 'watch',
            'indicators' => ['standstill'],
            'modifiers' => [],
            'uncertainty' => 'high',
            'action_class' => 'review',
        ];
    }

    return [
        'level' => 'watch',
        'indicators' => ['no_data'],
        'modifiers' => [],
        'uncertainty' => 'high',
        'action_class' => 'review',
    ];
}

/**
 * @param array{
 *   ignored_trailing_gap: bool,
 *   inactive_tail_empty: bool,
 *   last_active: ?string,
 *   tail_end_label: ?string,
 *   imok_in_tail: bool,
 *   imok_notok: bool
 * } $ctx
 * @return array{level: string, indicators: list<string>, modifiers: list<string>, uncertainty: string, action_class: string}
 */
function stage2_decide(array $ctx): array
{
    if ($ctx['imok_notok']) {
        $gps = stage2_gps_decision($ctx);

        return [
            'level' => 'critical_suspect',
            'indicators' => $gps['indicators'],
            'modifiers' => ['notok'],
            'uncertainty' => 'low',
            'action_class' => 'escalate',
        ];
    }

    if ($ctx['inactive_tail_empty']) {
        return [
            'level' => 'normal',
            'indicators' => ['movement'],
            'modifiers' => [],
            'uncertainty' => 'low',
            'action_class' => 'none',
        ];
    }

    if ($ctx['imok_in_tail']) {
        return [
            'level' => 'normal',
            'indicators' => ['movement'],
            'modifiers' => ['imok'],
            'uncertainty' => 'low',
            'action_class' => 'none',
        ];
    }

    return stage2_gps_decision($ctx);
}

/**
 * @param list<array{label: string, t_start: int, t_end: int}> $segments Stage 1 segments (unchanged)
 * @return array{i2: array<string, mixed>, stage2_debug: array<string, mixed>}
 */
function i2_from_stage1(array $i1, array $segments): array
{
    $endUnix = $i1['window']['end_unix'];
    $durationS = $i1['window']['duration_s'];
    $imokT = isset($i1['imok']['t']) ? (int) $i1['imok']['t'] : null;
    $imokNotok = isset($i1['imok']) && ($i1['imok']['ok'] ?? true) === false;

    $ctx = stage2_analyze_segments($segments, $endUnix, $imokT);
    $ctx['imok_notok'] = $imokNotok;
    $decision = stage2_decide($ctx);

    $i2 = [
        'i2_version' => '0.1',
        'pipeline' => 'ss',
        'algo_version' => ALGO_VERSION,
        'session_id' => $i1['session_id'],
        'window' => [
            'end_unix' => $endUnix,
            'duration_s' => $durationS,
        ],
        'level' => $decision['level'],
        'indicators' => $decision['indicators'],
        'modifiers' => $decision['modifiers'],
        'uncertainty' => $decision['uncertainty'],
        'action_class' => $decision['action_class'],
    ];

    $stage2Debug = [
        'ignored_trailing_gap' => $ctx['ignored_trailing_gap'],
        'last_active' => $ctx['last_active'],
        'tail_end_label' => $ctx['tail_end_label'],
        'imok_in_tail' => $ctx['imok_in_tail'],
        'imok_notok' => $ctx['imok_notok'],
    ];

    return ['i2' => $i2, 'stage2_debug' => $stage2Debug];
}

/**
 * @return array<string, mixed> One I2 result for an I1 package
 */
function analyze_one(array $i1, bool $verbose): array
{
    $endUnix = $i1['window']['end_unix'];
    $durationS = $i1['window']['duration_s'];
    $windowStart = $endUnix - $durationS;

    $segments = stage1_movement_segments($i1['points'], $windowStart, $endUnix);
    $built = i2_from_stage1($i1, $segments);
    $i2 = $built['i2'];

    if ($verbose) {
        stage1_print_verbose($i1, $segments);
        $i2['debug'] = [
            'stage1' => stage1_trace($i1['points'], $segments),
            'stage2' => $built['stage2_debug'],
        ];
    }

    return $i2;
}

/**
 * @param list<array<string, mixed>> $i1List
 * @return list<array<string, mixed>>
 */
function analyze_packages(array $i1List, bool $verbose): array
{
    $out = [];
    foreach ($i1List as $i1) {
        $out[] = analyze_one($i1, $verbose);
    }

    return $out;
}

// --- self-test ---

/**
 * @return list<array{
 *   name: string,
 *   path: string,
 *   labels: list<string>,
 *   expect: array{
 *     level: string,
 *     indicators: list<string>,
 *     modifiers: list<string>,
 *     uncertainty: string,
 *     action_class: string
 *   }
 * }>
 */
function self_test_fixture_cases(): array
{
    $dir = __DIR__ . '/i1_ss_fixtures';
    $map = [
        'P1' => ['p1_walk_still_gap.json', ['walk', 'still', 'gap'], 'normal', ['movement'], [], 'low', 'none'],
        'P2' => ['p2_flight_still_gap.json', ['flight', 'still', 'gap'], 'watch', ['no_data'], [], 'high', 'review'],
        'P3' => ['p3_flight_sink_still_gap.json', ['flight', 'sink_strong', 'still', 'gap'], 'critical_suspect', ['no_data'], [], 'medium', 'escalate'],
        'P4' => ['p4_flight_gap.json', ['flight', 'gap'], 'watch', ['no_data'], [], 'high', 'review'],
        'P5' => ['p5_walk_gap.json', ['walk', 'gap'], 'normal', ['movement'], [], 'low', 'none'],
        'P6' => ['p6_flight_sink_strong_flight.json', ['flight', 'sink_strong', 'flight'], 'watch', ['no_data'], [], 'high', 'review'],
        'P7' => ['p7_flight_only.json', ['flight'], 'watch', ['no_data'], [], 'high', 'review'],
        'P8' => ['p8_still_only.json', ['still'], 'watch', ['no_data'], [], 'high', 'review'],
        'P9' => ['p9_gap_only.json', ['gap'], 'watch', ['no_data'], [], 'high', 'review'],
        'P10' => ['p10_flight_gap_flight.json', ['flight', 'gap', 'flight'], 'normal', ['movement'], [], 'low', 'none'],
        'P11' => ['p11_thermal_circle_flight.json', ['flight'], 'watch', ['no_data'], [], 'high', 'review'],
        'P12' => ['p12_sink_strong_not_flight.json', ['sink_strong'], 'critical_suspect', ['no_data'], [], 'medium', 'escalate'],
        'P13' => ['p13_sink_strong_between_flight.json', ['flight', 'sink_strong', 'flight'], 'watch', ['no_data'], [], 'high', 'review'],
        'P14' => ['p14_no_sink_without_alt.json', ['flight'], 'watch', ['no_data'], [], 'high', 'review'],
        'P15' => ['p15_walk_headwind.json', ['walk'], 'normal', ['movement'], [], 'low', 'none'],
        'P16' => ['p16_gps_jump_gap.json', ['still', 'gap', 'still'], 'watch', ['no_data'], [], 'high', 'review'],
        'P17' => ['p17_flight_still_gap_imok_fresh.json', ['flight', 'still', 'gap'], 'normal', ['movement'], ['imok'], 'low', 'none'],
        'P18' => ['p18_flight_still_gap_imok_stale.json', ['flight', 'still', 'gap'], 'watch', ['no_data'], [], 'high', 'review'],
        'P19' => ['p19_flight_sink_still_gap_imok_notok_fresh.json', ['flight', 'sink_strong', 'still', 'gap'], 'critical_suspect', ['no_data'], ['notok'], 'low', 'escalate'],
        'P20' => ['p20_flight_sink_still_gap_imok_notok_stale.json', ['flight', 'sink_strong', 'still', 'gap'], 'critical_suspect', ['no_data'], ['notok'], 'low', 'escalate'],
        'P21' => ['p21_flight_still_gap_imok_notok.json', ['flight', 'still', 'gap'], 'critical_suspect', ['no_data'], ['notok'], 'low', 'escalate'],
        'P22' => ['p22_walk_still_gap_imok_notok.json', ['walk', 'still', 'gap'], 'critical_suspect', ['movement'], ['notok'], 'low', 'escalate'],
    ];
    $list = [];
    foreach ($map as $name => [$file, $labels, $level, $indicators, $modifiers, $uncertainty, $actionClass]) {
        $list[] = [
            'name' => $name,
            'path' => $dir . '/' . $file,
            'labels' => $labels,
            'expect' => [
                'level' => $level,
                'indicators' => $indicators,
                'modifiers' => $modifiers,
                'uncertainty' => $uncertainty,
                'action_class' => $actionClass,
            ],
        ];
    }

    return $list;
}

/**
 * @param array<string, mixed> $got
 * @param array<string, mixed> $expect
 */
function self_test_i2_matches(array $got, array $expect): bool
{
    if (($got['algo_version'] ?? null) !== ALGO_VERSION) {
        return false;
    }
    if (($got['i2_version'] ?? null) !== '0.1') {
        return false;
    }
    foreach (['level', 'uncertainty', 'action_class'] as $key) {
        if (($got[$key] ?? null) !== $expect[$key]) {
            return false;
        }
    }
    if (($got['indicators'] ?? null) !== $expect['indicators']) {
        return false;
    }
    if (($got['modifiers'] ?? null) !== $expect['modifiers']) {
        return false;
    }

    return true;
}

/**
 * Compare segment labels; trailing gap at end is optional if not listed in expected.
 *
 * @param list<string> $got
 * @param list<string> $expect
 */
function self_test_labels_match(array $got, array $expect): bool
{
    if ($got === $expect) {
        return true;
    }
    if (count($got) === count($expect) + 1 && end($got) === 'gap') {
        $trim = array_slice($got, 0, -1);

        return $trim === $expect;
    }
    if (count($expect) === count($got) + 1 && end($expect) === 'gap') {
        $trim = array_slice($expect, 0, -1);

        return $got === $trim;
    }

    return false;
}

function self_test(): int
{
    $a7Path = __DIR__ . '/i1_ss_fixtures/a7_single_object.json';
    if (!is_readable($a7Path)) {
        fwrite(STDERR, "A7 failed: missing fixture {$a7Path}\n");
        return 1;
    }
    $raw = file_get_contents($a7Path);
    $decoded = json_decode($raw ?: '', true);
    if (!is_array($decoded) || is_json_list($decoded)) {
        fwrite(STDERR, "A7 failed: fixture must be a single I1 object, not an array\n");
        return 1;
    }
    try {
        $i1List = load_i1_ss($a7Path);
        if (count($i1List) !== 1) {
            fwrite(STDERR, 'A7 failed: load expected 1 package, got ' . count($i1List) . "\n");
            return 1;
        }
        $results = analyze_packages($i1List, false);
        if (count($results) !== 1) {
            fwrite(STDERR, 'A7 failed: expected I2 array length 1, got ' . count($results) . "\n");
            return 1;
        }
    } catch (Throwable $ex) {
        fwrite(STDERR, 'A7 failed: ' . $ex->getMessage() . "\n");
        return 1;
    }

    foreach (self_test_fixture_cases() as $case) {
        if (!is_readable($case['path'])) {
            fwrite(STDERR, $case['name'] . ' failed: missing fixture ' . $case['path'] . "\n");
            return 1;
        }
        try {
            $i1List = load_i1_ss($case['path']);
            $results = analyze_packages($i1List, true);
            if (count($results) !== 1) {
                fwrite(STDERR, $case['name'] . ' failed: expected 1 I2, got ' . count($results) . "\n");
                return 1;
            }
            $r = $results[0];
            $stage1 = $r['debug']['stage1'] ?? null;
            if (!is_array($stage1) || !isset($stage1['segments'])) {
                fwrite(STDERR, $case['name'] . " failed: missing debug.stage1\n");
                return 1;
            }
            $labels = [];
            foreach ($stage1['segments'] as $seg) {
                $labels[] = $seg['label'];
            }
            if (!self_test_labels_match($labels, $case['labels'])) {
                fwrite(STDERR, $case['name'] . ' Stage1 failed: expected labels ' . json_encode($case['labels'])
                    . '; got ' . json_encode($labels) . "\n");
                return 1;
            }
            if (!self_test_i2_matches($r, $case['expect'])) {
                $e = $case['expect'];
                fwrite(STDERR, $case['name'] . ' Stage2 failed: expected level=' . $e['level']
                    . ' indicators=' . json_encode($e['indicators'])
                    . ' modifiers=' . json_encode($e['modifiers'])
                    . ' uncertainty=' . $e['uncertainty']
                    . ' action_class=' . $e['action_class']
                    . ' algo_version=' . ALGO_VERSION
                    . '; got level=' . ($r['level'] ?? '')
                    . ' indicators=' . json_encode($r['indicators'] ?? null)
                    . ' modifiers=' . json_encode($r['modifiers'] ?? null)
                    . ' uncertainty=' . ($r['uncertainty'] ?? '')
                    . ' action_class=' . ($r['action_class'] ?? '')
                    . ' algo_version=' . ($r['algo_version'] ?? '') . "\n");
                return 1;
            }
        } catch (Throwable $ex) {
            fwrite(STDERR, $case['name'] . ' failed: ' . $ex->getMessage() . "\n");
            return 1;
        }
    }

    try {
        $p2 = load_i1_ss(__DIR__ . '/i1_ss_fixtures/p2_flight_still_gap.json')[0];
        if (array_key_exists('imok', $p2)) {
            fwrite(STDERR, "P2 failed: imok must be omitted when Data has no statement\n");
            return 1;
        }
        $p17 = load_i1_ss(__DIR__ . '/i1_ss_fixtures/p17_flight_still_gap_imok_fresh.json')[0];
        if (($p17['imok']['t'] ?? null) !== 1710000500) {
            fwrite(STDERR, "P17 failed: expected imok.t=1710000500\n");
            return 1;
        }
        $p18 = load_i1_ss(__DIR__ . '/i1_ss_fixtures/p18_flight_still_gap_imok_stale.json')[0];
        if (($p18['imok']['t'] ?? null) !== 1709994000) {
            fwrite(STDERR, "P18 failed: expected imok.t=1709994000\n");
            return 1;
        }
        if (array_key_exists('ok', $p17['imok'] ?? [])) {
            fwrite(STDERR, "P17 failed: imok must omit ok key\n");
            return 1;
        }
        $p19 = load_i1_ss(__DIR__ . '/i1_ss_fixtures/p19_flight_sink_still_gap_imok_notok_fresh.json')[0];
        if (($p19['i1_version'] ?? null) !== '2.1') {
            fwrite(STDERR, "P19 failed: expected i1_version=2.1\n");
            return 1;
        }
        if (($p19['imok']['ok'] ?? null) !== false) {
            fwrite(STDERR, "P19 failed: expected imok.ok=false\n");
            return 1;
        }
        $p19okTrue = validate_i1_ss([
            'i1_version' => '2.1',
            'pipeline' => 'ss',
            'session_id' => 'self-test-imok-ok-true',
            'window' => ['end_unix' => 1710000600, 'duration_s' => 300],
            'points' => [['t' => 1710000500, 'lat' => 46.82, 'lng' => 8.4]],
            'imok' => ['t' => 1710000500, 'ok' => true],
        ]);
        $p19omit = validate_i1_ss([
            'i1_version' => '2.1',
            'pipeline' => 'ss',
            'session_id' => 'self-test-imok-omit',
            'window' => ['end_unix' => 1710000600, 'duration_s' => 300],
            'points' => [['t' => 1710000500, 'lat' => 46.82, 'lng' => 8.4]],
            'imok' => ['t' => 1710000500],
        ]);
        if (array_key_exists('ok', $p19omit['imok']) || ($p19okTrue['imok']['ok'] ?? null) !== true) {
            fwrite(STDERR, "imok ok=true/omit pass-through failed\n");
            return 1;
        }
        try {
            validate_i1_ss([
                'i1_version' => '2.1',
                'pipeline' => 'ss',
                'session_id' => 'x',
                'window' => ['end_unix' => 100, 'duration_s' => 50],
                'points' => [['t' => 80, 'lat' => 1.0, 'lng' => 2.0]],
                'imok' => ['t' => 90, 'ok' => 0],
            ]);
            fwrite(STDERR, "imok.ok invalid type must reject\n");
            return 1;
        } catch (InvalidArgumentException $ex) {
            // expected
        }
    } catch (Throwable $ex) {
        fwrite(STDERR, 'imok pass-through failed: ' . $ex->getMessage() . "\n");
        return 1;
    }

    // Inline: short still between two walk runs is absorbed then re-merged to one walk phase.
    try {
        $endUnix = 170;
        $durationS = 70;
        $windowStart = $endUnix - $durationS;
        $baseLat = 47.0;
        $baseLng = 8.0;
        $points = [];
        for ($t = $windowStart; $t <= $endUnix; $t += 5) {
            $speed = 4.0;
            if ($t > 130 && $t <= 140) {
                $speed = 0.0;
            }
            $points[] = [
                't' => $t,
                'lat' => $baseLat + ($t - $windowStart) * 0.00001,
                'lng' => $baseLng,
                'speed_kmh' => $speed,
            ];
        }
        $i1WalkStillWalk = [
            'i1_version' => '2.0',
            'pipeline' => 'ss',
            'session_id' => 'self-test-walk-still-walk',
            'window' => ['end_unix' => $endUnix, 'duration_s' => $durationS],
            'points' => $points,
        ];
        $i1WalkStillWalk = validate_i1_ss($i1WalkStillWalk);
        $results = analyze_packages([$i1WalkStillWalk], true);
        $stage1 = $results[0]['debug']['stage1'] ?? null;
        if (!is_array($stage1) || !isset($stage1['segments'])) {
            fwrite(STDERR, "walk-still-walk merge failed: missing debug.stage1\n");
            return 1;
        }
        $labels = [];
        foreach ($stage1['segments'] as $seg) {
            $labels[] = $seg['label'];
        }
        for ($i = 1; $i < count($labels); $i++) {
            if ($labels[$i] === $labels[$i - 1]) {
                fwrite(STDERR, 'walk-still-walk merge failed: consecutive identical labels '
                    . json_encode($labels) . "\n");
                return 1;
            }
        }
        if (!self_test_labels_match($labels, ['walk'])) {
            fwrite(STDERR, 'walk-still-walk merge failed: expected single walk phase; got labels '
                . json_encode($labels) . "\n");
            return 1;
        }
    } catch (Throwable $ex) {
        fwrite(STDERR, 'walk-still-walk merge failed: ' . $ex->getMessage() . "\n");
        return 1;
    }

    fwrite(STDERR, "self-test ok\n");
    return 0;
}

// --- CLI entry ---

if (!defined('ANALYZE_I1_SS_AS_LIB')) {

$inPath = null;
$outPath = null;
$selfTest = false;
$verbose = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        cli_help();
        exit(0);
    }
    if ($arg === '--self-test') {
        $selfTest = true;
        continue;
    }
    if ($arg === '--verbose') {
        $verbose = true;
        continue;
    }
    if ($arg === '--in' || $arg === '--out') {
        fwrite(STDERR, "Missing value for option: {$arg}\n");
        exit(1);
    }
    if (str_starts_with($arg, '--in=')) {
        if ($inPath !== null) {
            fwrite(STDERR, "Duplicate option: --in\n");
            exit(1);
        }
        $inPath = substr($arg, strlen('--in='));
        if ($inPath === '') {
            fwrite(STDERR, "--in requires a file path.\n");
            exit(1);
        }
        continue;
    }
    if (str_starts_with($arg, '--out=')) {
        $outPath = substr($arg, strlen('--out='));
        if ($outPath === '') {
            fwrite(STDERR, "--out requires a file path.\n");
            exit(1);
        }
        continue;
    }
    if (str_starts_with($arg, '--')) {
        fwrite(STDERR, "Unknown option: {$arg}\n");
        exit(1);
    }
    fwrite(STDERR, "Unexpected argument: {$arg}\n");
    exit(1);
}

if ($selfTest) {
    exit(self_test());
}

if ($inPath === null) {
    fwrite(STDERR, "Missing required option: --in\n");
    exit(1);
}

try {
    $i1List = load_i1_ss($inPath);
    $results = analyze_packages($i1List, $verbose);
    emit_json($results, $outPath);
    exit(0);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

} // ANALYZE_I1_SS_AS_LIB