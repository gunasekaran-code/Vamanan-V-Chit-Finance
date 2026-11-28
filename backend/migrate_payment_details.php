<?php
// Adds what the customer payment screen needs beyond a bare UPI id:
//   · the bank account details shown on the left of the Pay dialog, so a
//     customer who would rather do a NEFT/IMPS transfer has somewhere to send it
//   · who says they paid, and the screenshot of their payment app
//
// Run once:  php migrate_payment_details.php
require_once __DIR__ . '/bootstrap.php';

$pdo = Database::pdo();

function columnMissing(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
    );
    $stmt->execute([$table, $column]);
    return !(bool)$stmt->fetchColumn();
}

function addColumns(PDO $pdo, string $table, array $cols): void
{
    foreach ($cols as $col => $def) {
        if (columnMissing($pdo, $table, $col)) {
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
            echo "  $table.$col added\n";
        } else {
            echo "  $table.$col already present\n";
        }
    }
}

echo "settings:\n";
addColumns($pdo, 'settings', [
    'bank_name'           => 'VARCHAR(128) NULL',
    'bank_account_name'   => 'VARCHAR(128) NULL',
    'bank_account_number' => 'VARCHAR(64)  NULL',
    'bank_ifsc'           => 'VARCHAR(32)  NULL',
    'bank_branch'         => 'VARCHAR(128) NULL',
]);

echo "\ncustomer_payments:\n";
addColumns($pdo, 'customer_payments', [
    // Taken from the customer's own record rather than typed, but stored on the
    // payment so the claim still reads correctly if the record changes later.
    'payer_name'   => 'VARCHAR(150) NULL',
    'payer_phone'  => 'VARCHAR(32)  NULL',
    // The screenshot from the payment app. LONGTEXT because it is held as a
    // data URI, the same way collections.proof_url already is.
    'proof_url'    => 'LONGTEXT NULL',
]);

echo "\nDone.\n";
