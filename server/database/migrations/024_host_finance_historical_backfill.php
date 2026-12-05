<?php

declare(strict_types=1);

use App\Modules\Finance\HostFinanceService;

// Backfill historical payments, refunds, and completed/forfeited settlements into the Host ledger.
return static function (PDO $db): void {
    $requiredTables = [
        'host_financial_accounts',
        'host_financial_transactions',
        'payments',
        'booking_refunds',
        'bookings',
    ];
    $check = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
    );
    foreach ($requiredTables as $table) {
        $check->execute([$table]);
        if ((int) $check->fetchColumn() !== 1) {
            return;
        }
    }

    (new HostFinanceService(null, $db))->reconcileHistoricalLedger(null, $db, false);
};
