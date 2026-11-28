<?php
// Gives account book entries a branch.
//
// Every other figure on the Account Book can already be traced to an office:
// a collection belongs to a customer, a customer belongs to a branch. A manual
// ledger entry could not — capital put in, an expense paid out, money lent by
// hand — because the row named only the staff member who wrote it, and the
// owner who writes most of them belongs to no branch at all. So "show the
// account book branch-wise" had nowhere to read the answer from.
//
// NULL is kept as a real, meaningful value rather than backfilled away: money
// the business put in or spent as a whole is not any one branch's, and filing
// it under whichever office happened to be open would make every branch's
// figures wrong to make one screen look tidy. Those rows show under
// "All branches" and nowhere else.
//
// ON DELETE SET NULL, never CASCADE: closing a branch must not take its
// financial history with it. Same rule as migrate_branches.php.
//
// Run once:  php migrate_ledger_branch.php
require_once __DIR__ . '/bootstrap.php';

$pdo = Database::pdo();

function ledgerColumnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
    );
    $stmt->execute([$table, $column]);
    return (bool)$stmt->fetchColumn();
}

function ledgerFkExists(PDO $pdo, string $name): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?
           AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    );
    $stmt->execute([$name]);
    return (bool)$stmt->fetchColumn();
}

echo "account_ledger.branch_id:\n";
if (ledgerColumnExists($pdo, 'account_ledger', 'branch_id')) {
    echo "  already present\n";
} else {
    $pdo->exec("ALTER TABLE `account_ledger` ADD COLUMN `branch_id` CHAR(36) NULL AFTER `agent_name`");
    echo "  added\n";
}

echo "index:\n";
$stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'account_ledger'
       AND INDEX_NAME = 'idx_ledger_branch'"
);
$stmt->execute();
if ((int)$stmt->fetchColumn() > 0) {
    echo "  already present\n";
} else {
    $pdo->exec("ALTER TABLE `account_ledger` ADD INDEX `idx_ledger_branch` (`branch_id`)");
    echo "  added\n";
}

echo "foreign key:\n";
if (ledgerFkExists($pdo, 'fk_ledger_branch')) {
    echo "  already present\n";
} elseif (!ledgerColumnExists($pdo, 'branches', 'id')) {
    echo "  skipped — no branches table yet (run migrate_branches.php first)\n";
} else {
    $pdo->exec(
        "ALTER TABLE `account_ledger`
           ADD CONSTRAINT `fk_ledger_branch`
           FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL"
    );
    echo "  added\n";
}

// Entries written by branch staff can be filed now: the person who wrote the
// row already names their office. Entries with no author, or an author who
// belongs to no branch, are left NULL on purpose — see the note at the top.
$filled = $pdo->exec(
    "UPDATE `account_ledger` `al`
       JOIN `profiles` `p` ON `p`.`id` = `al`.`agent_id`
        SET `al`.`branch_id` = `p`.`branch_id`
      WHERE `al`.`branch_id` IS NULL
        AND `p`.`branch_id` IS NOT NULL"
);
echo "backfill from the entry's author: {$filled} row(s) filed to a branch\n";

$stmt = $pdo->query("SELECT COUNT(*) FROM `account_ledger` WHERE `branch_id` IS NULL AND `delflag` = 0");
echo "business-wide (no branch): " . (int)$stmt->fetchColumn() . " row(s) — these show under All branches\n";
echo "done\n";
