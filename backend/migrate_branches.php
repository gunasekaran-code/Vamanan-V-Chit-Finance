<?php
// Branch management.
//
// Creates the `branches` table and hangs two existing tables off it:
//   · customers.branch_id  — which office the borrower belongs to
//   · profiles.branch_id   — which office a staff member / agent works out of
//
// Loans, collections and chit contributions are deliberately NOT given a
// branch column of their own. A loan belongs to the branch its customer
// belongs to, and duplicating that on the loan row means two places to keep
// in step — move a customer between branches and every loan, receipt and
// figure derived from them would silently disagree. Everything else is read
// through the customer.
//
// Both foreign keys are ON DELETE SET NULL, never CASCADE: closing a branch
// must never take its customers or its staff with it. (The soft-delete
// cascade in bootstrap.php follows CASCADE keys only, so this also keeps a
// deleted branch from flagging real records.)
//
// Run once:  php migrate_branches.php
require_once __DIR__ . '/bootstrap.php';

$pdo = Database::pdo();

function branchTableExists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
    );
    $stmt->execute([$table]);
    return (bool)$stmt->fetchColumn();
}

function branchColumnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
    );
    $stmt->execute([$table, $column]);
    return (bool)$stmt->fetchColumn();
}

function branchFkExists(PDO $pdo, string $name): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?
           AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    );
    $stmt->execute([$name]);
    return (bool)$stmt->fetchColumn();
}

echo "branches table:\n";
if (branchTableExists($pdo, 'branches')) {
    echo "  already present\n";
} else {
    $pdo->exec(<<<SQL
        CREATE TABLE branches (
          id           CHAR(36)     NOT NULL PRIMARY KEY,
          branch_code  VARCHAR(32)  NOT NULL,
          name         VARCHAR(150) NOT NULL,
          address      TEXT         NULL,
          city         VARCHAR(100) NULL,
          pincode      VARCHAR(16)  NULL,
          phone        VARCHAR(32)  NULL,
          email        VARCHAR(150) NULL,
          -- The manager is a profiles row; the name is denormalised alongside
          -- it so a branch still reads correctly in history after a staff
          -- change, the same way collections carry agent_name.
          manager_id   CHAR(36)     NULL,
          manager_name VARCHAR(150) NULL,
          opened_on    DATE         NULL,
          status       ENUM('active','inactive') NOT NULL DEFAULT 'active',
          notes        TEXT         NULL,
          delflag      TINYINT(1)   NOT NULL DEFAULT 0,
          deleted_at   DATETIME     NULL,
          deleted_by   CHAR(36)     NULL,
          created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY uq_branches_code (branch_code),
          INDEX idx_branches_delflag (delflag),
          INDEX idx_branches_manager (manager_id),
          CONSTRAINT fk_branches_manager FOREIGN KEY (manager_id)
            REFERENCES profiles(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);
    echo "  created\n";
}

foreach (['customers', 'profiles'] as $table) {
    echo "\n$table.branch_id:\n";
    if (branchColumnExists($pdo, $table, 'branch_id')) {
        echo "  already present\n";
    } else {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `branch_id` CHAR(36) NULL");
        $pdo->exec("ALTER TABLE `$table` ADD INDEX `idx_{$table}_branch` (`branch_id`)");
        echo "  column + index added\n";
    }

    $fk = "fk_{$table}_branch";
    if (branchFkExists($pdo, $fk)) {
        echo "  foreign key already present\n";
    } else {
        // SET NULL, not CASCADE — see the note at the top of this file.
        $pdo->exec(
            "ALTER TABLE `$table` ADD CONSTRAINT `$fk`
             FOREIGN KEY (`branch_id`) REFERENCES branches(id) ON DELETE SET NULL"
        );
        echo "  foreign key added\n";
    }
}

echo "\nDone.\n";
