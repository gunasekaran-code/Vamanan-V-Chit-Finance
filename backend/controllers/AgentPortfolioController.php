<?php
/**
 * An agent's book of customers — admin only.
 *
 *   GET  /backend/agents.php?action=portfolio&agent_id=<id>[&date=YYYY-MM-DD]
 *     → { agent, as_of, summary, customers: [ … ], unlinked_loans: [ … ] }
 *
 *   POST /backend/agents.php?action=attach_loan
 *     { loan_id, customer_id } → the reattached loan
 *
 * Admin, or the manager of the branch that agent works in. This is every
 * customer an agent handles together with what each still owes and whether
 * they have paid today: letting an agent open it would show them another
 * agent's book, and letting a customer open it would show them their
 * neighbours' debts. A manager already runs the office the agent collects for,
 * so the book is theirs to read — but only for their own staff, which is
 * checked against the agent's branch rather than assumed from the role.
 */
class AgentPortfolioController extends Controller
{
    public function handle(): void
    {
        $this->requireStaffWithBook();

        $action = $_GET['action'] ?? 'portfolio';
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        switch ($action) {
            case 'portfolio':
                if ($method !== 'GET') json_error('Method not allowed', 405);
                $this->portfolio();
                return;

            case 'attach_loan':
                if ($method !== 'POST') json_error('Method not allowed', 405);
                $this->attachLoan();
                return;

            default:
                json_error("Unknown agent action: $action", 404);
        }
    }

    /** The signed-in account, and its branch when that account is a manager. */
    private array $actor = [];
    private ?string $actorBranch = null;
    private bool $branchScoped = false;

    /**
     * Admin, or a manager who has a branch to manage.
     *
     * The role alone is not the permission — a manager assigned to no branch
     * runs no office, so there is no book that is theirs to read.
     */
    private function requireStaffWithBook(): array
    {
        $claims = $this->requireAuth();
        $role   = strtolower(trim($claims['role'] ?? ''));
        if ($role !== 'admin' && $role !== 'manager') {
            json_error('Admin access required', 403);
        }
        $this->actor = $claims;
        if ($role === 'manager') {
            $this->branchScoped = true;
            $this->actorBranch  = BranchScope::branchOf($claims['sub'] ?? null);
            if ($this->actorBranch === null) {
                json_error('Your account is not assigned to a branch, so it has no agents to show. Ask an admin to set your branch.', 403);
            }
        }
        return $claims;
    }

    /**
     * Refuse an agent who does not work in the manager's branch.
     *
     * "Not found" rather than "forbidden": a manager has no business learning
     * that a particular agent exists in another office.
     */
    private function assertAgentInScope(string $agentId): void
    {
        if (!$this->branchScoped) return;
        $p = Profile::firstRaw(' WHERE id = ?', [$agentId]);
        if (!$p || (string)($p['branch_id'] ?? '') !== $this->actorBranch) {
            json_error('Agent not found', 404);
        }
    }

    private function portfolio(): void
    {
        $agentId = trim((string)($_GET['agent_id'] ?? ''));
        if ($agentId === '') json_error('Which agent?', 400);
        $this->assertAgentInScope($agentId);

        $date = $_GET['date'] ?? null;
        if (is_string($date) && $date !== '') {
            $ts = strtotime($date);
            if ($ts === false) json_error('That date could not be read', 400);
            $date = date('Y-m-d', $ts);
        } else {
            $date = null;
        }

        // Loan statuses are time-based, so an instalment can fall overdue with
        // nothing having been written. Reconcile before reporting, or the book
        // shows yesterday's picture.
        try {
            Overdue::recompute();
        } catch (\Throwable $e) {
            error_log('AgentPortfolio: overdue recompute warning: ' . $e->getMessage());
        }

        json_out(AgentPortfolio::forAgent($agentId, $date));
    }

    /**
     * Put a loan whose customer went missing back on somebody's book.
     *
     * The automatic repair (relink_orphan_records) only acts where the stored
     * name matches exactly one live customer; two people with the same name are
     * left for a human, and this is that human's way in.
     */
    private function attachLoan(): void
    {
        $body       = $this->body();
        $loanId     = trim((string)($body['loan_id'] ?? ''));
        $customerId = trim((string)($body['customer_id'] ?? ''));
        if ($loanId === '' || $customerId === '') {
            json_error('Both a loan and a customer are needed', 400);
        }

        // Reattaching a loan is a write, so the customer it is being attached
        // to has to be one a manager actually runs — otherwise the read rule
        // above would be enforced while the write beside it was not.
        if ($this->branchScoped) {
            $c = Customer::select(' WHERE id = ?', [$customerId], '', ' LIMIT 1')[0] ?? null;
            if (!$c || (string)($c['branch_id'] ?? '') !== $this->actorBranch) {
                json_error('Customer not found', 404);
            }
        }

        json_out(AgentPortfolio::attachLoan($loanId, $customerId));
    }
}
