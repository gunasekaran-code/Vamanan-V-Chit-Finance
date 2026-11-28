<?php
/**
 * Narrows what a signed-in manager can read to the branch they run.
 *
 * The sibling of AgentScope, asking a different question. An agent is scoped
 * to the rows assigned to them personally; a manager is scoped to an office.
 * Two branches on one database means one branch's customers, agents, loans and
 * collections must not appear in the other's screens — and "the React screen
 * does not render them" is not a rule, it is a hope, because anything the
 * browser can be persuaded not to show is still one request away.
 *
 * Applied in rest.php before the controller runs, so it reaches every
 * whitelisted table through one seam instead of ~20 controllers each
 * remembering a filter. It is ANDed on last by QueryParser, so a caller's own
 * filter can only narrow the result further: asking for another branch's loan
 * by id returns nothing rather than quietly returning your own.
 *
 * Because QueryParser::where() also builds the WHERE for UPDATE and DELETE,
 * the same clause stops a manager editing a row from a branch they do not run.
 *
 * Four shapes of belonging:
 *
 *   OWNED        the row names its branch: `customers` and `profiles` carry
 *                `branch_id`.
 *
 *   VIA_CUSTOMER the row hangs off a customer, and the customer names the
 *                branch. A loan has no branch column of its own — deliberately,
 *                so moving a customer between branches cannot leave their loans
 *                behind disagreeing with them.
 *
 *   VIA_LOAN     one step further out: an instalment belongs to a loan, which
 *                belongs to a customer, which belongs to a branch. Scoping the
 *                child through its parent is what stops the child table
 *                becoming the way around the parent's rule.
 *
 *   VIA_STAFF    the row is about a member of staff rather than a borrower —
 *                a cash handover is an agent's, so it follows the agent's
 *                branch.
 *
 * A row that names nobody — a customer with no branch, an unlinked chit member
 * — belongs to no branch and so is visible to no manager. That is the safe
 * direction: a gap in the data is a reason for an admin to fix it, not a
 * reason to widen who can read it.
 */
class BranchScope
{
    /** table => the column naming the branch it belongs to. */
    private const OWNED = [
        'customers' => 'branch_id',
        'profiles'  => 'branch_id',
    ];

    /** The customers of one branch. */
    private const CUSTOMERS_IN_BRANCH =
        "SELECT `id` FROM `customers` WHERE `branch_id` = ? AND `delflag` = 0";

    /** The loans of one branch, through the customers holding them. */
    private const LOANS_IN_BRANCH =
        "SELECT `id` FROM `loans` WHERE `customer_id` IN (" . self::CUSTOMERS_IN_BRANCH . ")";

    /** The staff of one branch. */
    private const STAFF_IN_BRANCH =
        "SELECT `id` FROM `profiles` WHERE `branch_id` = ? AND `delflag` = 0";

    /**
     * The chit groups a branch can see: the ones holding a member who is one
     * of its customers.
     *
     * A group has no branch of its own, and cannot have one — a chit can hold
     * members from more than one office. The group is visible to a branch with
     * anybody in it, while the member, payment and passbook rows below stay
     * scoped to the branch's own customers. So a shared group is visible to
     * both branches while each sees only its own people inside it.
     */
    private const GROUPS_IN_BRANCH =
        "SELECT `m`.`group_id` FROM `chit_members` `m`
           JOIN `customers` `c` ON `c`.`id` = `m`.`customer_id`
          WHERE `c`.`branch_id` = ? AND `m`.`delflag` = 0 AND `c`.`delflag` = 0";

    /** table => the column pointing at the customer who owns the row. */
    private const VIA_CUSTOMER = [
        'loans'             => 'customer_id',
        'collections'       => 'customer_id',
        'customer_payments' => 'customer_id',
        'funds'             => 'customer_id',
        'fund_payments'     => 'customer_id',
        'chit_members'      => 'customer_id',
        'chit_payments'     => 'customer_id',
        'chit_passbook'     => 'customer_id',
    ];

    /** table => the column pointing at the loan the row belongs to. */
    private const VIA_LOAN = [
        'repayment_schedule' => 'loan_id',
    ];

    /** table => the column pointing at the staff member the row is about. */
    private const VIA_STAFF = [
        'handovers'      => 'agent_id',
        'account_ledger' => 'agent_id',
    ];

    /** table => the column joining back to the chit group. */
    private const VIA_GROUP = [
        'chit_groups'    => 'id',
        'chit_schedules' => 'group_id',
    ];

    /** True when this table has a rule at all. */
    public static function covers(string $table): bool
    {
        return isset(self::OWNED[$table])
            || isset(self::VIA_CUSTOMER[$table])
            || isset(self::VIA_LOAN[$table])
            || isset(self::VIA_STAFF[$table])
            || isset(self::VIA_GROUP[$table]);
    }

    /**
     * Apply the manager's branch to $table for the rest of the request.
     *
     * Admins are untouched — they own the whole book. Agents are left to
     * AgentScope, which is already tighter than a branch: their own assigned
     * rows are a subset of their office's. Customers are pinned to their own
     * record by their own controllers, which is a different rule again.
     *
     * $branchId is the manager's own branch, read from their profile rather
     * than from anything the request can set.
     */
    public static function apply(string $table, string $role, ?string $branchId, ?string $userId = null): void
    {
        if ($role !== 'manager') return;
        if (!self::covers($table)) return;

        // A manager with no branch of their own runs no office, so they see no
        // office's records. Their own profile row stays readable regardless —
        // the app loads the signed-in user through `profiles` like any other
        // read, and a session that cannot see itself cannot start.
        if ($branchId === null || $branchId === '') {
            if ($table === 'profiles' && $userId) {
                QueryParser::addScope("`id` = ?", [$userId]);
            } else {
                QueryParser::addScope('1 = 0', []);
            }
            return;
        }

        if (isset(self::OWNED[$table])) {
            $col = self::OWNED[$table];
            if ($table === 'profiles' && $userId) {
                QueryParser::addScope("(`$col` = ? OR `id` = ?)", [$branchId, $userId]);
            } else {
                QueryParser::addScope("`$col` = ?", [$branchId]);
            }
            return;
        }

        // Subqueries rather than lists of ids: a branch with two thousand
        // customers would otherwise put two thousand placeholders in every
        // query, and the list would be stale the moment one is transferred.
        if (isset(self::VIA_CUSTOMER[$table])) {
            $col = self::VIA_CUSTOMER[$table];
            QueryParser::addScope("`$col` IN (" . self::CUSTOMERS_IN_BRANCH . ")", [$branchId]);
            return;
        }

        if (isset(self::VIA_LOAN[$table])) {
            $col = self::VIA_LOAN[$table];
            QueryParser::addScope("`$col` IN (" . self::LOANS_IN_BRANCH . ")", [$branchId]);
            return;
        }

        if (isset(self::VIA_STAFF[$table])) {
            $col = self::VIA_STAFF[$table];
            QueryParser::addScope("`$col` IN (" . self::STAFF_IN_BRANCH . ")", [$branchId]);
            return;
        }

        $col = self::VIA_GROUP[$table];
        QueryParser::addScope("`$col` IN (" . self::GROUPS_IN_BRANCH . ")", [$branchId]);
    }

    /**
     * The branch of the signed-in account, read from the database.
     *
     * Never from the token: a branch is an admin's decision about where
     * somebody works, and a claim the client carries is a claim the client
     * could edit. Reassigning a manager takes effect on their next request.
     */
    public static function branchOf(?string $userId): ?string
    {
        if (!$userId) return null;
        $p = Profile::firstRaw(' WHERE id = ?', [$userId]);
        $branch = is_array($p) ? trim((string)($p['branch_id'] ?? '')) : '';
        return $branch === '' ? null : $branch;
    }
}
