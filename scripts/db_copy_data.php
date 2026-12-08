<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    // Maintenance scripts are shell-only. When the host serves PHP files
    // directly (not only through index.php) a web request reached these and got
    // a half-run migration or an environment report. Answer like a missing page.
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found.\n";
    exit;
}
/**
 * Copy every row of the public schema from one Postgres database to another.
 *
 * Used when the store moves to a Supabase project in a closer region: the new
 * project is provisioned with `php database/migrate.php` (same schema the code
 * expects) and this script then moves the data across in foreign-key order and
 * fixes every sequence, so nothing has to be re-entered by hand.
 *
 * Usage:
 *   SOURCE_DSN='postgresql://...' TARGET_DSN='postgresql://...' php scripts/db_copy_data.php
 *   SOURCE_DSN='postgresql://...' php scripts/db_copy_data.php --dry-run
 */

$opts = getopt('', ['dry-run', 'truncate', 'batch::']);
$dry = isset($opts['dry-run']);
$truncate = isset($opts['truncate']);
$batch = max(1, (int)($opts['batch'] ?? 200));

$sourceDsn = (string)(getenv('SOURCE_DSN') ?: '');
$targetDsn = (string)(getenv('TARGET_DSN') ?: '');
if ($sourceDsn === '') {
    fwrite(STDERR, "SOURCE_DSN is required.\n");
    exit(2);
}
if (!$dry && $targetDsn === '') {
    fwrite(STDERR, "TARGET_DSN is required unless --dry-run is used.\n");
    exit(2);
}

/** @return array{0:string,1:string,2:string} [dsn,user,password] */
function parseDsn(string $url): array
{
    $p = parse_url($url);
    if (!is_array($p) || empty($p['host'])) {
        fwrite(STDERR, "Bad DSN: expected postgresql://user:pass@host:port/database\n");
        exit(2);
    }
    $user = rawurldecode((string)($p['user'] ?? ''));
    $pass = rawurldecode((string)($p['pass'] ?? ''));
    parse_str((string)($p['query'] ?? ''), $q);
    $ssl = (string)($q['sslmode'] ?? 'require');
    $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $p['host'], (int)($p['port'] ?? 5432), ltrim((string)($p['path'] ?? '/postgres'), '/'), $ssl);
    return [$dsn, $user, $pass];
}

function connect(string $url): PDO
{
    [$dsn, $user, $pass] = parseDsn($url);
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => true,
        PDO::ATTR_TIMEOUT => 15,
    ]);
    return $pdo;
}

function tables(PDO $pdo): array
{
    $rows = $pdo->query("SELECT table_name FROM information_schema.tables
        WHERE table_schema='public' AND table_type='BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_map('strval', $rows));
}

/** @return array<string,string[]> child => parents */
function foreignKeys(PDO $pdo): array
{
    $sql = "SELECT c.conrelid::regclass::text AS child, c.confrelid::regclass::text AS parent
            FROM pg_constraint c
            JOIN pg_class t ON t.oid = c.conrelid
            JOIN pg_namespace n ON n.oid = t.relnamespace
            WHERE c.contype='f' AND n.nspname='public'";
    $out = [];
    foreach ($pdo->query($sql) as $r) {
        $child = trim((string)$r['child'], '"');
        $parent = trim((string)$r['parent'], '"');
        if ($child !== $parent) { $out[$child][] = $parent; }
    }
    return $out;
}

/** Topological order; cycles fall back to alphabetical order. */
function order(array $all, array $fk): array
{
    $done = [];
    $visiting = [];
    $visit = static function (string $t) use (&$visit, &$done, &$visiting, $fk): void {
        if (isset($done[$t]) || isset($visiting[$t])) { return; }
        $visiting[$t] = true;
        foreach ($fk[$t] ?? [] as $p) { $visit($p); }
        unset($visiting[$t]);
        $done[$t] = true;
    };
    foreach ($all as $t) { $visit($t); }
    return array_keys($done);
}

$src = connect($sourceDsn);
$all = tables($src);
$fk = foreignKeys($src);
$ordered = order($all, $fk);
$counts = [];
foreach ($ordered as $t) {
    $counts[$t] = (int)$src->query('SELECT count(*) FROM "' . str_replace('"', '""', $t) . '"')->fetchColumn();
}

printf("Source has %d tables, %d rows total.\n", count($ordered), array_sum($counts));
foreach ($ordered as $t) { if ($counts[$t] > 0) { printf("  %-32s %6d rows\n", $t, $counts[$t]); } }

if ($dry) { echo "\nDry run only: nothing was written.\n"; exit(0); }

$dst = connect($targetDsn);
$dstTables = array_flip(tables($dst));
$missing = array_values(array_filter($ordered, static fn ($t) => !isset($dstTables[$t])));
if ($missing !== []) {
    fwrite(STDERR, "\nThe target database is missing these tables, run `php database/migrate.php` against it first:\n  " . implode(', ', $missing) . "\n");
    exit(3);
}

if ($truncate) {
    $list = implode(', ', array_map(static fn ($t) => '"' . str_replace('"', '""', $t) . '"', array_reverse($ordered)));
    $dst->exec('TRUNCATE ' . $list . ' CASCADE');
    echo "Target tables truncated.\n";
}

$failed = [];
foreach ($ordered as $t) {
    $quoted = '"' . str_replace('"', '""', $t) . '"';
    if ($counts[$t] === 0) { continue; }
    $rows = $src->query('SELECT * FROM ' . $quoted)->fetchAll();
    $cols = array_keys($rows[0]);
    $colList = implode(', ', array_map(static fn ($c) => '"' . str_replace('"', '""', $c) . '"', $cols));
    $placeholders = '(' . implode(', ', array_fill(0, count($cols), '?')) . ')';
    $written = 0;
    foreach (array_chunk($rows, $batch) as $chunk) {
        $values = [];
        $params = [];
        foreach ($chunk as $row) {
            $values[] = $placeholders;
            foreach ($cols as $c) { $params[] = $row[$c]; }
        }
        $sql = 'INSERT INTO ' . $quoted . ' (' . $colList . ') VALUES ' . implode(', ', $values);
        try {
            $st = $dst->prepare($sql);
            $st->execute($params);
            $written += count($chunk);
        } catch (\Throwable $e) {
            $failed[$t] = substr($e->getMessage(), 0, 200);
            break;
        }
    }
    printf("  copied %-32s %6d rows%s\n", $t, $written, isset($failed[$t]) ? '  <-- FAILED' : '');
}

// Sequences must continue past the rows we just inserted.
$seqSql = "SELECT table_name, column_name FROM information_schema.columns
           WHERE table_schema='public' AND (column_default LIKE 'nextval%' OR is_identity='YES')";
foreach ($dst->query($seqSql) as $r) {
    $t = (string)$r['table_name'];
    $c = (string)$r['column_name'];
    try {
        $seq = $dst->query("SELECT pg_get_serial_sequence('public." . str_replace("'", "''", $t) . "', '" . str_replace("'", "''", $c) . "')")->fetchColumn();
        if (!$seq) { continue; }
        $max = $dst->query('SELECT coalesce(max("' . str_replace('"', '""', $c) . '"), 1) FROM "' . str_replace('"', '""', $t) . '"')->fetchColumn();
        $st = $dst->prepare('SELECT setval(?, ?, true)');
        $st->execute([$seq, (int)$max]);
    } catch (\Throwable $e) { /* sequence may be owned by another table */ }
}

echo "\nVerifying row counts...\n";
$mismatch = 0;
foreach ($ordered as $t) {
    $q = '"' . str_replace('"', '""', $t) . '"';
    $n = (int)$dst->query('SELECT count(*) FROM ' . $q)->fetchColumn();
    if ($n !== $counts[$t]) { $mismatch++; printf("  MISMATCH %-30s source=%d target=%d\n", $t, $counts[$t], $n); }
}
echo $mismatch === 0 ? "All row counts match.\n" : "{$mismatch} table(s) differ.\n";
if ($failed !== []) {
    foreach ($failed as $t => $msg) { fwrite(STDERR, "FAILED {$t}: {$msg}\n"); }
    exit(1);
}
exit(0);
