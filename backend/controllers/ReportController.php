<?php
// ============================================================
//  ReportController — server-side aggregated report data.
//
//  Actions:
//    daily   — collections + new loans for a single date
//    monthly — aggregated summaries + monthly trends
//    agent   — per-agent performance stats
//
//  All queries use parameterised dates so the DB does the heavy
//  lifting instead of downloading all rows to the browser.
// ============================================================

class ReportController extends Controller
{
    /** True when this request is confined to a single branch. */
    private bool $scoped = false;

    /** That branch, or null for a manager who has not been given one. */
    private ?string $branch = null;

    /**
     * An AND-clause confining $col — a column holding a customer id — to the
     * branch this request may see. Empty for an admin, who reads the whole
     * book.
     *
     * These reports build their own SQL instead of going through QueryParser,
     * so BranchScope never reaches them and the same rule has to be spelled
     * out by hand. The branch is a uuid read from the signed-in profile, never
     * from the request, and it is quoted rather than bound because it has to
     * appear in twenty queries whose bind lists are each written out by hand —
     * a placeholder in every one of them is twenty chances to forget one, and
     * a forgotten one here is another branch's figures on screen.
     */
    private function inBranch(string $col): string
    {
        if (!$this->scoped) return '';
        if ($this->branch === null) return ' AND 1 = 0 ';
        $b = Database::pdo()->quote($this->branch);
        return " AND $col IN (SELECT `id` FROM `customers` WHERE `branch_id` = $b AND `delflag` = 0) ";
    }

    /** The same, for a row that carries the branch itself. */
    private function ownBranch(string $col = 'branch_id'): string
    {
        if (!$this->scoped) return '';
        if ($this->branch === null) return ' AND 1 = 0 ';
        return " AND $col = " . Database::pdo()->quote($this->branch) . ' ';
    }

    public function handle(): void
    {
        $claims = $this->requireAuth();
        $role   = strtolower(trim($claims['role'] ?? ''));
        $action = $_GET['action'] ?? '';

        // These reports are the business's own figures, not a user's own
        // records. requireAuth() alone was the only gate here, which meant any
        // signed-in account — an agent, or a borrower on the customer portal —
        // could read them straight from the endpoint. The dashboard labels the
        // balance "Admin exclusive"; until now that was a label on a screen and
        // nothing more.
        if (!sees_whole_book($role)) {
            json_error('Reports are available to admins and managers only', 403);
        }

        // "The whole book" means the whole business for an admin and the whole
        // branch for a manager. Resolved once here, then applied by every
        // query below through inBranch() / ownBranch().
        if ($role === 'manager') {
            // Not negotiable, and ?branch= is ignored for them: a manager's
            // scope is where they work, not what they ask for.
            $this->scoped = true;
            $this->branch = BranchScope::branchOf($claims['sub'] ?? null);
        } elseif ($role === 'admin') {
            // An admin reads the whole business by default and may narrow to
            // one office — the same figures a manager of that office sees.
            $wanted = trim((string)($_GET['branch'] ?? ''));
            if ($wanted !== '' && $wanted !== 'all') {
                $this->scoped = true;
                $this->branch = $wanted;
            }
        }

        switch ($action) {
            case 'daily':
                $this->daily();
                break;
            case 'monthly':
                $this->monthly();
                break;
            case 'agent':
                $this->agent();
                break;
            case 'net_balance':
                // The working-capital position: cash in hand, capital put in,
                // money lent out. A manager runs a branch; what the business
                // itself is holding is the owner's business alone.
                if ($role !== 'admin') {
                    json_error('The net balance is available to administrators only', 403);
                }
                $this->netBalance();
                break;
            default:
                json_error('Invalid report action. Use: daily, monthly, agent, net_balance', 400);
        }
    }

    // ────────────────────────────────────────────────────────────
    //  DAILY REPORT
    // ────────────────────────────────────────────────────────────
    private function daily(): void
    {
        $date = $_GET['date'] ?? date('Y-m-d');
        $pdo  = Database::pdo();

        // --- Today's loan collections ---
        $stmt = $pdo->prepare("
            SELECT c.id, c.receipt_number, c.loan_id, c.customer_id,
                   c.customer_name, c.loan_number, c.collection_amount,
                   c.payment_method, c.collection_date, c.agent_id,
                   c.agent_name, c.notes, c.created_at
            FROM collections c
            WHERE c.delflag = 0 " . $this->inBranch('c.customer_id') . " AND (
              c.collection_date = :d OR DATE(c.created_at) = :d2
            )
            ORDER BY c.created_at DESC
        ");
        $stmt->execute([':d' => $date, ':d2' => $date]);
        $collections = $stmt->fetchAll();
        // Cast numeric fields
        foreach ($collections as &$row) {
            $row['collection_amount'] = (float)($row['collection_amount'] ?? 0);
        }
        unset($row);

        // --- Today's fund payments ---
        $stmt = $pdo->prepare("
            SELECT fp.id, fp.fund_id, fp.fund_number, fp.customer_id,
                   fp.customer_name, fp.week_no, fp.amount,
                   fp.balance_after, fp.payment_method, fp.payment_date,
                   fp.agent_id, fp.agent_name, fp.notes, fp.created_at
            FROM fund_payments fp
            WHERE fp.delflag = 0 " . $this->inBranch('fp.customer_id') . " AND (
              fp.payment_date = :d OR DATE(fp.created_at) = :d2
            )
            ORDER BY fp.created_at DESC
        ");
        $stmt->execute([':d' => $date, ':d2' => $date]);
        $fundPayments = $stmt->fetchAll();
        foreach ($fundPayments as &$row) {
            $row['amount']        = (float)($row['amount'] ?? 0);
            $row['balance_after'] = (float)($row['balance_after'] ?? 0);
        }
        unset($row);

        // --- New loans created today ---
        $stmt = $pdo->prepare("
            SELECT l.id, l.loan_number, l.customer_id, l.customer_name,
                   l.loan_amount, l.interest_percentage, l.loan_type,
                   l.status, l.assigned_agent, l.agent_name, l.emi,
                   l.total_interest, l.total_repayment, l.outstanding_balance,
                   l.created_at
            FROM loans l
            WHERE l.delflag = 0 " . $this->inBranch('l.customer_id') . " AND DATE(l.created_at) = :d
            ORDER BY l.created_at DESC
        ");
        $stmt->execute([':d' => $date]);
        $newLoans = $stmt->fetchAll();
        foreach ($newLoans as &$row) {
            $row['loan_amount']         = (float)($row['loan_amount'] ?? 0);
            $row['interest_percentage'] = (float)($row['interest_percentage'] ?? 0);
            $row['emi']                 = (float)($row['emi'] ?? 0);
            $row['total_interest']      = (float)($row['total_interest'] ?? 0);
            $row['total_repayment']     = (float)($row['total_repayment'] ?? 0);
            $row['outstanding_balance'] = (float)($row['outstanding_balance'] ?? 0);
        }
        unset($row);

        // --- Aggregated summary ---
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(collection_amount), 0) AS total_collected,
                   COUNT(*) AS collection_count
            FROM collections
            WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND (
              collection_date = :d OR DATE(created_at) = :d2
            )
        ");
        $stmt->execute([':d' => $date, ':d2' => $date]);
        $collSummary = $stmt->fetch();

        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(amount), 0) AS total_fund_collected,
                   COUNT(*) AS fund_payment_count
            FROM fund_payments
            WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND (
              payment_date = :d OR DATE(created_at) = :d2
            )
        ");
        $stmt->execute([':d' => $date, ':d2' => $date]);
        $fundSummary = $stmt->fetch();

        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(loan_amount), 0) AS total_disbursed,
                   COUNT(*) AS new_loan_count
            FROM loans
            WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND DATE(created_at) = :d
        ");
        $stmt->execute([':d' => $date]);
        $loanSummary = $stmt->fetch();

        // Overdue count as of today
        $stmt = $pdo->prepare("
            SELECT COUNT(*) AS overdue_count
            FROM loans
            WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND status = 'overdue'
        ");
        $stmt->execute();
        $overdueRow = $stmt->fetch();

        json_out([
            'date'            => $date,
            'collections'     => $collections,
            'fund_payments'   => $fundPayments,
            'new_loans'       => $newLoans,
            'summary'         => [
                'total_collected'      => (float)$collSummary['total_collected'],
                'collection_count'     => (int)$collSummary['collection_count'],
                'total_fund_collected' => (float)$fundSummary['total_fund_collected'],
                'fund_payment_count'   => (int)$fundSummary['fund_payment_count'],
                'total_disbursed'      => (float)$loanSummary['total_disbursed'],
                'new_loan_count'       => (int)$loanSummary['new_loan_count'],
                'overdue_count'        => (int)$overdueRow['overdue_count'],
            ],
        ]);
    }

    // ────────────────────────────────────────────────────────────
    //  MONTHLY REPORT
    // ────────────────────────────────────────────────────────────
    private function monthly(): void
    {
        $start = $_GET['start'] ?? date('Y-m-01');
        $end   = $_GET['end']   ?? date('Y-m-d');
        $pdo   = Database::pdo();

        // --- Range summary ---
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(loan_amount), 0)     AS disbursement,
                   COALESCE(SUM(total_interest), 0)   AS interest
            FROM loans
            WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND DATE(created_at) BETWEEN :s AND :e
        ");
        $stmt->execute([':s' => $start, ':e' => $end]);
        $loanAgg = $stmt->fetch();

        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(collection_amount), 0) AS collected,
                   COUNT(*) AS collection_count
            FROM collections
            WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND (
              (collection_date BETWEEN :s AND :e)
                 OR (collection_date IS NULL AND DATE(created_at) BETWEEN :s2 AND :e2)
            )
        ");
        $stmt->execute([':s' => $start, ':e' => $end, ':s2' => $start, ':e2' => $end]);
        $collAgg = $stmt->fetch();

        $stmt = $pdo->prepare("
            SELECT COUNT(*) AS new_customers
            FROM customers
            WHERE delflag = 0 " . $this->ownBranch() . " AND DATE(created_at) BETWEEN :s AND :e
        ");
        $stmt->execute([':s' => $start, ':e' => $end]);
        $custAgg = $stmt->fetch();

        // Active / overdue loan counts
        $stmt = $pdo->prepare("SELECT COUNT(*) AS c FROM loans WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND status = 'active'");
        $stmt->execute();
        $activeLoans = (int)$stmt->fetchColumn();

        $stmt = $pdo->prepare("SELECT COUNT(*) AS c FROM loans WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND status = 'overdue'");
        $stmt->execute();
        $overdueLoans = (int)$stmt->fetchColumn();

        // --- Collection trend (last 8 months) ---
        $collectionTrend = [];
        for ($i = 7; $i >= 0; $i--) {
            $mStart = date('Y-m-01', strtotime("-$i months"));
            $mEnd   = date('Y-m-t',  strtotime("-$i months"));
            $label  = date('M y',    strtotime("-$i months"));

            $stmt = $pdo->prepare("
                SELECT COALESCE(SUM(collection_amount), 0) AS total
                FROM collections
                WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND (
                  (collection_date BETWEEN :s AND :e)
                     OR (collection_date IS NULL AND DATE(created_at) BETWEEN :s2 AND :e2)
                )
            ");
            $stmt->execute([':s' => $mStart, ':e' => $mEnd, ':s2' => $mStart, ':e2' => $mEnd]);
            $collectionTrend[] = [
                'label' => $label,
                'value' => (float)$stmt->fetchColumn(),
            ];
        }

        // --- Disbursement by month (last 6 months) ---
        $disbursementTrend = [];
        for ($i = 5; $i >= 0; $i--) {
            $mStart = date('Y-m-01', strtotime("-$i months"));
            $mEnd   = date('Y-m-t',  strtotime("-$i months"));
            $label  = date('M y',    strtotime("-$i months"));

            $stmt = $pdo->prepare("
                SELECT COALESCE(SUM(loan_amount), 0) AS total
                FROM loans
                WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND DATE(created_at) BETWEEN :s AND :e
            ");
            $stmt->execute([':s' => $mStart, ':e' => $mEnd]);
            $disbursementTrend[] = [
                'label' => $label,
                'value' => (float)$stmt->fetchColumn(),
            ];
        }

        json_out([
            'start'   => $start,
            'end'     => $end,
            'summary' => [
                'disbursement'    => (float)$loanAgg['disbursement'],
                'interest'        => (float)$loanAgg['interest'],
                'collected'       => (float)$collAgg['collected'],
                'collection_count'=> (int)$collAgg['collection_count'],
                'new_customers'   => (int)$custAgg['new_customers'],
                'active_loans'    => $activeLoans,
                'overdue_loans'   => $overdueLoans,
            ],
            'collection_trend'    => $collectionTrend,
            'disbursement_trend'  => $disbursementTrend,
        ]);
    }

    // ────────────────────────────────────────────────────────────
    //  AGENT PERFORMANCE
    // ────────────────────────────────────────────────────────────
    private function agent(): void
    {
        $start = $_GET['start'] ?? date('Y-m-01');
        $end   = $_GET['end']   ?? date('Y-m-d');
        $pdo   = Database::pdo();

        // Get all agents
        $stmt = $pdo->prepare("
            SELECT id, full_name
            FROM profiles
            WHERE delflag = 0 " . $this->ownBranch() . " AND role = 'agent' AND status = 'active'
            ORDER BY full_name ASC
        ");
        $stmt->execute();
        $agents = $stmt->fetchAll();

        $rows = [];
        foreach ($agents as $ag) {
            $agentId = $ag['id'];

            // Assigned customers
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE assigned_agent = :a AND delflag = 0 " . $this->ownBranch() . "");
            $stmt->execute([':a' => $agentId]);
            $assigned = (int)$stmt->fetchColumn();

            // Collections in date range
            $stmt = $pdo->prepare("
                SELECT COUNT(*) AS cnt, COALESCE(SUM(collection_amount), 0) AS total
                FROM collections
                WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND (
                  agent_id = :a
                    AND ((collection_date BETWEEN :s AND :e)
                      OR (collection_date IS NULL AND DATE(created_at) BETWEEN :s2 AND :e2))
                )
            ");
            $stmt->execute([':a' => $agentId, ':s' => $start, ':e' => $end, ':s2' => $start, ':e2' => $end]);
            $collRow = $stmt->fetch();

            // Total loans assigned
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM loans WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND assigned_agent = :a");
            $stmt->execute([':a' => $agentId]);
            $totalLoans = (int)$stmt->fetchColumn();

            // Closed/paid loans
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM loans
                WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND assigned_agent = :a AND (status = 'closed' OR outstanding_balance <= 0)
            ");
            $stmt->execute([':a' => $agentId]);
            $paidLoans = (int)$stmt->fetchColumn();

            // Overdue loans
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM loans
                WHERE delflag = 0 " . $this->inBranch('customer_id') . " AND assigned_agent = :a AND status = 'overdue'
            ");
            $stmt->execute([':a' => $agentId]);
            $overdueLoans = (int)$stmt->fetchColumn();

            $efficiency = $totalLoans > 0 ? round(($paidLoans / $totalLoans) * 100) : 0;

            $rows[] = [
                'id'           => $agentId,
                'name'         => $ag['full_name'],
                'assigned'     => $assigned,
                'coll_count'   => (int)$collRow['cnt'],
                'coll_sum'     => (float)$collRow['total'],
                'total_loans'  => $totalLoans,
                'paid_loans'   => $paidLoans,
                'overdue_loans'=> $overdueLoans,
                'efficiency'   => $efficiency,
            ];
        }

        // Sort by collection sum descending
        usort($rows, fn($a, $b) => $b['coll_sum'] <=> $a['coll_sum']);

        // Agent collection chart data
        $chart = array_map(fn($r) => [
            'label' => explode(' ', $r['name'])[0],
            'value' => $r['coll_sum'],
        ], $rows);

        json_out([
            'start' => $start,
            'end'   => $end,
            'agents' => $rows,
            'chart'  => $chart,
        ]);
    }

    // ────────────────────────────────────────────────────────────
    //  NET BALANCE AGGREGATES
    // ────────────────────────────────────────────────────────────
    private function netBalance(): void
    {
        json_out(AccountLedger::getRealtimeSummary());
    }
}
