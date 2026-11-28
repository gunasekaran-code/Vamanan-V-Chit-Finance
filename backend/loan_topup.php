<?php
// ============================================================
//  Loan top-up
//    GET  /backend/loan_topup.php?loan_id=<id>        → top-up history, newest first
//    POST /backend/loan_topup.php?action=preview      { loan_id, amount, installments?, topup_date?,
//                                                       interest_percentage? }
//    POST /backend/loan_topup.php?action=create       { …the same, payment_method?, notes? }
//
//  `installments` is the instalments to spread over — on a monthly-interest
//  loan, the months of interest left. `interest_percentage` prices the top-up;
//  on a monthly-interest loan it becomes the loan's rate from the top-up date,
//  and amount may then be 0 to change only the rate or the months.
//
//  Preview and create run the same LoanTopup::plan(), so the figures shown
//  before confirming are the figures written. Lending more money is the same
//  decision as originating a loan, so only an admin, or a manager for a
//  customer of their own branch, may top up. Anyone who can see the loan can
//  read its history — a customer sees their own.
// ============================================================

require_once __DIR__ . '/bootstrap.php';
send_cors();

// Declared first, instantiated at the foot: Controller arrives through the
// autoloader, so PHP cannot hoist this class (see customer_payment.php).
class Controller_LoanTopup extends Controller
{
    public function handle(): void
    {
        $claims = $this->requireAuth();
        $role   = strtolower(trim($claims['role'] ?? ''));
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($method === 'GET') {
            $this->history($claims, $role);
            return;
        }
        if ($method !== 'POST') json_error('Use GET or POST', 405);

        if (!sees_whole_book($role)) {
            json_error('Only admins or managers can top up a loan', 403);
        }

        $body   = $this->body();
        $loan   = $this->loanFor((string)($body['loan_id'] ?? ''), $claims, $role);
        $status = $loan['status'] ?? '';
        if (!in_array($status, ['active', 'overdue'], true)) {
            json_error('Only an active or overdue loan can be topped up', 400);
        }

        $amount = round((float)($body['amount'] ?? 0), 2);
        if ($amount < 0) json_error('The top-up amount cannot be negative', 400);

        $rate = null;
        if (isset($body['interest_percentage']) && $body['interest_percentage'] !== '' && $body['interest_percentage'] !== null) {
            $rate = round((float)$body['interest_percentage'], 2);
            if ($rate < 0 || $rate > 100) json_error('Interest rate must be between 0 and 100%', 400);
        }

        $date = trim((string)($body['topup_date'] ?? ''));
        if ($date === '') $date = date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            json_error('Top-up date must be YYYY-MM-DD', 400);
        }

        $installments = isset($body['installments']) && $body['installments'] !== '' && $body['installments'] !== null
            ? (int)$body['installments'] : null;
        if ($installments !== null && ($installments < 1 || $installments > 1000)) {
            json_error('Spread the top-up over 1 to 1000 instalments', 400);
        }

        // Only a monthly-interest loan can be re-termed without new money —
        // anywhere else a zero top-up would just reshuffle the instalments.
        if ($amount <= 0) {
            $retermed = ($loan['loan_type'] ?? '') === 'monthly_interest'
                && (($rate !== null && abs($rate - (float)$loan['interest_percentage']) > 0.001) || $installments !== null);
            if (!$retermed) json_error('Enter the top-up amount', 400);
        }

        $action = strtolower(trim((string)($_GET['action'] ?? 'preview')));
        match ($action) {
            'preview' => $this->preview($loan, $amount, $installments, $date, $rate),
            'create'  => $this->create($loan, $amount, $installments, $date, $rate, $body, $claims),
            default   => json_error('Unknown action: use preview or create', 400),
        };
    }

    /** The loan, provided this user may act on it; exits otherwise. */
    private function loanFor(string $loanId, array $claims, string $role): array
    {
        if ($loanId === '') json_error('Which loan?', 400);
        $loan = Loan::firstRaw(' WHERE id = ? AND delflag = 0', [$loanId]);
        if (!$loan) json_error('That loan no longer exists', 404);

        $userId = $claims['sub'] ?? null;
        if ($role === 'manager') {
            $branch = BranchScope::branchOf($userId);
            $cust = $loan['customer_id']
                ? Customer::firstRaw(' WHERE id = ? AND delflag = 0', [$loan['customer_id']])
                : null;
            if ($branch === null || !$cust || ($cust['branch_id'] ?? null) !== $branch) {
                json_error('That loan is not in your branch', 403);
            }
        } elseif ($role === 'agent') {
            if (($loan['assigned_agent'] ?? null) !== $userId) json_error('That loan is not assigned to you', 403);
        } elseif ($role === 'customer') {
            $me = Profile::firstRaw(' WHERE id = ?', [$userId]);
            if (!$me || ($me['customer_id'] ?? null) !== ($loan['customer_id'] ?? null)) {
                json_error('That loan is not yours', 403);
            }
        } elseif ($role !== 'admin') {
            json_error('Not allowed', 403);
        }
        return $loan;
    }

    /** Live schedule rows, after bringing the loan up to date. */
    private function rows(string $loanId): array
    {
        LoanRecalc::sync($loanId);
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM repayment_schedule WHERE loan_id = ? AND delflag = 0 ORDER BY installment_no ASC'
        );
        $stmt->execute([$loanId]);
        return $stmt->fetchAll();
    }

    private function preview(array $loan, float $amount, ?int $installments, string $date, ?float $rate): void
    {
        $rows = $this->rows($loan['id']);
        $loan = Loan::firstRaw(' WHERE id = ?', [$loan['id']]);
        json_out(LoanTopup::summary(LoanTopup::plan($loan, $rows, $amount, $installments, $date, $rate)));
    }

    private function create(array $loan, float $amount, ?int $installments, string $date, ?float $rate, array $body, array $claims): void
    {
        $pdo = Database::pdo();
        $me  = Profile::findPublic($claims['sub'] ?? '') ?: [];

        $pdo->beginTransaction();
        try {
            // Lock the loan so two top-ups, or a top-up and a collection's
            // recalc, cannot rebuild the schedule at the same time.
            $pdo->prepare('SELECT id FROM loans WHERE id = ? FOR UPDATE')->execute([$loan['id']]);
            $rows = $this->rows($loan['id']);
            $loan = Loan::firstRaw(' WHERE id = ?', [$loan['id']]);

            $plan = LoanTopup::plan($loan, $rows, $amount, $installments, $date, $rate);
            $notes = trim((string)($body['notes'] ?? ''));
            $method = strtolower(trim((string)($body['payment_method'] ?? 'cash')));
            $saved = LoanTopup::apply($pdo, $loan, $plan, [
                'topup_date'      => $date,
                'payment_method'  => in_array($method, ['cash', 'upi', 'bank', 'cheque'], true) ? $method : 'cash',
                'notes'           => $notes === '' ? null : mb_substr($notes, 0, 1000),
                'created_by'      => $claims['sub'] ?? null,
                'created_by_name' => $me['full_name'] ?? null,
            ]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Loan top-up failed for ' . $loan['id'] . ': ' . $e->getMessage());
            json_error('Could not top up the loan: ' . $e->getMessage(), 500);
        }

        // Outside the transaction, as after a collection: settle the balance,
        // statuses and penalties from the rebuilt schedule.
        LoanRecalc::syncMany([$loan['id']]);
        self::notifyCustomer($loan, $plan);

        json_out([
            'topup' => $saved,
            'plan'  => LoanTopup::summary($plan),
            'loan'  => Loan::firstRaw(' WHERE id = ?', [$loan['id']]),
        ], 201);
    }

    private function history(array $claims, string $role): void
    {
        $loanId = trim((string)($_GET['loan_id'] ?? ''));
        $this->loanFor($loanId, $claims, $role);
        $stmt = Database::pdo()->prepare(
            'SELECT t.*, l.loan_type FROM loan_topups t JOIN loans l ON l.id = t.loan_id
              WHERE t.loan_id = ? AND t.delflag = 0 ORDER BY t.topup_date DESC, t.created_at DESC'
        );
        $stmt->execute([$loanId]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            foreach ($r as $k => $v) {
                if (is_string($v) && is_numeric($v) && !in_array($k, ['id', 'loan_id', 'loan_number', 'customer_id', 'created_by', 'topup_date', 'loan_type'], true)) {
                    $r[$k] = (float)$v;
                }
            }
            $out[] = $r;
        }
        json_out($out);
    }

    /** Best effort: a failed notification must not undo a recorded top-up. */
    private static function notifyCustomer(array $loan, array $plan): void
    {
        try {
            if (empty($loan['customer_id'])) return;
            $profile = Profile::firstRaw(' WHERE customer_id = ? AND delflag = 0', [$loan['customer_id']]);
            if (!$profile) return;
            $msg = 'Your loan ' . ($loan['loan_number'] ?? '')
                . ($plan['topup_amount'] > 0 ? ' was topped up by Rs ' . number_format($plan['topup_amount'], 2) : ' terms were updated')
                . ($plan['loan_type'] === 'monthly_interest'
                    ? '. Interest ' . $plan['interest_percentage'] . '% a month: Rs ' . number_format($plan['new_emi'], 2)
                        . ' a month for ' . $plan['installments'] . ' months.'
                    : '. New instalment: Rs ' . number_format($plan['new_emi'], 2) . ' x ' . $plan['installments'] . '.');
            Database::pdo()->prepare(
                "INSERT INTO notifications (id, user_id, title, message, type, `read`, created_at, delflag)
                 VALUES (?,?,?,?,'info',0,?,0)"
            )->execute([uuid4(), $profile['id'], $plan['topup_amount'] > 0 ? 'Loan topped up' : 'Loan terms updated', $msg, date('Y-m-d H:i:s')]);
        } catch (Throwable $e) {
            // Swallowed on purpose — see the doc comment.
        }
    }
}

(new Controller_LoanTopup())->handle();
