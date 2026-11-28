<?php
// Customer-initiated UPI payments (customer_payments).
//
// A customer pays from their own UPI app, so the money never passes through
// this system and nothing here can confirm it arrived — there is no gateway
// webhook. A row in this table is the customer's *claim* that they paid,
// carrying the UTR their bank issued. It moves no money.
//
// Approval is what turns a claim into a `collections` row, and only then does
// the loan's outstanding balance change. That endpoint lives in
// customer_payment.php because it has to do more than write a row.
//
//   - Read:   a customer sees only their own claims. Admins and agents see all.
//   - Create: the customer the loan belongs to. Everything that identifies the
//             payment — customer, loan number, status — is derived here, never
//             taken from the request.
//   - Update/Delete: admin only.
class CustomerPaymentController extends ResourceController
{
    public function handle(): void
    {
        $claims = $this->requireAuth();
        $role   = strtolower(trim($claims['role'] ?? ''));
        if (!$role && !empty($claims['sub'])) {
            $p = Profile::firstRaw(' WHERE id = ?', [$claims['sub']]);
            if ($p) $role = strtolower(trim($p['role'] ?? ''));
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($method === 'GET') {
            if ($role === 'customer') {
                $_GET['customer_id'] = 'eq.' . $this->ownCustomerId($claims);
            }
        } elseif ($method === 'POST') {
            if ($role !== 'customer') {
                json_error('Only a customer can submit their own payment', 403);
            }
            $this->prepareClaim($claims);
        } else {
            // An approval is not an edit: it writes a collection and recomputes
            // a loan, so it goes through customer_payment.php?action=approve.
            if ($role !== 'admin') {
                json_error('Only administrators can amend a payment record', 403);
            }
        }

        parent::handle();
    }

    /** The customer_id behind this login, or an empty answer if there is none. */
    private function ownCustomerId(array $claims): string
    {
        $profile    = Profile::findPublic($claims['sub'] ?? '');
        $customerId = $profile['customer_id'] ?? null;
        if (!$customerId) {
            json_out([]);   // a login with no linked customer owns no payments
        }
        return $customerId;
    }

    /**
     * Rebuild the request body from what the server knows.
     *
     * Only three things are taken from the customer: which loan, how much, and
     * the UTR. Identity, loan number, status and timestamps are looked up or
     * fixed here, so a hand-crafted request cannot post a payment against
     * someone else's loan or mark its own claim approved.
     */
    private function prepareClaim(array $claims): void
    {
        $customerId = $this->ownCustomerId($claims);
        $body = $this->body();
        if ($body !== [] && array_keys($body) === range(0, count($body) - 1)) {
            json_error('Submit one payment at a time', 400);
        }

        $loanId = trim((string)($body['loan_id'] ?? ''));
        if ($loanId === '') json_error('Which loan is this payment for?', 400);

        $loan = Loan::firstRaw(' WHERE id = ? AND delflag = 0', [$loanId]);
        if (!$loan)                                  json_error('That loan no longer exists', 404);
        if (($loan['customer_id'] ?? '') !== $customerId) json_error('That loan is not yours', 403);

        $amount = round((float)($body['amount'] ?? 0), 2);
        if ($amount <= 0) json_error('Enter the amount you paid', 400);
        // Overpaying is not a rounding slip — it usually means the wrong loan.
        // Late penalty is owed too, so it counts toward what may be paid.
        $outstanding = round((float)($loan['outstanding_balance'] ?? 0) + (float)($loan['penalty_amount'] ?? 0), 2);
        if ($outstanding > 0 && $amount > $outstanding) {
            json_error('That is more than the ' . number_format($outstanding, 2) . ' still outstanding on this loan', 400);
        }

        // A UPI reference (UTR/RRN) is 12 digits. It is the only handle anyone
        // has for finding this payment on a bank statement, so it has to be
        // right before the claim is worth storing.
        $utr = preg_replace('/\D+/', '', (string)($body['utr'] ?? ''));
        if (strlen($utr) !== 12) {
            json_error('Enter the 12-digit UPI reference (UTR) from your payment app', 400);
        }
        $dupe = CustomerPayment::firstRaw(' WHERE utr = ?', [$utr]);
        if ($dupe) {
            json_error('That UPI reference has already been submitted', 409);
        }

        $paidOn = trim((string)($body['paid_on'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidOn)) $paidOn = date('Y-m-d');
        if ($paidOn > date('Y-m-d')) json_error('A payment cannot be dated in the future', 400);

        $customer = Customer::firstRaw(' WHERE id = ?', [$customerId]);

        // The payment screenshot. Capped because it is stored inline as a data
        // URI: a phone photo that has not been compressed can be several MB,
        // and a row that size would slow every read of this table.
        $proof = trim((string)($body['proof_url'] ?? ''));
        if ($proof !== '') {
            if (!preg_match('#^data:image/(png|jpe?g|webp);base64,#i', $proof)) {
                json_error('The payment screenshot must be an image', 400);
            }
            if (strlen($proof) > 2_500_000) {
                json_error('That screenshot is too large — please retake it', 413);
            }
        }

        set_json_body([
            'id'            => uuid4(),
            'loan_id'       => $loanId,
            'customer_id'   => $customerId,
            'customer_name' => $customer['full_name'] ?? ($loan['customer_name'] ?? null),
            'loan_number'   => $loan['loan_number'] ?? null,
            'amount'        => $amount,
            'utr'           => $utr,
            'payer_vpa'     => self::clean($body['payer_vpa'] ?? null, 128),
            // Copied from the customer's record, not from the request: the name
            // and number on a payment claim must be the ones we already hold.
            'payer_name'    => $customer['full_name'] ?? null,
            'payer_phone'   => $customer['mobile'] ?? null,
            'proof_url'     => $proof === '' ? null : $proof,
            'paid_on'       => $paidOn,
            'status'        => 'pending',
            'note'          => self::clean($body['note'] ?? null, 255),
            'created_at'    => date('Y-m-d H:i:s'),
            'delflag'       => 0,
        ]);
    }

    /**
     * Tell the admins a payment is waiting.
     *
     * Without this the claim sat in the queue with nothing to announce it — an
     * admin had to think to go and look. Best effort: a notification that fails
     * must never cost the customer their submitted payment.
     */
    protected function afterWrite(string $method, array $rows): void
    {
        if ($method !== 'POST') return;
        try {
            $pdo    = Database::pdo();
            $admins = $pdo->query("SELECT id FROM profiles WHERE role = 'admin' AND delflag = 0")
                          ->fetchAll(PDO::FETCH_COLUMN);
            if (!$admins) return;

            $stmt = $pdo->prepare(
                "INSERT INTO notifications (id, user_id, title, message, type, `read`, created_at, delflag)
                 VALUES (?,?,?,?,'approval',0,?,0)"
            );
            foreach ($rows as $row) {
                $message = ($row['customer_name'] ?? 'A customer')
                    . ' says they paid Rs ' . number_format((float)($row['amount'] ?? 0), 2)
                    . ' for ' . ($row['loan_number'] ?? 'a loan')
                    . ' (UTR ' . ($row['utr'] ?? '') . '). Check it against the bank statement.';
                foreach ($admins as $adminId) {
                    $stmt->execute([
                        uuid4(), $adminId, 'Payment awaiting confirmation', $message, date('Y-m-d H:i:s'),
                    ]);
                }
            }
        } catch (Throwable $e) {
            // Swallowed on purpose — see the doc comment.
        }
    }

    private static function clean($value, int $max): ?string
    {
        $v = trim((string)($value ?? ''));
        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
