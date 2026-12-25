<?php
/**
 * IGC → PGSF I1-CS batch utility (example data adapter).
 *
 * This script is a reference for integrators: it reads a local .igc paragliding track,
 * converts B-records into I1-CS 2.0 packages, runs the client-side analyser in-process,
 * and prints a compact timeline (one line per sliding window). It is not part of the
 * core analysis contract; platforms normally build I1 in their own pipeline.
 *
 * Requirements: PHP 8.0+, run from the repository root (or pass paths accordingly).
 *
 * Quick start:
 *   php utilities/igc_to_pgsf_i1_cs_dump_batch.php --self-test
 *   php utilities/igc_to_pgsf_i1_cs_dump_batch.php --igc=/path/to/flight.igc
 *
 * Sliding windows are fixed: 300 s duration, 60 s step (same default as PGSF). I1 JSON
 * is not written to disk; only the tab-separated log and a summary pivot are emitted.
 *
 * Full usage, options, and output columns: run with --help, or see README.md
 * (“Try your own IGC file”).
 *
 * Level and uncertainty meanings: README.md and CONCEPT.md (I2 contract).
 *
 * @version 1.2.0
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

const IGC_I1_CS_WINDOW_DURATION_S = 300;
const IGC_I1_CS_WINDOW_STEP_S = 60;

define('ANALYZE_I1_CS_AS_LIB', true);
require __DIR__ . '/../analyze_i1_cs.php';

/** Swallow STDERR writes during in-process analyze (stage1_print_verbose). */
final class IgcDumpBatchNullStderrFilter extends php_user_filter
{
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            $consumed += $bucket->datalen;
        }

        return PSFS_FEED_ME;
    }
}

function igc_dump_batch_help(): void
{
    $text = <<<'HELP'
IGC → PGSF I1-CS batch log (example adapter). Run from the repository root.

Usage:
  php utilities/igc_to_pgsf_i1_cs_dump_batch.php --self-test
  php utilities/igc_to_pgsf_i1_cs_dump_batch.php --igc=/path/to/flight.igc
  php utilities/igc_to_pgsf_i1_cs_dump_batch.php --igc=/path/to/flight.igc --log=/path/to/out.log
  php utilities/igc_to_pgsf_i1_cs_dump_batch.php --help

Required (except --self-test / --help):
  --igc=        Path to a .igc file (GNSS B-records; HFDTE date in header if possible)

Optional:
  --log=        Write the same lines as STDOUT to this file (parent directory must exist).
                Default: i1_cs_batch_<session>.log in the same directory as the .igc file.
  --session=    session_id in each I1 package (default: igc basename without extension)

Window stepping (fixed in this utility):
  duration 300 s, step 60 s; first window ends at t0 + 300 s; then +60 s while end_unix <= last B-record time.

Output (STDOUT and --log; STDERR for errors and self-test status only):
  One tab-separated line per window:
    end_unix  level  uncertainty  indicators  modifiers  movement: <stage1 segments>
  Then a pivot block: window count plus counts per level and uncertainty.

Interpretation of level / uncertainty: see README.md and CONCEPT.md (I2). This log replays
your track as if a CS pipeline had evaluated overlapping 5-minute windows — useful for
validation and adapter design, not for automatic rescue decisions.

More context: README.md section "Try your own IGC file (example adapter)".
HELP;
    fwrite(STDERR, $text . "\n");
}

/**
 * @return list<string>
 */
function igc_read_lines(string $path): array
{
    if (!is_readable($path)) {
        throw new RuntimeException('Cannot read IGC file: ' . $path);
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new RuntimeException('Failed to read IGC file: ' . $path);
    }
    $out = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line !== '') {
            $out[] = $line;
        }
    }

    return $out;
}

/**
 * Parse HFDTE (ddmmyy) from header lines → YYYY-MM-DD UTC, or null if not found.
 *
 * @param list<string> $lines
 */
function igc_parse_flight_date(array $lines): ?string
{
    $limit = min(count($lines), 50);
    for ($i = 0; $i < $limit; $i++) {
        $entry = $lines[$i];
        if (!str_starts_with($entry, 'HFDTE')) {
            continue;
        }
        if (!preg_match('/(\d{2})(\d{2})(\d{2})/', $entry, $m)) {
            continue;
        }
        $dd = $m[1];
        $mm = $m[2];
        $yy = $m[3];
        $yyyy = '20' . $yy;
        if (!checkdate((int) $mm, (int) $dd, (int) $yyyy)) {
            throw new InvalidArgumentException('Invalid HFDTE date in IGC header.');
        }

        return $yyyy . '-' . $mm . '-' . $dd;
    }

    return null;
}

/**
 * B-record altitude: baro preferred, mean if both within 100 m, else baro/gps fallback.
 */
function igc_b_record_altitude_m(string $entry): ?int
{
    if (strlen($entry) < 35) {
        return null;
    }
    $baroAlt = (int) substr($entry, 25, 5);
    $gpsAlt = (int) substr($entry, 30, 5);
    if ($gpsAlt > 0 && $baroAlt > 0) {
        if (abs($gpsAlt - $baroAlt) < 100) {
            return (int) round(($gpsAlt + $baroAlt) / 2);
        }

        return $baroAlt;
    }
    if ($baroAlt > 0) {
        return $baroAlt;
    }
    if ($gpsAlt > 0) {
        return $gpsAlt;
    }

    return null;
}

/**
 * @return array{t: int, lat: float, lng: float, alt_m?: int}
 */
function igc_parse_b_record(string $entry, string $isoDate, int $dayOffset): array
{
    if (strlen($entry) < 35) {
        throw new InvalidArgumentException('B-record too short.');
    }
    $hh = substr($entry, 1, 2);
    $mm = substr($entry, 3, 2);
    $ss = substr($entry, 5, 2);
    $latDeg = substr($entry, 7, 2);
    $latMin = substr($entry, 9, 5);
    $lngDeg = substr($entry, 15, 3);
    $lngMin = substr($entry, 18, 5);
    if (!ctype_digit($hh . $mm . $ss . $latDeg . $latMin . $lngDeg . $lngMin)) {
        throw new InvalidArgumentException('B-record fix field is not numeric.');
    }
    $unix = strtotime("{$isoDate} {$hh}:{$mm}:{$ss} UTC");
    if ($unix === false) {
        throw new InvalidArgumentException('B-record time could not be converted to Unix timestamp.');
    }
    $unix += $dayOffset * 86400;

    $lat = (float) $latDeg + ((float) $latMin / 60000.0);
    if ($entry[14] === 'S') {
        $lat *= -1;
    }
    $lng = (float) $lngDeg + ((float) $lngMin / 60000.0);
    if ($entry[23] === 'W') {
        $lng *= -1;
    }

    $point = [
        't' => $unix,
        'lat' => $lat,
        'lng' => $lng,
    ];
    $altM = igc_b_record_altitude_m($entry);
    if ($altM !== null && $altM > 0) {
        $point['alt_m'] = $altM;
    }

    return $point;
}

/**
 * @param list<string> $lines
 * @return list<array{t: int, lat: float, lng: float, alt_m?: int}>
 */
function igc_parse_points(array $lines): array
{
    $isoDate = igc_parse_flight_date($lines);
    if ($isoDate === null) {
        throw new InvalidArgumentException('No HFDTE flight date found in IGC header (first 50 lines).');
    }

    $points = [];
    $dayOffset = 0;
    $prevUnix = null;

    foreach ($lines as $line) {
        if (!str_starts_with($line, 'B') || strlen($line) < 7) {
            continue;
        }
        try {
            $point = igc_parse_b_record($line, $isoDate, $dayOffset);
        } catch (InvalidArgumentException) {
            continue;
        }
        if ($prevUnix !== null && $point['t'] < $prevUnix) {
            $dayOffset++;
            try {
                $point = igc_parse_b_record($line, $isoDate, $dayOffset);
            } catch (InvalidArgumentException) {
                continue;
            }
        }
        $prevUnix = $point['t'];
        $points[] = $point;
    }

    if ($points === []) {
        throw new InvalidArgumentException('No valid B-records found in IGC file.');
    }

    usort($points, static fn (array $a, array $b): int => $a['t'] <=> $b['t']);

    return $points;
}

/**
 * @return list<int>
 */
function igc_dump_batch_window_ends(int $fromUnix, int $toUnix, int $durationS, int $stepS): array
{
    $first = $fromUnix + $durationS;
    if ($first > $toUnix) {
        throw new InvalidArgumentException(
            'Flight too short for one window (first window end = t0 + '
            . $durationS . ' exceeds last B-record time).'
        );
    }
    $ends = [];
    for ($endUnix = $first; $endUnix <= $toUnix; $endUnix += $stepS) {
        $ends[] = $endUnix;
    }

    return $ends;
}

/**
 * @param list<array{t: int, lat: float, lng: float, alt_m?: int}> $allPoints sorted by t
 * @return array<string, mixed>
 */
function igc_dump_batch_build_i1(string $sessionId, int $endUnix, int $durationS, array $allPoints): array
{
    $windowStart = $endUnix - $durationS;
    $points = [];
    foreach ($allPoints as $p) {
        $t = $p['t'];
        if ($t >= $windowStart && $t <= $endUnix) {
            $points[] = $p;
        }
    }

    return [
        'i1_version' => '2.0',
        'pipeline' => 'cs',
        'session_id' => $sessionId,
        'window' => [
            'end_unix' => $endUnix,
            'duration_s' => $durationS,
        ],
        'points' => $points,
    ];
}

/**
 * @param list<array{label: string, t_start: int, t_end: int}> $segments
 */
function igc_dump_batch_movement_suffix(array $segments): string
{
    $parts = [];
    foreach ($segments as $seg) {
        $dur = (int) ($seg['t_end'] - $seg['t_start']);
        $parts[] = $seg['label'] . ' ' . $dur . 's';
    }

    return 'movement: ' . implode(' | ', $parts);
}

/**
 * @param array<string, mixed> $i2
 */
function igc_dump_batch_format_line(int $endUnix, array $i2): string
{
    $level = isset($i2['level']) && is_string($i2['level']) ? $i2['level'] : '';
    $uncertainty = isset($i2['uncertainty']) && is_string($i2['uncertainty']) ? $i2['uncertainty'] : '';
    $indicators = $i2['indicators'] ?? [];
    $modifiers = $i2['modifiers'] ?? [];
    $indStr = is_array($indicators) ? implode(',', $indicators) : '';
    $modStr = (is_array($modifiers) && $modifiers !== []) ? implode(',', $modifiers) : '-';

    $segments = [];
    if (isset($i2['debug']['stage1']['segments']) && is_array($i2['debug']['stage1']['segments'])) {
        $segments = $i2['debug']['stage1']['segments'];
    }

    return $endUnix . "\t" . $level . "\t" . $uncertainty . "\t" . $indStr . "\t" . $modStr
        . "\t" . igc_dump_batch_movement_suffix($segments);
}

/**
 * @param list<array{level: string, uncertainty: string}> $rows
 * @return list<string>
 */
function igc_dump_batch_pivot_lines(int $windowCount, array $rows): array
{
    $levels = ['normal' => 0, 'watch' => 0, 'warning' => 0, 'critical_suspect' => 0];
    $unc = ['low' => 0, 'medium' => 0, 'high' => 0];
    foreach ($rows as $row) {
        $lv = $row['level'];
        if (array_key_exists($lv, $levels)) {
            $levels[$lv]++;
        }
        $u = $row['uncertainty'];
        if (array_key_exists($u, $unc)) {
            $unc[$u]++;
        }
    }

    $out = ['windows: ' . $windowCount, 'level:'];
    foreach ($levels as $name => $n) {
        $out[] = '  ' . $name . ': ' . $n;
    }
    $out[] = 'uncertainty:';
    foreach ($unc as $name => $n) {
        $out[] = '  ' . $name . ': ' . $n;
    }

    return $out;
}

function igc_dump_batch_register_stderr_filter(): void
{
    static $registered = false;
    if ($registered) {
        return;
    }
    stream_filter_register('igcdumpbatchnullstderr', IgcDumpBatchNullStderrFilter::class);
    $registered = true;
}

/**
 * @param array<string, mixed> $pkg validated I1
 * @return array<string, mixed>
 */
function igc_dump_batch_analyze_one_quiet(array $pkg): array
{
    igc_dump_batch_register_stderr_filter();
    $filter = stream_filter_append(STDERR, 'igcdumpbatchnullstderr', STREAM_FILTER_WRITE);

    try {
        return analyze_one($pkg, true);
    } finally {
        if ($filter !== false) {
            stream_filter_remove($filter);
        }
    }
}

function igc_dump_batch_safe_slug(string $sessionId): string
{
    $slug = preg_replace('/[^A-Za-z0-9._-]+/', '_', $sessionId);
    if ($slug === null || $slug === '') {
        return 'session';
    }

    return $slug;
}

/**
 * @param list<array{t: int, lat: float, lng: float, alt_m?: int}> $allPoints
 * @return array{lines: list<string>, pivot: list<string>, rows: list<array{level: string, uncertainty: string}>, window_count: int}
 */
function igc_dump_batch_run(
    string $sessionId,
    array $allPoints,
    int $durationS = IGC_I1_CS_WINDOW_DURATION_S,
    int $stepS = IGC_I1_CS_WINDOW_STEP_S
): array {
    $tFirst = $allPoints[0]['t'];
    $tLast = $allPoints[count($allPoints) - 1]['t'];
    $ends = igc_dump_batch_window_ends($tFirst, $tLast, $durationS, $stepS);

    $lines = [];
    $metaRows = [];
    foreach ($ends as $endUnix) {
        $pkg = igc_dump_batch_build_i1($sessionId, $endUnix, $durationS, $allPoints);
        $pkg = validate_i1_cs($pkg);
        foreach ($pkg['points'] as $pt) {
            if (array_key_exists('speed_kmh', $pt)) {
                throw new RuntimeException('Internal error: speed_kmh must not appear in I1 output.');
            }
        }

        $i2 = igc_dump_batch_analyze_one_quiet($pkg);
        $lines[] = igc_dump_batch_format_line($endUnix, $i2);
        $metaRows[] = [
            'level' => is_string($i2['level'] ?? null) ? $i2['level'] : '',
            'uncertainty' => is_string($i2['uncertainty'] ?? null) ? $i2['uncertainty'] : '',
        ];
    }

    return [
        'lines' => $lines,
        'pivot' => igc_dump_batch_pivot_lines(count($ends), $metaRows),
        'rows' => $metaRows,
        'window_count' => count($ends),
    ];
}

/**
 * @param resource|false $logHandle
 */
function igc_dump_batch_emit(array $result, $logHandle): void
{
    foreach ($result['lines'] as $line) {
        echo $line . "\n";
        if ($logHandle !== false) {
            fwrite($logHandle, $line . "\n");
        }
    }
    foreach ($result['pivot'] as $line) {
        echo $line . "\n";
        if ($logHandle !== false) {
            fwrite($logHandle, $line . "\n");
        }
    }
}

function igc_dump_batch_self_test_mini_igc_lines(): array
{
    $header = ['HFDTEDATE:100522,00', 'HFFXA2'];
    $lines = $header;
    $t = 12 * 3600 + 34 * 56;
    for ($i = 0; $i < 24; $i++) {
        $time = gmdate('His', $t + $i * 30);
        $latMin = str_pad((string) (38661 + $i * 10), 5, '0', STR_PAD_LEFT);
        $lngMin = str_pad((string) (38935 + $i * 10), 5, '0', STR_PAD_LEFT);
        $lines[] = 'B' . $time . '46' . $latMin . 'N007' . $lngMin . 'EA022790227799';
    }

    return $lines;
}

function igc_dump_batch_self_test(): int
{
    $miniIgc = implode("\n", igc_dump_batch_self_test_mini_igc_lines()) . "\n";

    $tmp = tempnam(sys_get_temp_dir(), 'igc_self_');
    if ($tmp === false) {
        fwrite(STDERR, "self-test failed: could not create temp file\n");
        return 1;
    }
    $igcPath = $tmp . '.igc';
    rename($tmp, $igcPath);
    file_put_contents($igcPath, $miniIgc);

    try {
        $lines = igc_read_lines($igcPath);
        $points = igc_parse_points($lines);
        if (count($points) < 5) {
            throw new RuntimeException('expected at least 5 points from mini IGC');
        }
        $result = igc_dump_batch_run('self-test-igc', $points);
        if ($result['window_count'] < 1) {
            throw new RuntimeException('expected at least 1 window');
        }
        if (count($result['lines']) !== $result['window_count']) {
            throw new RuntimeException('line/window count mismatch');
        }

        $levelSum = 0;
        foreach ($result['pivot'] as $line) {
            if (preg_match('/^  (normal|watch|warning|critical_suspect): (\d+)$/', $line, $m)) {
                $levelSum += (int) $m[2];
            }
        }
        if ($levelSum !== $result['window_count']) {
            throw new RuntimeException("pivot level counts sum {$levelSum} != windows {$result['window_count']}");
        }

        $endUnix = igc_dump_batch_window_ends(
            $points[0]['t'],
            $points[count($points) - 1]['t'],
            IGC_I1_CS_WINDOW_DURATION_S,
            IGC_I1_CS_WINDOW_STEP_S
        )[0];
        $sample = validate_i1_cs(igc_dump_batch_build_i1(
            'self-test-igc',
            $endUnix,
            IGC_I1_CS_WINDOW_DURATION_S,
            $points
        ));
        if ($sample['pipeline'] !== 'cs') {
            throw new RuntimeException('sample I1 pipeline mismatch');
        }
    } catch (Throwable $ex) {
        fwrite(STDERR, 'self-test failed: ' . $ex->getMessage() . "\n");
        return 1;
    } finally {
        @unlink($igcPath);
    }

    fwrite(STDERR, "self-test ok\n");
    return 0;
}

// --- CLI ---

if (defined('IGC_TO_PGSF_I1_CS_DUMP_BATCH_AS_LIB')) {
    return;
}

$igcPath = null;
$logPath = null;
$sessionId = null;
$selfTest = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        igc_dump_batch_help();
        exit(0);
    }
    if ($arg === '--self-test') {
        $selfTest = true;
        continue;
    }
    if ($arg === '--igc' || $arg === '--log' || $arg === '--session') {
        fwrite(STDERR, "Missing value for option: {$arg}\n");
        exit(1);
    }
    if (str_starts_with($arg, '--igc=')) {
        if ($igcPath !== null) {
            fwrite(STDERR, "Duplicate option: --igc\n");
            exit(1);
        }
        $igcPath = substr($arg, strlen('--igc='));
        if ($igcPath === '') {
            fwrite(STDERR, "--igc requires a file path.\n");
            exit(1);
        }
        continue;
    }
    if (str_starts_with($arg, '--log=')) {
        $logPath = substr($arg, strlen('--log='));
        if ($logPath === '') {
            fwrite(STDERR, "--log requires a file path.\n");
            exit(1);
        }
        continue;
    }
    if (str_starts_with($arg, '--session=')) {
        $sessionId = substr($arg, strlen('--session='));
        if ($sessionId === '') {
            fwrite(STDERR, "--session requires a non-empty string.\n");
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
    exit(igc_dump_batch_self_test());
}

if ($igcPath === null) {
    fwrite(STDERR, "Missing required option: --igc\n");
    exit(1);
}

if (!is_file($igcPath)) {
    fwrite(STDERR, 'IGC file not found: ' . $igcPath . "\n");
    exit(1);
}

if ($sessionId === null) {
    $base = basename($igcPath);
    $sessionId = pathinfo($base, PATHINFO_FILENAME);
    if ($sessionId === '') {
        $sessionId = 'igc-session';
    }
}

if ($logPath === null) {
    $parent = dirname($igcPath);
    if ($parent === '' || $parent === '.') {
        $parent = getcwd() ?: '.';
    }
    $logPath = $parent . DIRECTORY_SEPARATOR . 'i1_cs_batch_' . igc_dump_batch_safe_slug($sessionId) . '.log';
}

$logDir = dirname($logPath);
if ($logDir === '' || !is_dir($logDir)) {
    fwrite(STDERR, "Log directory does not exist: {$logDir}\n");
    exit(1);
}

$logHandle = fopen($logPath, 'wb');
if ($logHandle === false) {
    fwrite(STDERR, "Failed to open log file for writing.\n");
    exit(1);
}

try {
    $igcLines = igc_read_lines($igcPath);
    $allPoints = igc_parse_points($igcLines);
    $result = igc_dump_batch_run($sessionId, $allPoints);
    igc_dump_batch_emit($result, $logHandle);

    exit(0);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} finally {
    fclose($logHandle);
}