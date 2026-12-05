<?php

declare(strict_types=1);

date_default_timezone_set('Asia/Ho_Chi_Minh');

$rootDir = dirname(__DIR__);
require_once $rootDir . '/vendor/autoload.php';

if (class_exists(\Dotenv\Dotenv::class) && file_exists($rootDir . '/.env')) {
    \Dotenv\Dotenv::createImmutable($rootDir)->safeLoad();
}

use App\Core\Db;
use App\Modules\Finance\HostFinanceService;

$apply = in_array('--apply', $argv, true);
$hostId = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--host-id=')) {
        $parsed = filter_var(substr($arg, 10), FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed <= 0) {
            fwrite(STDERR, "Invalid --host-id value\n");
            exit(1);
        }
        $hostId = (int) $parsed;
    }
}

$pdo = Db::getConnection();
$service = new HostFinanceService(null, $pdo);
$result = $service->reconcileHistoricalLedger($hostId, $pdo, !$apply);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
