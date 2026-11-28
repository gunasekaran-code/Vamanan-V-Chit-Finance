<?php
// Idempotent migration for customer-initiated UPI payments. Run once:
//   php migrate_customer_payments.php
//
// A customer pays through their own UPI app, so the money reaches the business
// bank account without passing through this system. Nothing here can confirm
// that on its own — there is no gateway webhook to listen to. What this table
// holds is the customer's claim that they paid, carrying the UTR the bank gave
// them, waiting for someone to check the bank statement and approve it.
//
// Only on approval does a real `collections` row get written, which is what
// actually moves the loan's outstanding balance. That keeps one rule intact:
// money in this system changes only when a collection is recorded.
require_once __DIR__ . '/bootstrap.php';

$pdo = Database::pdo();

function hasColumn(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
    );
    $stmt->execute([$table, $column]);
    return (bool)$stmt->fetchColumn();
}

// ── 1. Where the money should be sent ──────────────────────────────────────
// The UPI id belongs to the business and is shown to every customer, so it
// lives in settings beside the company name rather than in a config file.
$settings = [
    'upi_vpa'        => "VARCHAR(128) NULL",
    'upi_payee_name' => "VARCHAR(128) NULL",
];
foreach ($settings as $col => $def) {
    if (hasColumn($pdo, 'settings', $col)) {
        echo "settings.$col already present.\n";
    } else {
        $pdo->exec("ALTER TABLE settings ADD COLUMN $col $def");
        echo "settings.$col added.\n";
    }
}

// ── 2. The payment claims themselves ───────────────────────────────────────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS customer_payments (
        id             CHAR(36)      NOT NULL PRIMARY KEY,
        loan_id        CHAR(36)      NOT NULL,
        customer_id    CHAR(36)      NOT NULL,
        customer_name  VARCHAR(150)  NULL,
        loan_number    VARCHAR(32)   NULL,
        amount         DECIMAL(14,2) NOT NULL,
        -- The bank's reference for the transfer. 12 digits for UPI, and the one
        -- thing that lets a real payment be matched against a statement.
        utr            VARCHAR(32)   NOT NULL,
        payer_vpa      VARCHAR(128)  NULL,
        paid_on        DATE          NOT NULL,
        status         ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        note           VARCHAR(255)  NULL,
        review_note    VARCHAR(255)  NULL,
        reviewed_by    CHAR(36)      NULL,
        reviewed_at    DATETIME      NULL,
        -- Set when approved: the collection this claim became.
        collection_id  CHAR(36)      NULL,
        created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
        delflag        TINYINT(1)    NOT NULL DEFAULT 0,
        deleted_at     DATETIME      NULL,
        deleted_by     CHAR(36)      NULL,
        INDEX idx_cp_customer (customer_id),
        INDEX idx_cp_loan (loan_id),
        INDEX idx_cp_status (status, delflag),
        -- The same UTR must never be banked twice. A partial index is not
        -- possible here, so approval also re-checks before it writes.
        UNIQUE KEY uniq_cp_utr (utr)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
echo "customer_payments table ready.\n";

$count = $pdo->query("SELECT COUNT(*) FROM customer_payments")->fetchColumn();
echo "customer_payments rows: $count\n";
echo "\nDone. Set the business UPI id in Settings before customers can pay.\n";
