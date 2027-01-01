<?php
// Hamlet patient/exam helpers. Filename + folder parsing for HVF data.
//
// Folder convention:
//   LASTNAME_Firstname_YYYYMMDD       (DoB at the end; no MRN in folder)
//
// Exam filename convention (PDF + XML pair, extension may be any case):
//   MRN_YYYYMMDD_HHMMSS_EYE_SERIAL_STRATEGY[_optional suffix].pdf
//
//   [0] MRN     (3 letters, e.g. "TES")
//   [1] date    YYYYMMDD
//   [2] time    HHMMSS
//   [3] eye     OD | OS | OU
//   [4] serial  device serial number (may contain spaces, e.g. "HFA 3")
//   [5] stgy    SCR (screening) | SFA (threshold)
//   [6+]        free-text suffix (optional)

function parse_folder($folderName) {
    // LAST_First_YYYYMMDD — but the surname may itself contain a space, and
    // first names occasionally contain spaces too. Anchor on the trailing
    // 8-digit DoB and split the rest on the first underscore.
    $dob = '';
    $stem = $folderName;
    if (preg_match('/^(.*)_(\d{8})$/', $folderName, $m)) {
        $stem = $m[1];
        $dob  = $m[2];
    }
    $parts = explode('_', $stem, 2);
    return [
        'last'  => $parts[0] ?? '',
        'first' => $parts[1] ?? '',
        'dob'   => $dob,
    ];
}

// Parse an exam basename by position, best-effort. The only hard
// requirement is an 8-digit date in field [1] - the one field the HFA
// is reliably not going to mangle. Everything else (time, eye, serial,
// strategy) is extracted opportunistically with sensible defaults, so a
// malformed time like "90014" (missing leading zero on the hour) or an
// unfamiliar strategy code like "GPA" or "SITA" can't silently drop a
// file from the sidebar or strip views.
function parse_exam($basename) {
    $stem = pathinfo($basename, PATHINFO_FILENAME);
    $ext  = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
    if ($ext !== 'pdf' && $ext !== 'xml') return null;

    $parts = explode('_', $stem);
    if (!isset($parts[1]) || !preg_match('/^\d{8}$/', $parts[1])) return null;

    // Time: zero-to-six digits, left-padded to HHMMSS. If the slot is
    // missing or garbage, fall back to midnight so the file still sorts
    // after earlier same-date entries rather than disappearing.
    $time = '000000';
    if (isset($parts[2]) && preg_match('/^\d{1,6}$/', $parts[2])) {
        $time = str_pad($parts[2], 6, '0', STR_PAD_LEFT);
    }

    return [
        'mrn'      => $parts[0] ?? '',
        'date'     => $parts[1],
        'time'     => $time,
        'eye'      => $parts[3] ?? '',
        'serial'   => $parts[4] ?? '',
        'strategy' => $parts[5] ?? '',
        'suffix'   => (count($parts) > 6) ? implode('_', array_slice($parts, 6)) : '',
        'stem'     => $stem,
        'ext'      => $ext,
    ];
}

// Format the human label used on exam pills / menu rows.
function exam_label(array $info) {
    $d = $info['date'];
    $t = $info['time'];
    $dateFmt = substr($d, 0, 4) . '-' . substr($d, 4, 2) . '-' . substr($d, 6, 2);
    $timeFmt = substr($t, 0, 2) . ':' . substr($t, 2, 2);
    return $dateFmt . ' ' . $timeFmt . ' ' . $info['eye'] . ' ' . $info['strategy'];
}

// Names in a folder (no '.' / '..'), read in one pass.
//
// PERFORMANCE: data_fs is usually an SMB share. Reading a folder's names is
// one cheap listing, but every is_dir / is_file / filemtime on a share costs
// a network round trip (~15 ms). Across thousands of patients those add up to
// tens of seconds and PHP's 30 s limit, so this file avoids per-entry checks
// wherever a name is enough.
function _folder_names($folderPath) {
    $dh = @opendir($folderPath);
    if (!$dh) return [];
    $out = [];
    while (($f = readdir($dh)) !== false) {
        if ($f !== '.' && $f !== '..') $out[] = $f;
    }
    closedir($dh);
    return $out;
}

// Case-insensitive directory listing of files matching a single extension.
function _list_ext($folderPath, $ext, ?array $names = null) {
    $out = [];
    foreach ($names ?? _folder_names($folderPath) as $f) {
        if (strtolower(pathinfo($f, PATHINFO_EXTENSION)) === $ext) {
            $out[] = $folderPath . DIRECTORY_SEPARATOR . $f;
        }
    }
    return $out;
}

// Full paths of the patient folders in $path, from one listing with no
// per-folder checks. The data folder holds only patient folders, so the
// few stray files a share can collect (Thumbs.db, desktop.ini, ...) are
// skipped by name. Hidden / system names starting with '.', '#', '~' or '$'
// (e.g. a NAS '#recycle') are skipped too. ('@' is kept: it has its own
// index button.)
function list_patient_folders($path) {
    $root = rtrim($path, "/\\");
    $out = [];
    foreach (_folder_names($root) as $name) {
        if (strpbrk($name[0], '.#~$') !== false) continue;
        if (preg_match('/\.(db|ini|lnk|txt|tmp|pdf|xml|zip|log|ds_store)$/i', $name)) continue;
        $out[] = $root . '/' . $name;
    }
    return $out;
}

// Lower-case for matching. mbstring isn't always installed (it isn't on
// ARTANIS-HPZ), so fall back to ASCII lower-casing.
function _lower($s) {
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

// When each folder in $path last changed: [name => Windows file-time ticks
// (UTC)], or null if that can't be worked out quickly. Windows reports every
// folder's date in the same listing as its name, but PHP can only ask folder
// by folder, so a short PowerShell command does the listing (about 1 s for
// ~800 folders on the NAS, against ~13 s from PHP). The folder is passed in
// an environment variable, never in the command text. Remembered for the
// rest of the request.
function _folder_dates($path) {
    static $memo = [];
    $root = rtrim($path, "/\\");
    if (array_key_exists($root, $memo)) return $memo[$root];
    $memo[$root] = null;
    if (PHP_OS_FAMILY !== 'Windows' || !function_exists('proc_open')) return null;
    $ps = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    if (!is_file($ps)) return null;
    $script = '$ErrorActionPreference="Stop";'
        . '[Console]::OutputEncoding=[Text.Encoding]::UTF8;'
        . 'Get-ChildItem -LiteralPath $env:HAMLET_DATA_DIR -Directory -Force'
        . ' | ForEach-Object { "$($_.LastWriteTimeUtc.Ticks)`t$($_.Name)" }';
    $env = getenv();
    $env['HAMLET_DATA_DIR'] = str_replace('/', '\\', $root);
    $proc = @proc_open([$ps, '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', $script],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($proc)) return null;
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0 || $out === false) return null;
    $out = preg_replace('/^\xEF\xBB\xBF/', '', $out);   // UTF-8 BOM, if any
    $dates = [];
    foreach (explode("\n", $out) as $line) {
        $line = rtrim($line, "\r");
        if (preg_match('/^(\d+)\t(.+)$/', $line, $m)) $dates[$m[2]] = (int)$m[1];
    }
    return $memo[$root] = $dates;
}

// Windows file-time ticks (100 ns since 0001-01-01 UTC) to a Unix time.
function _ticks_to_unix($ticks) {
    return intdiv($ticks - 621355968000000000, 10000000);
}

// Names of the folders in $path changed since midnight, or null if unknown.
function _folders_changed_today($path) {
    $dates = _folder_dates($path);
    if ($dates === null) return null;
    $todayStart = mktime(0, 0, 0);
    return array_keys(array_filter($dates, fn($t) => _ticks_to_unix($t) >= $todayStart));
}

// Report counts for patient folders in $path: [full path => count, or null
// when there wasn't time to count it].
//
// Counting means reading each folder, about 35 ms apiece on the share, so a
// letter page or broad search with hundreds of patients would take many
// seconds. Counts are cached with each folder's last-changed time (from
// _folder_dates, one listing), and a folder is only read again when it has
// changed. Adding a report always changes the folder's time, but some ways
// of deleting a file don't (PHP's own unlink on Windows doesn't), so each
// count also expires after 18-30 hours (staggered, so they don't all expire
// together). The count only labels the patient card; the patient page
// always reads the folder itself. The cache file is keyed by a hash of the
// folder name, so it holds no patient names.
//
// Counting stops after HAMLET_COUNT_BUDGET seconds so a page can never reach
// PHP's time limit: the remaining cards show no count this time, and the
// next visit carries on from the cache. Short lists (TODAY, most searches)
// are counted directly, which is quicker than the ~1 s listing.
const HAMLET_COUNT_BUDGET = 8.0;

function patient_report_counts($path, array $folders) {
    $counts = [];
    $dates = count($folders) > 10 ? _folder_dates($path) : null;
    $cacheFile = sys_get_temp_dir() . '/hamlet_counts_' . md5(rtrim($path, "/\\")) . '.json';
    $cache = [];
    if ($dates !== null && is_file($cacheFile)) {
        $cache = json_decode((string)@file_get_contents($cacheFile), true);
        if (!is_array($cache)) $cache = [];
    }
    $now = time();
    $stop = microtime(true) + HAMLET_COUNT_BUDGET;
    $dirty = false;
    foreach ($folders as $f) {
        $name = basename($f);
        $key = md5($name);
        $t = $dates[$name] ?? null;
        $e = $cache[$key] ?? null;
        if ($t !== null && is_array($e) && count($e) === 3 && $e[0] === $t && $now < $e[2]) {
            $counts[$f] = $e[1];
            continue;
        }
        if (microtime(true) > $stop) {
            $counts[$f] = null;
            continue;
        }
        $counts[$f] = count(list_patient_exams($f));
        if ($t !== null) {
            $cache[$key] = [$t, $counts[$f], $now + random_int(18 * 3600, 30 * 3600)];
            $dirty = true;
        }
    }
    if ($dirty) {
        // Drop folders that no longer exist, then save.
        $cache = array_intersect_key($cache, array_flip(array_map('md5', array_keys($dates))));
        @file_put_contents($cacheFile, json_encode($cache), LOCK_EX);
    }
    return $counts;
}

// Folders that contain at least one PDF whose filename date field ==
// today. Deliberately minimal - splits on '_' and checks field [1] and
// nothing else. The HFA mangles time / strategy / eye codes from one
// firmware version to the next but the date field has been stable
// forever, and gating TODAY discovery on any of the other fields has
// bitten us twice in one day already.
function today_patients($path, $today) {
    // Cache the full folder scan for 2 minutes. The scan touches every patient
    // folder and every PDF inside it — on a network share with years of data
    // this dominates page load time. Cache key includes the date so it
    // auto-expires at midnight without any explicit cleanup.
    $cacheFile = sys_get_temp_dir() . '/hamlet_today_' . $today . '_' . md5($path) . '.json';
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 120) {
        $cached = json_decode(file_get_contents($cacheFile), true);
        if (is_array($cached)) return $cached;
    }

    // Pre-filter by folder mtime: only folders the OS touched today need an
    // inner scan. On a large archive this reduces the PDF scan from O(all
    // patients) to O(today's patients), which is typically single-digits.
    $hits = [];
    $changed = _folders_changed_today($path);
    if ($changed !== null) {
        $root = rtrim($path, "/\\");
        $folders = array_map(fn($n) => $root . '/' . $n, $changed);
    } else {
        // Fallback: one date check per folder (slow on a share, fine locally).
        $todayStart = mktime(0, 0, 0);
        $folders = array_filter(list_patient_folders($path), fn($f) => @filemtime($f) >= $todayStart);
    }
    foreach ($folders as $f) {
        foreach (_list_ext($f, 'pdf') as $pdf) {
            $parts = explode('_', pathinfo($pdf, PATHINFO_FILENAME));
            if (isset($parts[1]) && $parts[1] === $today) {
                $hits[] = $f;
                break;
            }
        }
    }
    natcasesort($hits);
    $result = array_values($hits);
    @file_put_contents($cacheFile, json_encode($result), LOCK_EX);
    return $result;
}

// If $q looks like a human date, return its YYYYMMDD form. Otherwise null.
// Accepted shapes (separator may be / - or .):
//   dd?mm?yyyy  e.g. 1/1/1900, 21-11-1963, 01.01.1900
//   yyyy?mm?dd  e.g. 1963-11-21
// Folder DoBs are stored as YYYYMMDD, so converting before the substring
// search means a clinician can paste "21/11/1963" into the box and still
// land on TESTERSON_Testy_19631121.
function _maybe_date_to_ymd($q) {
    $q = trim($q);
    if (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})$#', $q, $m)) {
        $d = (int)$m[1]; $mo = (int)$m[2]; $y = (int)$m[3];
        if (checkdate($mo, $d, $y)) return sprintf('%04d%02d%02d', $y, $mo, $d);
    }
    if (preg_match('#^(\d{4})[/.\-](\d{1,2})[/.\-](\d{1,2})$#', $q, $m)) {
        $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3];
        if (checkdate($mo, $d, $y)) return sprintf('%04d%02d%02d', $y, $mo, $d);
    }
    return null;
}

// Case-insensitive substring match on the folder basename. Folder name
// includes LASTNAME, Firstname and YYYYMMDD DoB so a single substring
// search covers all three. If the query looks like a date in any common
// human form, it's first normalised to YYYYMMDD so the substring still
// matches the on-disk form.
function search_patients($path, $q) {
    $q = trim($q);
    if ($q === '') return [];
    $ymd    = _maybe_date_to_ymd($q);
    $needle = ($ymd !== null) ? $ymd : $q;
    $qLower = _lower($needle);
    $hits = [];
    foreach (list_patient_folders($path) as $f) {
        $baseL = _lower(basename($f));
        if (strpos($baseL, $qLower) !== false) {
            $hits[] = $f;
        }
    }
    natcasesort($hits);
    return $hits;
}

// Canonical sort used across the sidebar and the strip views:
//   - newest date first
//   - within a date: OD before OS before OU (clinical convention)
//   - within a date+eye: newest time first
function sort_exams_clinical(array &$exams) {
    $eyeRank = ['OD' => 0, 'OS' => 1, 'OU' => 2];
    usort($exams, function ($a, $b) use ($eyeRank) {
        if ($a['date'] !== $b['date']) return strcmp($b['date'], $a['date']);
        $ra = $eyeRank[$a['eye']] ?? 9;
        $rb = $eyeRank[$b['eye']] ?? 9;
        if ($ra !== $rb) return $ra - $rb;
        return strcmp($b['time'], $a['time']);
    });
}

// Filter + sort exams for a given presentation mode.
//   dual / all -> every exam
//   allR       -> OD only
//   allL       -> OS only
//   allO       -> OU only (binocular / unknown laterality)
function exams_for_mode(array $exams, $mode) {
    if ($mode === 'allR') $exams = array_values(array_filter($exams, function ($e) { return $e['eye'] === 'OD'; }));
    if ($mode === 'allL') $exams = array_values(array_filter($exams, function ($e) { return $e['eye'] === 'OS'; }));
    if ($mode === 'allO') $exams = array_values(array_filter($exams, function ($e) { return $e['eye'] === 'OU'; }));
    sort_exams_clinical($exams);
    return $exams;
}

// All exams in a patient folder. Sorted newest-first with OD-before-OS
// within each date, matching the strip view.
function list_patient_exams($folderPath) {
    $out = [];
    // One listing of the folder; the XML partner is looked up in it by name
    // (any case) instead of testing candidate files on the share one by one.
    $names = _folder_names($folderPath);
    $byLower = [];
    foreach ($names as $n) {
        $byLower[strtolower($n)] = $n;
    }
    foreach (_list_ext($folderPath, 'pdf', $names) as $pdfPath) {
        $base = basename($pdfPath);
        $info = parse_exam($base);
        if (!$info) continue;

        $xmlName = $byLower[strtolower($info['stem'] . '.xml')] ?? null;
        $xmlPath = $xmlName !== null ? $folderPath . DIRECTORY_SEPARATOR . $xmlName : null;

        $out[] = [
            'pdf'      => $pdfPath,
            'xml'      => $xmlPath,
            'base'     => $base,
            'xmlBase'  => $xmlPath ? basename($xmlPath) : null,
            'date'     => $info['date'],
            'time'     => $info['time'],
            'eye'      => $info['eye'],
            'strategy' => $info['strategy'],
            'serial'   => $info['serial'],
            'label'    => exam_label($info),
            'sortkey'  => $info['date'] . $info['time'],
        ];
    }
    sort_exams_clinical($out);
    return $out;
}

// Pick the OD and OS exams from the most recent visit (latest date) to
// auto-load into the dual panes.
function find_paired_exams(array $exams) {
    if (empty($exams)) return ['OD' => null, 'OS' => null];
    $latestDate = $exams[0]['date'];
    $od = null;
    $os = null;
    foreach ($exams as $ex) {
        if ($ex['date'] !== $latestDate) continue;
        if ($od === null && $ex['eye'] === 'OD') $od = $ex;
        if ($os === null && $ex['eye'] === 'OS') $os = $ex;
        if ($od && $os) break;
    }
    // Fallbacks: if only one eye on the latest date, fill the other slot
    // with the most recent exam of the missing eye from any date.
    if (!$od) {
        foreach ($exams as $ex) { if ($ex['eye'] === 'OD') { $od = $ex; break; } }
    }
    if (!$os) {
        foreach ($exams as $ex) { if ($ex['eye'] === 'OS') { $os = $ex; break; } }
    }
    return ['OD' => $od, 'OS' => $os];
}
