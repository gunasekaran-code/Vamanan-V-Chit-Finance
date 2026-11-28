<?php
// Adds the `manager` role.
//
// A manager runs a branch: they see and work the whole book rather than only
// their own assigned rows the way an agent does, but they are not an admin —
// settings, user accounts, the account book, branches, the recycle bin and
// every delete stay with the admin.
//
// Only the ENUM changes here. Nothing is migrated onto the new role: existing
// admins and agents keep exactly the role they have.
//
// Run once:  php migrate_manager_role.php
require_once __DIR__ . '/bootstrap.php';

$pdo = Database::pdo();

$type = $pdo->query(
    "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'profiles' AND COLUMN_NAME = 'role'"
)->fetchColumn();

echo "profiles.role is currently: $type\n";

if (strpos((string)$type, "'manager'") !== false) {
    echo "  'manager' already allowed — nothing to do.\n";
} else {
    // Order matters only for ORDER BY on the column; listed by seniority so a
    // sort reads the way an org chart does.
    $pdo->exec(
        "ALTER TABLE profiles
         MODIFY COLUMN `role` ENUM('admin','manager','agent','customer') NOT NULL DEFAULT 'agent'"
    );
    echo "  'manager' added.\n";
}

echo "\nrole counts:\n";
foreach ($pdo->query("SELECT role, COUNT(*) n FROM profiles WHERE delflag = 0 GROUP BY role") as $r) {
    echo "  {$r['role']}: {$r['n']}\n";
}

echo "\nDone.\n";
