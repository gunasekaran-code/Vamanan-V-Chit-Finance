<?php
/**
 * Authoritative loan recalculation — the single source of truth for a loan's
 * live figures (repayment schedule, outstanding balance, monthly interest).
 *
 * This used to run only in the browser (frontend/src/schedule.ts), so a
 * collection recorded from anywhere else — the agent app, a direct API call, an
 * import, a second tab — left the loan card showing stale numbers. Running it
 * here, inside the request that writes the payment, makes the database itself
 * correct so every client reads live data.
 *
 * Idempotent: it always recomputes from the current set of collections, so it
 * stays right after a payment is edited or deleted.
 */
class LoanRecalc
{
    /** Recompute every loan touched by a set of loan ids. */
    public static function syncMany(array $loanIds): void
    {
        $loanIds = array_unique(array_filter($loanIds));
        foreach ($loanIds as $id) {
            try {
                self::sync((string)$id);
            } catch (\Throwable $e) {
                // A recalc failure must never fail the payment that triggered it.
                error_log('LoanRecalc failed for loan ' . $id . ': ' . $e->getMessage());
            }
        }

        // A payment can close a loan or push it overdue, which changes what
        // the customer directory should show next to that customer.
        if ($loanIds) {
            Customer::recalcLoanStatus(Customer::idsForLoans(array_values($loanIds)));
        }
    }

    public static function sync(string $loanId): void
    {
        if ($loanId === '') return;
        $pdo = Database::pdo();

        $stmt = $pdo->prepare('SELECT * FROM `loans` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$loanId]);
        $loan = $stmt->fetch();
        if (!$loan) return;

        $stmt = $pdo->prepare(
            'SELECT `collection_amount`, `penalty_paid`, `notes`, `collection_date`
               FROM `collections` WHERE `loan_id` = ? AND `delflag` = 0
              ORDER BY `collection_date` ASC, `created_at` ASC'
        );
        $stmt->execute([$loanId]);
        $collections = $stmt->fetchAll();

        $stmt = $pdo->prepare(
            // delflag = 0 matters here: the schedule screen reads through
            // rest.php, which hides deleted rows, so summing them here made
            // the Total Due tile disagree with the instalments listed below it.
            'SELECT * FROM `repayment_schedule` WHERE `loan_id` = ? AND `delflag` = 0 ORDER BY `installment_no` ASC'
        );
        $stmt->execute([$loanId]);
        $rows = $stmt->fetchAll();

        if (($loan['loan_type'] ?? '') === 'monthly_interest') {
            self::syncMonthlyInterest($pdo, $loan, $collections, $rows);
        } else {
            self::syncRegular($pdo, $loan, $collections, $rows);
        }
    }

    private static function round2(float $n): float
    {
        return round($n, 2);
    }

    /**
     * Split one payment into principal / interest using the note the collector
     * chose in the UI ("Principal Part-Payment", "Monthly Interest Payment").
     * Unlabelled payments settle the current month's interest first and only
     * then bite into principal.
     */
    private static function classify(string $notes): string
    {
        $n = mb_strtolower($notes);
        if (str_contains($n, 'principal') || str_contains($n, "\u{0B85}\u{0B9A}\u{0BB2}\u{0BCD}") || str_contains($n, 'part-payment')) {
            return 'principal';
        }
        if (str_contains($n, 'interest') || str_contains($n, "\u{0BB5}\u{0B9F}\u{0BCD}\u{0B9F}\u{0BBF}")) {
            return 'interest';
        }
        return 'general';
    }

    /**
     * BRANCH A — Monthly interest loans (maatha vatti / மாத வட்டி).
     * Principal repayment is flexible; the monthly interest is always
     * recalculated against whatever principal is still outstanding, so paying
     * down principal immediately lowers the monthly due.
     */
    private static function syncMonthlyInterest(PDO $pdo, array $loan, array $collections, array $rows): void
    {
        $ratePct = (float)($loan['interest_percentage'] ?? 0);
        $remainingPrincipal = (float)($loan['loan_amount'] ?? 0);
        $availableInterestPaid = 0.0;

        foreach ($collections as $c) {
            // Penalty money never touches principal or interest.
            $amt = (float)($c['collection_amount'] ?? 0) - max(0.0, (float)($c['penalty_paid'] ?? 0));
            if ($amt <= 0) continue;

            switch (self::classify((string)($c['notes'] ?? ''))) {
                case 'principal':
                    $pPay = min($remainingPrincipal, $amt);
                    $remainingPrincipal = max(0.0, $remainingPrincipal - $pPay);
                    $availableInterestPaid += ($amt - $pPay);
                    break;

                case 'interest':
                    $availableInterestPaid += $amt;
                    break;

                default:
                    $curMonthlyInterest = self::round2($remainingPrincipal * ($ratePct / 100));
                    if ($amt <= $curMonthlyInterest) {
                        $availableInterestPaid += $amt;
                    } else {
                        $availableInterestPaid += $curMonthlyInterest;
                        $excess = $amt - $curMonthlyInterest;
                        $pPay = min($remainingPrincipal, $excess);
                        $remainingPrincipal = max(0.0, $remainingPrincipal - $pPay);
                        $availableInterestPaid += ($excess - $pPay);
                    }
                    break;
            }
        }

        $remainingPrincipal = self::round2($remainingPrincipal);
        $newMonthlyInterest = $remainingPrincipal > 0
            ? self::round2($remainingPrincipal * ($ratePct / 100))
            : 0.0;

        self::writeInterestSchedule($pdo, $rows, $remainingPrincipal, $newMonthlyInterest, $availableInterestPaid);

        // For this loan type the real debt is the remaining principal, and the
        // emi column carries the *current* monthly interest.
        self::writeLoan($pdo, $loan, $remainingPrincipal, $newMonthlyInterest);
    }

    private static function writeInterestSchedule(
        PDO $pdo,
        array $rows,
        float $remainingPrincipal,
        float $newMonthlyInterest,
        float $interestPool
    ): void {
        if (!$rows) return;
        $today = date('Y-m-d');

        foreach ($rows as $r) {
            $oldEmi = (float)($r['emi_amount'] ?? 0);
            $targetEmi = $newMonthlyInterest;
            $paid = 0.0;
            $balance = 0.0;
            $status = 'pending';

            if ($oldEmi > 0 && $interestPool >= $oldEmi) {
                // Historical instalment already settled — keep it as billed.
                $paid = $oldEmi;
                $targetEmi = $oldEmi;
                $status = 'paid';
                $interestPool -= $oldEmi;
            } elseif ($interestPool > 0) {
                $paid = $interestPool;
                $balance = max(0.0, self::round2($newMonthlyInterest - $paid));
                $status = 'partial';
                $interestPool = 0.0;
            } elseif ($remainingPrincipal <= 0.01) {
                // Principal is cleared, so no further interest can accrue.
                $targetEmi = 0.0;
                $status = 'paid';
            } else {
                $balance = $newMonthlyInterest;
                $status = (!empty($r['due_date']) && $r['due_date'] < $today) ? 'overdue' : 'pending';
            }

            $paid = self::round2($paid);
            $targetEmi = self::round2($targetEmi);
            $balance = self::round2($balance);

            if ((float)$r['emi_amount'] !== $targetEmi
                || (float)$r['paid_amount'] !== $paid
                || (float)$r['balance'] !== $balance
                || $r['status'] !== $status
            ) {
                $pdo->prepare(
                    'UPDATE `repayment_schedule`
                        SET `emi_amount` = ?, `paid_amount` = ?, `balance` = ?, `status` = ?
                      WHERE `id` = ?'
                )->execute([$targetEmi, $paid, $balance, $status, $r['id']]);
            }
        }
    }

    /**
     * Penalty one overdue instalment has run up by $asOf (a Y-m-d date).
     *
     *   weekly  — a flat amount per missed week (manual, or 1% of principal, min ₹100)
     *   daily   — a flat amount per missed day, when the loan has penalty enabled.
     *             Each day is its own instalment, so charging days-overdue × rate
     *             on every one of them would compound far past the debt.
     *   monthly — rate × days the instalment has been overdue, when enabled.
     */
    public static function penaltyFor(array $loan, ?string $dueDate, string $asOf): float
    {
        if (empty($dueDate) || $dueDate >= $asOf) return 0.0;

        $type = $loan['loan_type'] ?? '';
        if ($type === 'weekly') {
            return self::weeklyPenaltyRate($loan);
        }

        $rate = (float)($loan['penalty_rate_per_day'] ?? 0);
        if (empty($loan['penalty_enabled']) || $rate <= 0) return 0.0;

        if ($type === 'daily') {
            return self::round2($rate);
        }
        $days = max(0, (int)((strtotime($asOf) - strtotime($dueDate)) / 86400));
        return self::round2($days * $rate);
    }

    /**
     * Weekly penalty per missed week. A manually entered penalty_per_week wins;
     * 0 falls back to the original automatic rate (1% of principal, min ₹100)
     * so loans created before the column existed are unaffected.
     */
    public static function weeklyPenaltyRate(array $loan): float
    {
        $manual = (float)($loan['penalty_per_week'] ?? 0);
        if ($manual > 0) return self::round2($manual);
        $amount = (float)($loan['loan_amount'] ?? 0);
        return $amount > 0 ? max(100.0, self::round2($amount * 0.01)) : 0.0;
    }

    /**
     * BRANCH B — Monthly EMI, weekly and daily loans.
     *
     * Collections are replayed in date order. On each one, its penalty_paid
     * share settles the penalty then owed on the overdue instalments (oldest
     * first), and the rest cascades over the instalments oldest-first.
     *
     * An instalment's penalty is what it has accrued while unpaid, less what
     * was collected against it. Once the instalment itself is paid its penalty
     * stops — that was always the behaviour, and it is what lets an admin
     * waive a penalty by recording a payment with penalty_paid = 0.
     */
    private static function syncRegular(PDO $pdo, array $loan, array $collections, array $rows): void
    {
        // Without a generated schedule there is nothing to cascade over, but the
        // loan balance must still track payments.
        if (!$rows) {
            $totalCollected = 0.0;
            foreach ($collections as $c) {
                $totalCollected += (float)($c['collection_amount'] ?? 0) - max(0.0, (float)($c['penalty_paid'] ?? 0));
            }
            $totalDue = (float)($loan['total_repayment'] ?? 0);
            if ($totalDue <= 0) $totalDue = (float)($loan['loan_amount'] ?? 0);
            self::writeLoan($pdo, $loan, max(0.0, self::round2($totalDue - $totalCollected)), null, 0.0);
            return;
        }

        $today = date('Y-m-d');
        $n = count($rows);
        $rowPaid = array_fill(0, $n, 0.0);
        $rowPenaltyPaid = array_fill(0, $n, 0.0);

        // Apply principal money to the instalments oldest-first.
        $applyPrincipal = function (float $money) use (&$rowPaid, $rows, $n): float {
            for ($i = 0; $i < $n && $money > 0.0001; $i++) {
                $gap = (float)($rows[$i]['emi_amount'] ?? 0) - $rowPaid[$i];
                if ($gap <= 0) continue;
                $take = min($gap, $money);
                $rowPaid[$i] += $take;
                $money -= $take;
            }
            return $money;
        };

        $surplus = 0.0;
        foreach ($collections as $c) {
            $amt = max(0.0, (float)($c['collection_amount'] ?? 0));
            $penShare = min($amt, max(0.0, (float)($c['penalty_paid'] ?? 0)));
            $pen = $penShare;
            $asOf = (string)($c['collection_date'] ?? $today);
            if ($asOf === '') $asOf = $today;

            // Settle the penalty owed on that date, oldest instalment first.
            for ($i = 0; $i < $n && $pen > 0.0001; $i++) {
                $emi = (float)($rows[$i]['emi_amount'] ?? 0);
                if ($rowPaid[$i] >= $emi) continue;
                $owed = self::penaltyFor($loan, $rows[$i]['due_date'] ?? null, $asOf) - $rowPenaltyPaid[$i];
                if ($owed <= 0) continue;
                $take = min($owed, $pen);
                $rowPenaltyPaid[$i] += $take;
                $pen -= $take;
            }

            // Penalty share beyond what was owed is still money received:
            // it goes to the instalments rather than vanishing.
            $surplus += $applyPrincipal($amt - $penShare + $pen);
        }
        if ($surplus > 0.01) {
            error_log(sprintf('LoanRecalc: loan %s overpaid by %.2f', $loan['loan_number'] ?? $loan['id'], $surplus));
        }

        $totalBalance = 0.0;
        $totalPenalty = 0.0;
        $hasOverdue = false;

        foreach ($rows as $i => $r) {
            $emi = (float)($r['emi_amount'] ?? 0);
            $paid = $rowPaid[$i];
            $balance = self::round2($emi - $paid);

            $penalty = 0.0;
            if ($paid < $emi) {
                $penalty = max(0.0, self::round2(self::penaltyFor($loan, $r['due_date'] ?? null, $today) - $rowPenaltyPaid[$i]));
                $totalPenalty += $penalty;
                if (!empty($r['due_date']) && $r['due_date'] < $today) $hasOverdue = true;
            }

            if ($emi > 0 && $paid >= $emi) {
                $status = 'paid';
            } elseif ($paid > 0) {
                $status = 'partial';
            } elseif (!empty($r['due_date']) && $r['due_date'] < $today) {
                $status = 'overdue';
            } else {
                $status = 'pending';
            }

            $paid = self::round2($paid);
            $totalBalance = self::round2($totalBalance + $balance);

            if ((float)$r['paid_amount'] !== $paid
                || (float)$r['balance'] !== $balance
                || (float)($r['penalty_amount'] ?? 0) !== $penalty
                || $r['status'] !== $status
            ) {
                $pdo->prepare(
                    'UPDATE `repayment_schedule`
                        SET `paid_amount` = ?, `balance` = ?, `penalty_amount` = ?, `status` = ?
                      WHERE `id` = ?'
                )->execute([$paid, $balance, $penalty, $status, $r['id']]);
            }
        }

        // outstanding_balance is what is still owed ON THE LOAN — it must never
        // include the penalty. Folding penalty in made "Remaining Loan Balance"
        // climb past the total repayment (a ₹1,30,000 loan reading ₹2,32,860), and
        // it is a figure that should only ever fall as the borrower pays.
        // The penalty is kept in penalty_amount and shown beside it as
        // "Total Due + Penalty".
        $finalOutstanding = self::round2($totalBalance);

        // Safety net: the balance cannot exceed what the loan was ever worth.
        // If it does, the schedule itself is wrong (historically, duplicated
        // rows from repeated regeneration) — clamp so the books stay sane and
        // leave a trace to find the cause.
        $ceiling = (float)($loan['total_repayment'] ?? 0);
        if ($ceiling <= 0) $ceiling = (float)($loan['loan_amount'] ?? 0);
        if ($ceiling > 0 && $finalOutstanding > $ceiling + 0.01) {
            error_log(sprintf(
                'LoanRecalc: loan %s balance %.2f exceeds total repayment %.2f (%d schedule rows) - clamping',
                $loan['loan_number'] ?? $loan['id'], $finalOutstanding, $ceiling, count($rows)
            ));
            $finalOutstanding = self::round2($ceiling);
        }

        self::writeLoan($pdo, $loan, $finalOutstanding, null, self::round2($totalPenalty), $hasOverdue);
    }

    /**
     * Persist the loan's outstanding balance, optional emi, penalty_amount, and derived status.
     *
     * $hasOverdue, when known, lets a loan leave "overdue" once it is caught up:
     * before, nothing moved it back, so a borrower who cleared every arrear
     * and penalty still showed as overdue everywhere.
     */
    private static function writeLoan(PDO $pdo, array $loan, float $outstanding, ?float $emi, float $penaltyAmount = 0.0, ?bool $hasOverdue = null): void
    {
        $set = ['`outstanding_balance` = ?', '`penalty_amount` = ?'];
        $binds = [$outstanding, $penaltyAmount];

        if ($emi !== null) {
            $set[] = '`emi` = ?';
            $binds[] = $emi;
        }

        $status = $loan['status'] ?? '';
        if ($outstanding <= 0.01 && $status !== 'closed') {
            $set[] = '`status` = ?';
            $binds[] = 'closed';
        } elseif ($outstanding > 0.01 && $status === 'closed') {
            $set[] = '`status` = ?';
            $binds[] = 'active';
        } elseif ($penaltyAmount > 0 && $status !== 'closed') {
            $set[] = '`status` = ?';
            $binds[] = 'overdue';
        } elseif ($hasOverdue === false && $status === 'overdue') {
            $set[] = '`status` = ?';
            $binds[] = 'active';
        }

        $binds[] = $loan['id'];
        $pdo->prepare('UPDATE `loans` SET ' . implode(', ', $set) . ' WHERE `id` = ?')->execute($binds);
    }
}
