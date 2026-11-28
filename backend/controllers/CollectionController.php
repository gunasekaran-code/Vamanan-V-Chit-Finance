<?php
// Collections (loan repayments) with role enforcement:
//   - Read:   a customer sees only their own receipts; an agent sees the
//             collections on their loans plus any they took themselves.
//   - Create/Update: admin or agent (field agents record payments).
//   - Delete: admin only.
//   Customers can never write collections.
//
// Every write also recalculates the affected loan(s) via LoanRecalc before the
// response is sent, so the repayment schedule, outstanding balance and monthly
// interest in the database are correct the moment a payment lands — no matter
// which client wrote it.

class CollectionController extends ResourceController
{
    /** Loan ids captured before an UPDATE/DELETE changes or removes the rows. */
    private array $priorLoanIds = [];

    public function handle(): void
    {
        $claims = $this->requireAuth();
        $role   = strtolower(trim($claims['role'] ?? ''));
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($method === 'POST' || $method === 'PATCH' || $method === 'PUT') {
            if (!is_staff($role)) {
                json_error('Only admins or agents can record collections', 403);
            }
            if ($method !== 'POST') {
                // An edit can move a payment to a different loan, so remember
                // the loan it is leaving as well as the one it lands on.
                $this->priorLoanIds = $this->loanIdsMatchingFilter();
            } else {
                $this->splitPenalty();
            }
        } elseif ($method === 'DELETE') {
            if ($role !== 'admin') {
                json_error('Only admins can delete collections', 403);
            }
        }

        // A collection has no agent of its own that settles the question: it
        // belongs to whoever holds the loan, *and* to whoever took the cash and
        // still owes it at handover. AgentScope allows both.
        if ($method === 'GET') {
            AgentScope::apply($this->model::table(), $role, $claims['sub'] ?? null);
        }

        parent::handle();
    }

    protected function afterWrite(string $method, array $rows): void
    {
        $ids = $this->priorLoanIds;
        foreach ($rows as $row) {
            if (!empty($row['loan_id'])) $ids[] = $row['loan_id'];
        }
        LoanRecalc::syncMany($ids);
    }

    /**
     * Decide how much of each new receipt settles late penalty.
     *
     * A client that sends penalty_paid keeps its split (clamped to the amount;
     * 0 is how an admin waives a penalty). Otherwise the receipt pays the
     * loan's outstanding penalty first — so on a ₹1,300 due with ₹100 penalty,
     * only ₹1,400 clears the instalment, whichever app recorded the payment.
     */
    private function splitPenalty(): void
    {
        $body = $this->body();
        $isList = $body !== [] && array_keys($body) === range(0, count($body) - 1);
        $rows = $isList ? $body : [$body];

        $owed = []; // loan id => penalty still unallocated in this request
        foreach ($rows as &$row) {
            if (!is_array($row)) continue;
            $amount = max(0.0, (float)($row['collection_amount'] ?? 0));

            if (array_key_exists('penalty_paid', $row) && $row['penalty_paid'] !== null && $row['penalty_paid'] !== '') {
                $row['penalty_paid'] = round(min($amount, max(0.0, (float)$row['penalty_paid'])), 2);
                continue;
            }

            $loanId = (string)($row['loan_id'] ?? '');
            if ($loanId === '') {
                $row['penalty_paid'] = 0;
                continue;
            }
            if (!array_key_exists($loanId, $owed)) {
                // Bring the penalty up to today before splitting against it.
                LoanRecalc::sync($loanId);
                $loan = Loan::firstRaw(' WHERE id = ? AND delflag = 0', [$loanId]);
                $owed[$loanId] = max(0.0, (float)($loan['penalty_amount'] ?? 0));
            }
            $take = round(min($amount, $owed[$loanId]), 2);
            $row['penalty_paid'] = $take;
            $owed[$loanId] -= $take;
        }
        unset($row);

        set_json_body($isList ? $rows : $rows[0]);
    }

    /** Loan ids of the collections the request's filter currently matches. */
    private function loanIdsMatchingFilter(): array
    {
        $model = $this->model;
        [$where, $binds] = QueryParser::where($model::columns());
        if ($where === '') return [];

        $ids = [];
        foreach ($model::select($where, $binds) as $row) {
            if (!empty($row['loan_id'])) $ids[] = $row['loan_id'];
        }
        return $ids;
    }
}
