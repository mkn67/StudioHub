<?php

declare(strict_types=1);

date_default_timezone_set('Asia/Ho_Chi_Minh');

require_once dirname(__DIR__) . '/vendor/autoload.php';

if (class_exists(\Dotenv\Dotenv::class) && file_exists(dirname(__DIR__) . '/.env')) {
    \Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
}

use App\Config\PdoOptions;
use App\Config\SqlMigrationStatement;
use App\Modules\Finance\HostFinanceService;

/**
 * Isolated Database Migration & Backfill Verification Suite (Voucher-Free).
 * Tests:
 * 1. Fresh initialization (`studio_fresh_test`) + repeatability + schema/trigger/partial-refund constraints + absence of voucher tables.
 * 2. Upgrade from synced origin/main 256837a baseline (`studio_upgrade_test`) -> 023..026 -> Host finance backfill & loyalty tier reconstruction.
 */

$passed = 0;
$failed = 0;

function assertMig(bool $condition, string $message): void
{
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] {$message}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$message}\n";
        $failed++;
    }
}

function runServerCli(string $relativeScript, array $args, string $dbName): array
{
    $serverRoot = dirname(__DIR__);
    $cmd = array_merge(['php', $serverRoot . '/' . $relativeScript], $args);
    $env = [];
    foreach (getenv() as $k => $v) {
        if (is_string($k) && is_scalar($v)) {
            $env[$k] = (string) $v;
        }
    }
    foreach ($_ENV as $k => $v) {
        if (is_string($k) && is_scalar($v) && !array_key_exists($k, $env)) {
            $env[$k] = (string) $v;
        }
    }
    $env['DB_NAME'] = $dbName;
    $env['APP_ENV'] = 'test';
    $env['DB_SSL_CA'] = '';

    $spec = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $spec, $pipes, $serverRoot, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException("Failed to spawn command: {$relativeScript}");
    }
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    return [
        'code'   => $exitCode,
        'stdout' => trim($stdout),
        'stderr' => trim($stderr),
    ];
}

function connectServerDb(?string $dbName = null): PDO
{
    $host = $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: '127.0.0.1';
    $port = (int) ($_ENV['DB_PORT'] ?? getenv('DB_PORT') ?: 3306);
    $user = $_ENV['DB_USER'] ?? getenv('DB_USER') ?: 'root';
    $pass = $_ENV['DB_PASS'] ?? getenv('DB_PASS') ?: ($_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD') ?: '');
    $dsn = "mysql:host={$host};port={$port};charset=utf8mb4";
    if ($dbName !== null) {
        $dsn = "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4";
    }
    return new PDO($dsn, $user, $pass, PdoOptions::mysql());
}

function resetTestDatabase(PDO $adminPdo, string $dbName): PDO
{
    if (!preg_match('/_test$/', $dbName)) {
        throw new RuntimeException("Safety check: refusing to reset non-test DB '{$dbName}'.");
    }
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    $adminPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    return connectServerDb($dbName);
}

$preSyncDir = getenv('PRE_PHASE1_SQL_DIR') ?: '/tmp/studiohub_p23_pre023';
$preSchema = $preSyncDir . '/schema.sql';
$preTrigIns = $preSyncDir . '/001_bookings_overlap_ins.sql';
$preTrigUpd = $preSyncDir . '/002_bookings_overlap_upd.sql';

if (!is_file($preSchema) || !is_file($preTrigIns) || !is_file($preTrigUpd)) {
    fwrite(STDERR, "Missing baseline SQL exports in PRE_PHASE1_SQL_DIR={$preSyncDir}\n");
    exit(2);
}

$adminPdo = connectServerDb(null);

echo "=== DB MIGRATION TEST 1: FRESH DATABASE INITIALIZATION (studio_fresh_test) ===\n";
$freshDb = 'studio_fresh_test';
$freshPdo = resetTestDatabase($adminPdo, $freshDb);

$init1 = runServerCli('bin/init.php', ['--apply', '--seed'], $freshDb);
assertMig($init1['code'] === 0, 'Fresh DB: bin/init.php --apply --seed exited 0');

$migPhp1 = runServerCli('bin/migrate.php', ['--apply'], $freshDb);
assertMig($migPhp1['code'] === 0, 'Fresh DB: bin/migrate.php --apply (1st run) exited 0');

$migSql1 = runServerCli('bin/migrate-sql.php', ['--apply'], $freshDb);
assertMig($migSql1['code'] === 0, 'Fresh DB: bin/migrate-sql.php --apply (1st run) exited 0');

$seedCat1 = runServerCli('bin/seed-booking-examples.php', [], $freshDb);
assertMig($seedCat1['code'] === 0, 'Fresh DB: bin/seed-booking-examples.php exited 0');

$migPhp2 = runServerCli('bin/migrate.php', ['--apply'], $freshDb);
assertMig($migPhp2['code'] === 0 && $migPhp2['stdout'] === '', 'Fresh DB: 2nd migrate.php --apply is idempotent');

$migSql2 = runServerCli('bin/migrate-sql.php', ['--apply'], $freshDb);
assertMig($migSql2['code'] === 0 && $migSql2['stdout'] === '', 'Fresh DB: 2nd migrate-sql.php --apply is idempotent');

$requiredTables = [
    'bookings', 'payments', 'booking_refunds', 'host_financial_accounts', 'host_financial_transactions',
    'membership_tiers', 'loyalty_settings', 'customer_loyalty_accounts', 'loyalty_point_transactions',
    'host_loyalty_policies', 'customer_favorites',
    'booking_drafts', 'host_insight_conversations', 'host_insight_messages',
];
foreach ($requiredTables as $tbl) {
    $q = $freshPdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?');
    $q->execute([$freshDb, $tbl]);
    assertMig((int) $q->fetchColumn() === 1, "Fresh DB: table '{$tbl}' exists");
}

$forbiddenVoucherTables = ['vouchers', 'voucher_usages', 'loyalty_rewards', 'loyalty_redemptions', 'booking_vouchers', 'user_vouchers'];
foreach ($forbiddenVoucherTables as $vt) {
    $q = $freshPdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?');
    $q->execute([$freshDb, $vt]);
    assertMig((int) $q->fetchColumn() === 0, "Fresh DB: voucher table '{$vt}' is NOT present");
}

$qPhase4Cols = $freshPdo->prepare(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = ? AND (
         (table_name = 'users' AND column_name IN ('deactivated_at', 'deactivated_by', 'deactivation_reason', 'token_valid_after'))
         OR (table_name = 'studios' AND column_name = 'public_email')
     )"
);
$qPhase4Cols->execute([$freshDb]);
assertMig((int) $qPhase4Cols->fetchColumn() === 5, 'Fresh DB: users & studios have Phase 4 deactivation and public_email columns');

$qPhase2Cols = $freshPdo->prepare(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = ? AND table_name = 'bookings' AND column_name IN ('original_amount', 'discount_amount', 'discount_funding_source')"
);
$qPhase2Cols->execute([$freshDb]);
assertMig((int) $qPhase2Cols->fetchColumn() === 3, 'Fresh DB: bookings has Phase 2 discount columns');

$qHftCheck = $freshPdo->prepare(
    "SELECT CHECK_CLAUSE FROM information_schema.check_constraints
     WHERE constraint_schema = ? AND constraint_name = 'chk_hft_type'"
);
$qHftCheck->execute([$freshDb]);
$hftClause = (string) $qHftCheck->fetchColumn();
assertMig(
    str_contains($hftClause, 'platform_subsidy') && str_contains($hftClause, 'subsidy_reversal'),
    'Fresh DB: chk_hft_type allows platform_subsidy and subsidy_reversal'
);

assertMig((int) $freshPdo->query('SELECT COUNT(*) FROM membership_tiers')->fetchColumn() === 5, 'Fresh DB: 5 default membership tiers seeded');
assertMig((int) $freshPdo->query('SELECT COUNT(*) FROM loyalty_settings')->fetchColumn() === 1, 'Fresh DB: loyalty_settings singleton seeded');

$qTrig = $freshPdo->prepare("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = ? AND trigger_name IN ('trg_bookings_no_overlap_ins', 'trg_bookings_no_overlap_upd')");
$qTrig->execute([$freshDb]);
assertMig((int) $qTrig->fetchColumn() === 2, 'Fresh DB: both overlap triggers exist');

$qUniqueRefundPayment = $freshPdo->prepare(
    "SELECT COUNT(*) FROM information_schema.statistics
     WHERE table_schema = ? AND table_name = 'booking_refunds' AND column_name = 'payment_id' AND non_unique = 0 AND index_name <> 'PRIMARY'"
);
$qUniqueRefundPayment->execute([$freshDb]);
assertMig((int) $qUniqueRefundPayment->fetchColumn() === 0, 'Fresh DB: booking_refunds(payment_id) is non-unique (supports partial refunds)');

$qPayCheck = $freshPdo->prepare(
    "SELECT CHECK_CLAUSE FROM information_schema.check_constraints
     WHERE constraint_schema = ? AND constraint_name = 'chk_bookings_payment_status'"
);
$qPayCheck->execute([$freshDb]);
$payClause = (string) $qPayCheck->fetchColumn();
assertMig(str_contains($payClause, 'deposit_paid') && str_contains($payClause, 'partially_refunded'), "Fresh DB: chk_bookings_payment_status allows deposit_paid and partially_refunded");

$freshPdo->exec(
    "INSERT INTO bookings (booking_code, room_id, rate_id, customer_id, start_time, end_time, busy_start, busy_end, booking_type, rate_unit, rental_units, room_unit_price, room_amount, equipment_amount, total_amount, deposit_amount, customer_name, customer_phone, customer_email, status, payment_status, expires_at)
     VALUES ('BK-FRESH-0001', 1, 1, 4, '2028-06-01 09:00:00', '2028-06-01 11:00:00', '2028-06-01 09:00:00', '2028-06-01 11:30:00', 'short_term', 'hour', 2, 350000, 700000, 0, 700000, 210000, 'Test', '0900', 'customer@studio.local', 'confirmed', 'paid', NULL)"
);
$freshBkId = (int) $freshPdo->lastInsertId();
$freshPdo->exec(
    "INSERT INTO payments (booking_id, payment_type, payment_method, amount, status, transaction_code, idempotency_key)
     VALUES ({$freshBkId}, 'full', 'sandbox_qr', 700000, 'success', 'TX-FRESH-1', 'key-fresh-1')"
);
$freshPayId = (int) $freshPdo->lastInsertId();
$freshPdo->exec(
    "INSERT INTO booking_refunds (booking_id, payment_id, amount, status, refund_type, reason, initiated_by, transaction_code, idempotency_key)
     VALUES ({$freshBkId}, {$freshPayId}, 200000, 'success', 'partial', 'part1', 2, 'RF-FRESH-1', 'rf-key-1'),
            ({$freshBkId}, {$freshPayId}, 150000, 'success', 'partial', 'part2', 2, 'RF-FRESH-2', 'rf-key-2')"
);
$refundCount = (int) $freshPdo->query("SELECT COUNT(*) FROM booking_refunds WHERE payment_id = {$freshPayId}")->fetchColumn();
assertMig($refundCount === 2, 'Fresh DB: allows multiple partial refund rows for one payment_id');

echo "\n=== DB MIGRATION TEST 2: UPGRADE FROM ORIGIN/MAIN 256837a (studio_upgrade_test) ===\n";
$upgradeDb = 'studio_upgrade_test';
$upgPdo = resetTestDatabase($adminPdo, $upgradeDb);

$stripBom = static fn (string $sql): string => preg_replace('/^\xEF\xBB\xBF/', '', $sql) ?? $sql;
$schemaSql = $stripBom(file_get_contents($preSchema) ?: '');
foreach (preg_split('/;\s*$/m', $schemaSql) ?: [] as $stmt) {
    if (trim($stmt) !== '') {
        $upgPdo->exec($stmt);
    }
}
$upgPdo->exec($stripBom(file_get_contents($preTrigIns) ?: ''));
$upgPdo->exec($stripBom(file_get_contents($preTrigUpd) ?: ''));

$seedSql = $stripBom(file_get_contents(dirname(__DIR__) . '/database/seed.sql') ?: '');
foreach (preg_split('/;\s*$/m', $seedSql) ?: [] as $stmt) {
    if (trim($stmt) !== '') {
        SqlMigrationStatement::execute($upgPdo, $stmt);
    }
}

$upgPdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations_php(version VARCHAR(100) PRIMARY KEY, applied_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$upgPdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations_sql(migration VARCHAR(190) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');

$migrationsDir = dirname(__DIR__) . '/database/migrations';
foreach (['001_integration.php', '002_host_application_review_fields.php'] as $phpVer) {
    (require $migrationsDir . '/' . $phpVer)($upgPdo);
    $upgPdo->prepare('INSERT INTO schema_migrations_php (version) VALUES (?)')->execute([$phpVer]);
}

$sqlFiles = glob($migrationsDir . '/*.sql') ?: [];
sort($sqlFiles);
foreach ($sqlFiles as $file) {
    $name = basename($file);
    $contents = file_get_contents($file) ?: '';
    foreach (preg_split('/;\s*$/m', $contents) ?: [] as $statement) {
        if (trim($statement) !== '') {
            SqlMigrationStatement::execute($upgPdo, $statement);
        }
    }
    $upgPdo->prepare('INSERT INTO schema_migrations_sql (migration) VALUES (?)')->execute([$name]);
}
assertMig(true, 'Upgrade DB: baseline 256837a schema, triggers, seed, and migrations applied cleanly');

$seedUpg = runServerCli('bin/seed-booking-examples.php', [], $upgradeDb);
assertMig($seedUpg['code'] === 0, 'Upgrade DB: seed-booking-examples.php exited 0');

$host1Id = (int) $upgPdo->query("SELECT user_id FROM users WHERE email = 'host1@studio.local'")->fetchColumn();
$host2Id = (int) $upgPdo->query("SELECT user_id FROM users WHERE email = 'host2@studio.local'")->fetchColumn();

$hostCompletedNetSql = static function (PDO $pdo, int $hId): int {
    $q = $pdo->prepare(
        "SELECT COALESCE(SUM(p.amount), 0)
         FROM payments p
         JOIN bookings b USING(booking_id)
         JOIN rooms rm USING(room_id)
         JOIN studios st USING(studio_id)
         WHERE st.host_id = ? AND b.status = 'completed' AND p.status = 'success'"
    );
    $q->execute([$hId]);
    $paid = (int) $q->fetchColumn();
    $qr = $pdo->prepare(
        "SELECT COALESCE(SUM(rf.amount), 0)
         FROM booking_refunds rf
         JOIN bookings b USING(booking_id)
         JOIN rooms rm USING(room_id)
         JOIN studios st USING(studio_id)
         WHERE st.host_id = ? AND b.status = 'completed' AND rf.status = 'success'"
    );
    $qr->execute([$hId]);
    return $paid - (int) $qr->fetchColumn();
};
$hostPendingNetSql = static function (PDO $pdo, int $hId): int {
    $q = $pdo->prepare(
        "SELECT COALESCE(SUM(p.amount), 0)
         FROM payments p
         JOIN bookings b USING(booking_id)
         JOIN rooms rm USING(room_id)
         JOIN studios st USING(studio_id)
         WHERE st.host_id = ? AND b.status <> 'completed' AND p.status = 'success'"
    );
    $q->execute([$hId]);
    $paid = (int) $q->fetchColumn();
    $qr = $pdo->prepare(
        "SELECT COALESCE(SUM(rf.amount), 0)
         FROM booking_refunds rf
         JOIN bookings b USING(booking_id)
         JOIN rooms rm USING(room_id)
         JOIN studios st USING(studio_id)
         WHERE st.host_id = ? AND b.status <> 'completed' AND rf.status = 'success'"
    );
    $qr->execute([$hId]);
    return $paid - (int) $qr->fetchColumn();
};
$cust4BaseSpend = (int) $upgPdo->query(
    "SELECT COALESCE(SUM(GREATEST(0, COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.booking_id = b.booking_id AND p.status = 'success'), 0)
      - COALESCE((SELECT SUM(rf.amount) FROM booking_refunds rf WHERE rf.booking_id = b.booking_id AND rf.status = 'success'), 0))), 0)
     FROM bookings b WHERE b.customer_id = 4 AND b.status = 'completed'"
)->fetchColumn();

$baseH1Pend = $hostPendingNetSql($upgPdo, $host1Id);
$baseH1Avail = $hostCompletedNetSql($upgPdo, $host1Id);
$baseH2Pend = $hostPendingNetSql($upgPdo, $host2Id);
$baseH2Avail = $hostCompletedNetSql($upgPdo, $host2Id);

$roomHost1 = (int) $upgPdo->query("SELECT r.room_id FROM rooms r JOIN studios s USING(studio_id) JOIN users u ON u.user_id = s.host_id WHERE u.email = 'host1@studio.local' ORDER BY r.room_id LIMIT 1")->fetchColumn();
$rateHost1 = (int) $upgPdo->query("SELECT rate_id FROM room_rates WHERE room_id = {$roomHost1} AND rate_unit = 'hour' ORDER BY rate_id LIMIT 1")->fetchColumn();
$roomHost2 = (int) $upgPdo->query("SELECT r.room_id FROM rooms r JOIN studios s USING(studio_id) JOIN users u ON u.user_id = s.host_id WHERE u.email = 'host2@studio.local' ORDER BY r.room_id LIMIT 1")->fetchColumn();
$rateHost2 = (int) $upgPdo->query("SELECT rate_id FROM room_rates WHERE room_id = {$roomHost2} ORDER BY rate_id LIMIT 1")->fetchColumn();

$insLegBk = $upgPdo->prepare(
    "INSERT INTO bookings (booking_code, room_id, rate_id, customer_id, start_time, end_time, busy_start, busy_end, booking_type, rate_unit, rental_units, room_unit_price, room_amount, equipment_amount, total_amount, deposit_amount, customer_name, customer_phone, customer_email, status, completed_at, expires_at)
     VALUES (?, ?, ?, 4, ?, ?, ?, ?, 'short_term', 'hour', 2, 350000, 700000, 0, 700000, 210000, 'Legacy Customer', '0900111222', 'customer@studio.local', ?, ?, ?)"
);
$insLegPay = $upgPdo->prepare(
    "INSERT INTO payments (booking_id, payment_type, payment_method, amount, status, transaction_code, idempotency_key)
     VALUES (?, ?, 'sandbox_qr', ?, ?, ?, ?)"
);
$insLegRefund = $upgPdo->prepare(
    "INSERT INTO booking_refunds (payment_id, booking_id, amount, status, reason, transaction_code, idempotency_key)
     VALUES (?, ?, ?, 'success', ?, ?, ?)"
);

$legIds = [];
$cases = [
    ['unpaid_pending',   $roomHost1, $rateHost1, '2028-07-01 09:00:00', '2028-07-01 11:00:00', '2028-07-01 11:30:00', 'pending',    null,                  '2028-07-01 08:00:00'],
    ['deposit_pending',  $roomHost1, $rateHost1, '2028-07-02 09:00:00', '2028-07-02 11:00:00', '2028-07-02 11:30:00', 'pending',    null,                  '2028-07-02 08:00:00'],
    ['confirmed_dep',    $roomHost1, $rateHost1, '2028-07-03 09:00:00', '2028-07-03 11:00:00', '2028-07-03 11:30:00', 'confirmed',  null,                  null],
    ['checkedin_dep',    $roomHost1, $rateHost1, '2028-07-04 09:00:00', '2028-07-04 11:00:00', '2028-07-04 11:30:00', 'checked_in', null,                  null],
    ['completed_split',  $roomHost1, $rateHost1, '2028-07-05 09:00:00', '2028-07-05 11:00:00', '2028-07-05 11:30:00', 'completed',  '2026-11-01 12:00:00', null],
    ['completed_full',   $roomHost1, $rateHost1, '2028-07-06 09:00:00', '2028-07-06 11:00:00', '2028-07-06 11:30:00', 'completed',  '2026-11-02 12:00:00', null],
    ['cancelled_unpaid', $roomHost1, $rateHost1, '2028-07-07 09:00:00', '2028-07-07 11:00:00', '2028-07-07 11:30:00', 'cancelled',  null,                  null],
    ['cancelled_ref',    $roomHost1, $rateHost1, '2028-07-08 09:00:00', '2028-07-08 11:00:00', '2028-07-08 11:30:00', 'cancelled',  null,                  null],
    ['expired_paid',     $roomHost1, $rateHost1, '2028-07-09 09:00:00', '2028-07-09 11:00:00', '2028-07-09 11:30:00', 'expired',    null,                  '2026-10-01 00:00:00'],
    ['host2_completed',  $roomHost2, $rateHost2, '2028-07-10 09:00:00', '2028-07-10 11:00:00', '2028-07-10 11:30:00', 'completed',  '2026-11-03 12:00:00', null],
];

foreach ($cases as $idx => [$tag, $rm, $rt, $st, $en, $be, $status, $compAt, $expAt]) {
    $code = 'BK-UPG-' . str_pad((string) ($idx + 1), 4, '0', STR_PAD_LEFT);
    $insLegBk->execute([$code, $rm, $rt, $st, $en, $st, $be, $status, $compAt, $expAt]);
    $legIds[$tag] = (int) $upgPdo->lastInsertId();
}

$insLegPay->execute([$legIds['deposit_pending'], 'deposit', 210000, 'success', 'UPG-PAY-1', 'upg-pay-1']);
$insLegPay->execute([$legIds['confirmed_dep'], 'deposit', 210000, 'success', 'UPG-PAY-2', 'upg-pay-2']);
$insLegPay->execute([$legIds['checkedin_dep'], 'deposit', 210000, 'success', 'UPG-PAY-3', 'upg-pay-3']);
$insLegPay->execute([$legIds['completed_split'], 'deposit', 210000, 'success', 'UPG-PAY-4a', 'upg-pay-4a']);
$insLegPay->execute([$legIds['completed_split'], 'remaining', 490000, 'success', 'UPG-PAY-4b', 'upg-pay-4b']);
$insLegPay->execute([$legIds['completed_full'], 'full', 700000, 'success', 'UPG-PAY-5', 'upg-pay-5']);
$insLegPay->execute([$legIds['cancelled_unpaid'], 'deposit', 210000, 'failed', 'UPG-PAY-6', 'upg-pay-6']);
$insLegPay->execute([$legIds['cancelled_ref'], 'deposit', 210000, 'success', 'UPG-PAY-7', 'upg-pay-7']);
$cancRefPayId = (int) $upgPdo->lastInsertId();
$insLegRefund->execute([$cancRefPayId, $legIds['cancelled_ref'], 210000, 'customer_cancelled', 'UPG-REF-7', 'upg-ref-7']);
$insLegPay->execute([$legIds['expired_paid'], 'deposit', 210000, 'success', 'UPG-PAY-8', 'upg-pay-8']);
$insLegPay->execute([$legIds['host2_completed'], 'full', 700000, 'success', 'UPG-PAY-9', 'upg-pay-9']);

$upgPhp1 = runServerCli('bin/migrate.php', ['--apply'], $upgradeDb);
assertMig($upgPhp1['code'] === 0, 'Upgrade DB: migrations 023..026 exited 0');

$expectedPayStatus = [
    'unpaid_pending'   => 'unpaid',
    'deposit_pending'  => 'deposit_paid',
    'confirmed_dep'    => 'deposit_paid',
    'checkedin_dep'    => 'deposit_paid',
    'completed_split'  => 'paid',
    'completed_full'   => 'paid',
    'cancelled_unpaid' => 'failed',
    'cancelled_ref'    => 'refunded',
    'expired_paid'     => 'deposit_paid',
    'host2_completed'  => 'paid',
];
$qStatus = $upgPdo->prepare('SELECT total_amount, payment_status FROM bookings WHERE booking_id = ?');
foreach ($expectedPayStatus as $tag => $expPs) {
    $qStatus->execute([$legIds[$tag]]);
    $row = $qStatus->fetch(PDO::FETCH_ASSOC);
    assertMig(
        $row && (int) $row['total_amount'] === 700000 && $row['payment_status'] === $expPs,
        "Upgrade DB: booking '{$tag}' preserved total_amount=700000 and derived payment_status='{$expPs}'"
    );
}

$finService = new HostFinanceService(null, $upgPdo);
$h1Summary = $finService->getHostSummary($host1Id);
$h2Summary = $finService->getHostSummary($host2Id);

assertMig((int) $h1Summary['pending_balance'] === $baseH1Pend + 840000, 'Upgrade DB: Host 1 pending_balance = baseline + 840,000 VND');
assertMig((int) $h1Summary['available_balance'] === $baseH1Avail + 1400000, 'Upgrade DB: Host 1 available_balance = baseline + 1,400,000 VND');
assertMig(
    (int) $h1Summary['source_check']['missing_payment_entries'] === 0
        && (int) $h1Summary['source_check']['missing_refund_entries'] === 0
        && (int) $h1Summary['source_check']['unsettled_completed_bookings'] === 0
        && (int) $h1Summary['ledger_check']['gross_payments'] === (int) $h1Summary['source_check']['gross_payments']
        && (int) $h1Summary['ledger_check']['net_refunded'] === (int) $h1Summary['source_check']['total_refunded'],
    'Upgrade DB: Host 1 ledger & account match source totals 100% after migration 024'
);
assertMig(
    $h1Summary['reconciled'] === false
        && count($h1Summary['unresolved_bookings']) >= 1
        && in_array($legIds['expired_paid'], array_map('intval', $h1Summary['unresolved_bookings']), true),
    'Upgrade DB: unresolved paid expired booking explicitly flagged without fake refund'
);

assertMig($h2Summary['reconciled'] === true, 'Upgrade DB: Host 2 ledger & account are 100% reconciled');
assertMig(
    (int) $h2Summary['available_balance'] === $baseH2Avail + 700000 && (int) $h2Summary['pending_balance'] === $baseH2Pend,
    'Upgrade DB: Host 2 balance isolated (matches Host 2 source deltas)'
);

foreach ($requiredTables as $tbl) {
    $q = $upgPdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?');
    $q->execute([$upgradeDb, $tbl]);
    assertMig((int) $q->fetchColumn() === 1, "Upgrade DB: table '{$tbl}' exists");
}
foreach ($forbiddenVoucherTables as $vt) {
    $q = $upgPdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?');
    $q->execute([$upgradeDb, $vt]);
    assertMig((int) $q->fetchColumn() === 0, "Upgrade DB: voucher table '{$vt}' is NOT present");
}
$qUpgPhase4Cols = $upgPdo->prepare(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = ? AND (
         (table_name = 'users' AND column_name IN ('deactivated_at', 'deactivated_by', 'deactivation_reason', 'token_valid_after'))
         OR (table_name = 'studios' AND column_name = 'public_email')
     )"
);
$qUpgPhase4Cols->execute([$upgradeDb]);
assertMig((int) $qUpgPhase4Cols->fetchColumn() === 5, 'Upgrade DB: migrations 027-028 added Phase 4/5 columns cleanly');
$qOrig = $upgPdo->query("SELECT COUNT(*) FROM bookings WHERE booking_id IN ({$legIds['completed_split']}, {$legIds['completed_full']}) AND original_amount = 700000 AND discount_amount = 0");
assertMig((int) $qOrig->fetchColumn() === 2, 'Upgrade DB: pre-Phase-2 bookings backfilled original_amount = total_amount');

$custLoyalty = $upgPdo->query('SELECT tier_code, lifetime_eligible_spending, points_balance FROM customer_loyalty_accounts WHERE customer_id = 4')->fetch(PDO::FETCH_ASSOC);
assertMig(
    $custLoyalty
    && (int) $custLoyalty['lifetime_eligible_spending'] === $cust4BaseSpend + 2100000
    && in_array($custLoyalty['tier_code'], ['SILVER', 'GOLD', 'PLATINUM', 'DIAMOND'], true),
    'Upgrade DB: customer 4 historical eligible spending and tier reconstructed cleanly'
);

$ledgerCountBefore = (int) $upgPdo->query('SELECT COUNT(*) FROM host_financial_transactions')->fetchColumn();
$upgPhp2 = runServerCli('bin/migrate.php', ['--apply'], $upgradeDb);
$upgSql2 = runServerCli('bin/migrate-sql.php', ['--apply'], $upgradeDb);
$cliReconcile = runServerCli('bin/reconcile-host-finance.php', ['--apply'], $upgradeDb);
$ledgerCountAfter = (int) $upgPdo->query('SELECT COUNT(*) FROM host_financial_transactions')->fetchColumn();

assertMig($upgPhp2['code'] === 0 && $upgSql2['code'] === 0 && $cliReconcile['code'] === 0, 'Upgrade DB: re-running migrate & reconcile exited 0');
assertMig($ledgerCountAfter === $ledgerCountBefore, "Upgrade DB: repeat migration/reconcile produced 0 duplicate ledger rows ({$ledgerCountAfter})");

echo "\n============================================\n";
echo "DB MIGRATION SUITE SUMMARY: {$passed} / " . ($passed + $failed) . " checks passed.\n";
exit($failed > 0 ? 1 : 0);
