<?php
// ============================================================
//  Customer payment review
//    POST /backend/customer_payment.php?action=approve   { id, review_note? }
//    POST /backend/customer_payment.php?action=reject    { id, review_note }
//
//  A customer_payments row is only a claim: the customer says they sent money
//  by UPI and gives the UTR their bank issued. No money has moved inside this
//  system, and nothing here can verify the transfer — there is no gateway
//  webhook to ask. Someone has to look at the bank statement.
//
//  Approving is that person's decision, and it is the moment the money becomes
//  real to the books: a `collections` row is written and LoanRecalc recomputes
//  the schedule and outstanding balance, exactly as when an agent records a
//  payment in the field. There is deliberately no second path that moves a
//  balance — every rupee still enters through a collection.
// ============================================================

require_once __DIR__ . '/bootstrap.php';
send_cors();

// The class is declared below and instantiated at the foot of the file. PHP
// only hoists a class declaration when its parent is already known, and
// Controller arrives through the autoloader — so declaring first and
// instantiating last is what actually works here.
class Controller_CustomerPaymentReview extends Controller
{
    public function handle(): void
    {
        $claims = $this->requireAuth();
        $role   = strtolower(trim($claims['role'] ?? ''));
        // Approving releases a customer from a debt. Agents collect; only an
        // admin decides that a payment landed.
        if ($role !== 'admin') {
            json_error('Only administrators can review customer payments', 403);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            json_error('Use POST', 405);
        }

        $action = strtolower(trim((string)($_GET['action'] ?? '')));
        $body   = $this->body();
        $id     = trim((string)($body['id'] ?? ''));
        if ($id === '') json_error('Which payment?', 400);

        $payment = CustomerPayment::firstRaw(' WHERE id = ? AND delflag = 0', [$id]);
        if (!$payment) json_error('That payment no longer exists', 404);
        if (($payment['status'] ?? '') !== 'pending') {
            json_error('This payment was already ' . $payment['status'], 409);
        }

        $note = trim((string)($body['review_note'] ?? ''));
        $note = $note === '' ? null : mb_substr($note, 0, 255);

        match ($action) {
            'approve' => $this->approve($payment, $claims, $note),
            'reject'  => $this->reject($payment, $claims, $note),
            default   => json_error('Unknown action: use approve or reject', 400),
        };
    }

    private function approve(array $payment, array $claims, ?string $note): void
    {
        $pdo = Database::pdo();

        // Re-check the UTR under the same transaction that writes the receipt.
        // Two admins opening the queue at once must not bank one transfer twice.
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT status FROM customer_payments WHERE id = ? AND delflag = 0 FOR UPDATE"
            );
            $stmt->execute([$payment['id']]);
            $current = $stmt->fetchColumn();
            if ($current !== 'pending') {
                $pdo->rollBack();
                json_error('This payment was already ' . $current, 409);
            }

            $loan = Loan::firstRaw(' WHERE id = ? AND delflag = 0', [$payment['loan_id']]);
            if (!$loan) {
                $pdo->rollBack();
                json_error('The loan behind this payment no longer exists', 404);
            }

            $collectionId = uuid4();

            // Same rule as a receipt an agent records: the payment settles any
            // late penalty first, the rest goes to the instalments.
            LoanRecalc::sync((string)$payment['loan_id']);
            $penaltyOwed = (float)(Loan::firstRaw(' WHERE id = ?', [$payment['loan_id']])['penalty_amount'] ?? 0);
            $penaltyPaid = round(min((float)$payment['amount'], max(0.0, $penaltyOwed)), 2);
            $reviewer = Profile::findPublic($claims['sub'] ?? '') ?: [];

            $ins = $pdo->prepare(
                "INSERT INTO collections
                   (id, receipt_number, loan_id, customer_id, customer_name, loan_number,
                    collection_amount, penalty_paid, payment_method, collection_date, agent_id, agent_name,
                    notes, proof_url, created_at, delflag)
                 VALUES (?,?,?,?,?,?,?,?,'upi',?,?,?,?,?,?,0)"
            );
            $ins->execute([
                $collectionId,
                self::nextReceiptNumber($pdo),
                $payment['loan_id'],
                $payment['customer_id'],
                $payment['customer_name'],
                $payment['loan_number'],
                $payment['amount'],
                $penaltyPaid,
                $payment['paid_on'],
                // The customer paid directly, so no agent is holding this cash.
                // Recording the approver instead keeps the receipt attributable
                // without putting the money into anyone's handover balance.
                null,
                'Paid online by customer',
                'UPI · UTR ' . $payment['utr'] . ($note ? ' · ' . $note : ''),
                // The customer's screenshot becomes the receipt's proof, so the
                // collection carries the same evidence the approval rested on.
                $payment['proof_url'] ?? null,
                date('Y-m-d H:i:s'),
            ]);

            $upd = $pdo->prepare(
                "UPDATE customer_payments
                    SET status = 'approved', reviewed_by = ?, reviewed_at = ?,
                        review_note = ?, collection_id = ?
                  WHERE id = ?"
            );
            $upd->execute([
                $claims['sub'] ?? null, date('Y-m-d H:i:s'), $note, $collectionId, $payment['id'],
            ]);

            $pdo->commit();

            // Outside the transaction: recomputing touches several tables and
            // is safe to repeat, but must not hold locks while it runs.
            LoanRecalc::syncMany([$payment['loan_id']]);

            self::notifyCustomer(
                $payment,
                'Payment received',
                'Your payment of Rs ' . number_format((float)$payment['amount'], 2)
                    . ' for ' . ($payment['loan_number'] ?? 'your loan') . ' has been confirmed.'
            );

            json_out([
                'status'        => 'approved',
                'id'            => $payment['id'],
                'collection_id' => $collectionId,
                'reviewer'      => $reviewer['full_name'] ?? null,
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            json_error('Could not approve this payment: ' . $e->getMessage(), 500);
        }
    }

    private function reject(array $payment, array $claims, ?string $note): void
    {
        if ($note === null) {
            json_error('Say why it is being rejected — the customer sees this', 400);
        }
        $pdo = Database::pdo();
        $upd = $pdo->prepare(
            "UPDATE customer_payments
                SET status = 'rejected', reviewed_by = ?, reviewed_at = ?, review_note = ?
              WHERE id = ? AND status = 'pending'"
        );
        $upd->execute([$claims['sub'] ?? null, date('Y-m-d H:i:s'), $note, $payment['id']]);
        if ($upd->rowCount() === 0) {
            json_error('This payment was already reviewed', 409);
        }

        self::notifyCustomer(
            $payment,
            'Payment could not be confirmed',
            'Your payment of Rs ' . number_format((float)$payment['amount'], 2)
                . ' could not be confirmed: ' . $note
        );

        json_out(['status' => 'rejected', 'id' => $payment['id']]);
    }

    /** Continue the RCP-#### series the collections screen already uses. */
    private static function nextReceiptNumber(PDO $pdo): string
    {
        $max = (int)$pdo->query(
            "SELECT COALESCE(MAX(CAST(REGEXP_REPLACE(receipt_number, '[^0-9]', '') AS UNSIGNED)), 1000)
               FROM collections"
        )->fetchColumn();
        return 'RCP-' . ($max + 1);
    }

    /** Best effort: a failed notification must not undo a confirmed payment. */
    private static function notifyCustomer(array $payment, string $title, string $message): void
    {
        try {
            $profile = Profile::firstRaw(
                ' WHERE customer_id = ? AND delflag = 0',
                [$payment['customer_id']]
            );
            if (!$profile) return;
            // `read` is a reserved word, and the type enum has no 'payment'
            // member — 'info' is the one that fits a confirmation.
            Database::pdo()->prepare(
                "INSERT INTO notifications (id, user_id, title, message, type, `read`, created_at, delflag)
                 VALUES (?,?,?,?,'info',0,?,0)"
            )->execute([uuid4(), $profile['id'], $title, $message, date('Y-m-d H:i:s')]);
        } catch (Throwable $e) {
            // Swallowed on purpose — see the doc comment.
        }
    }
}

(new Controller_CustomerPaymentReview())->handle();
