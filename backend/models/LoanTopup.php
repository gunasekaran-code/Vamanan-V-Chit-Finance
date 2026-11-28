<?php
/**
 * Loan top-up — extra money lent on a loan that is already running.
 *
 * Every plan here charges flat interest, so a top-up is priced exactly like a
 * small new loan on the same plan and rate, then folded into the one loan:
 *
 *   monthly EMI       interest = amount × rate% × instalments, added on top
 *   weekly            interest = amount × rate%, deducted when handed over
 *   daily (60-day)    interest = amount × rate%, added on top
 *   daily (100-day)   interest = amount × rate%, deducted when handed over
 *   monthly interest  the principal grows; the rate and the months left may
 *                     be changed too, and LoanRecalc charges the monthly
 *                     interest on the new principal at the new rate
 *
 * For the instalment plans, only the *future, untouched* instalments are
 * rebuilt: whatever they still owed plus the top-up's repayment is spread over
 * the instalments chosen, starting one period after the top-up date. Paid and
 * part-paid instalments are history and stay as they are; overdue ones stay
 * too, so a top-up never quietly forgives arrears or their penalty.
 *
 * The loan's totals move by exactly the top-up's figures, which is what keeps
 * Cash In Hand right: AccountLedger takes `total_repayment − total_interest`
 * as the money that left the safe, and that rises by the amount handed over.
 */
class LoanTopup extends Model
{
    protected static string $table = 'loan_topups';

    private static function round2(float $n): float
    {
        return round($n, 2);
    }

    /** True when the loan's interest was taken out up front at disbursement. */
    private static function isUpfront(array $loan): bool
    {
        $type = $loan['loan_type'] ?? '';
        if ($type === 'weekly') return true;
        if ($type !== 'daily') return false;
        // The daily plan chosen is not stored, but the totals say it: the
        // upfront plan repays the principal alone.
        $interest = (float)($loan['total_interest'] ?? 0);
        $repay    = (float)($loan['total_repayment'] ?? 0);
        $amount   = (float)($loan['loan_amount'] ?? 0);
        return $interest > 0 && $repay <= $amount + 0.01;
    }

    /** Date of the $i-th instalment after $from for this plan. */
    private static function dueDate(string $type, string $from, int $i): string
    {
        $unit = match ($type) {
            'weekly' => ($i * 7) . ' days',
            'daily'  => $i . ' days',
            default  => $i . ' months',
        };
        return date('Y-m-d', strtotime($from . ' +' . $unit));
    }

    /**
     * Work out a top-up without writing anything.
     *
     * @param array $loan         the loans row
     * @param array $rows         its live repayment_schedule rows, oldest first
     * @param float $amount       principal added
     * @param int|null $installments  instalments to spread over (months of
     *                            interest on a monthly-interest loan) (null = the
     *                            number of future instalments left, min 1)
     * @param string $date        top-up date, Y-m-d
     * @param float|null $rateOverride  rate for this top-up (null = the loan's).
     *                            On a monthly-interest loan it becomes the
     *                            loan's rate from the top-up date on.
     * @return array  the figures, plus 'keep' / 'replace' / 'schedule' for apply()
     */
    public static function plan(array $loan, array $rows, float $amount, ?int $installments, string $date, ?float $rateOverride = null): array
    {
        $type    = (string)($loan['loan_type'] ?? 'monthly');
        $oldRate = (float)($loan['interest_percentage'] ?? 0);
        $rate    = $rateOverride !== null ? round($rateOverride, 2) : $oldRate;
        $amount = self::round2($amount);

        $prevAmount      = (float)($loan['loan_amount'] ?? 0);
        $prevOutstanding = (float)($loan['outstanding_balance'] ?? 0);
        $prevEmi         = (float)($loan['emi'] ?? 0);

        // Instalments still to come and untouched — the only ones rebuilt.
        $replace = [];
        $keep    = [];
        foreach ($rows as $r) {
            $untouched = (float)($r['paid_amount'] ?? 0) <= 0;
            $future    = !empty($r['due_date']) && $r['due_date'] >= $date;
            if ($untouched && $future) $replace[] = $r; else $keep[] = $r;
        }

        if ($type === 'monthly_interest') {
            // Interest is recomputed every month on the live principal, so the
            // instalments here are interest rows. The months chosen replace the
            // future, untouched ones; LoanRecalc prices each at the new
            // principal × the new rate.
            $n = $installments !== null && $installments > 0 ? $installments : max(1, count($replace));
            $newPrincipal = self::round2(max(0.0, $prevOutstanding + $amount));
            $newMonthly   = self::round2($newPrincipal * $rate / 100);
            $oldMonthly   = self::round2($prevOutstanding * $oldRate / 100);

            // total_interest is only an estimate of the interest still to come.
            // It moves by the change in that estimate, and total_repayment by
            // the amount plus the same change, so the ledger's disbursed figure
            // (total_repayment − total_interest) rises by exactly the amount.
            $interestDelta = self::round2($newMonthly * $n - $oldMonthly * count($replace));

            $nextNo = 0;
            foreach ($keep as $r) $nextNo = max($nextNo, (int)($r['installment_no'] ?? 0));
            $schedule = [];
            for ($i = 1; $i <= $n; $i++) {
                $schedule[] = [
                    'installment_no' => $nextNo + $i,
                    'due_date'       => self::dueDate($type, $date, $i),
                    'emi_amount'     => $newMonthly,
                ];
            }

            return [
                'loan_type'                => $type,
                'topup_amount'             => $amount,
                'interest_percentage'      => $rate,
                'previous_interest_percentage' => $oldRate,
                'installments'             => $n,
                'previous_installments'    => count($replace),
                // What the top-up itself will cost over the months chosen.
                'interest_amount'          => self::round2($amount * $rate / 100 * $n),
                'repayment_amount'         => $amount,
                'disbursed_amount'         => $amount,
                'interest_delta'           => $interestDelta,
                'repayment_delta'          => self::round2($amount + $interestDelta),
                'previous_loan_amount'     => $prevAmount,
                'new_loan_amount'          => self::round2($prevAmount + $amount),
                'previous_outstanding'     => $prevOutstanding,
                'new_outstanding'          => $newPrincipal,
                'previous_emi'             => $prevEmi,
                'new_emi'                  => $newMonthly,
                'total_interest_estimate'  => self::round2($newMonthly * $n),
                'first_due_date'           => $schedule[0]['due_date'] ?? null,
                'last_due_date'            => $schedule[$n - 1]['due_date'] ?? null,
                'keep'                     => $keep,
                'replace'                  => $replace,
                'schedule'                 => $schedule,
            ];
        }

        $n = $installments !== null && $installments > 0 ? $installments : max(1, count($replace));

        if ($type === 'monthly') {
            $interest  = self::round2($amount * $rate / 100 * $n);
            $repay     = self::round2($amount + $interest);
            $disbursed = $amount;
        } elseif (self::isUpfront($loan)) {
            $interest  = self::round2($amount * $rate / 100);
            $repay     = $amount;
            $disbursed = self::round2($amount - $interest);
        } else { // daily, interest added on top
            $interest  = self::round2($amount * $rate / 100);
            $repay     = self::round2($amount + $interest);
            $disbursed = $amount;
        }

        // What the rebuilt instalments must collect: whatever the replaced
        // ones still owed, plus the top-up's own repayment.
        $carried = 0.0;
        foreach ($replace as $r) $carried += (float)($r['emi_amount'] ?? 0);
        $total = self::round2($carried + $repay);

        $per = self::round2($total / $n);
        $nextNo = 0;
        foreach ($keep as $r) $nextNo = max($nextNo, (int)($r['installment_no'] ?? 0));

        $schedule = [];
        for ($i = 1; $i <= $n; $i++) {
            // The last instalment absorbs the rounding, as calc.ts does.
            $emi = $i === $n ? self::round2($total - $per * ($n - 1)) : $per;
            $schedule[] = [
                'installment_no' => $nextNo + $i,
                'due_date'       => self::dueDate($type, $date, $i),
                'emi_amount'     => $emi,
            ];
        }

        return [
            'loan_type'            => $type,
            'topup_amount'         => $amount,
            'interest_percentage'  => $rate,
            'installments'         => $n,
            'interest_amount'      => $interest,
            'repayment_amount'     => $repay,
            'disbursed_amount'     => $disbursed,
            'interest_delta'       => $interest,
            'repayment_delta'      => $repay,
            'previous_interest_percentage' => $oldRate,
            'previous_installments'=> count($replace),
            'previous_loan_amount' => $prevAmount,
            'new_loan_amount'      => self::round2($prevAmount + $amount),
            'previous_outstanding' => $prevOutstanding,
            'new_outstanding'      => self::round2($prevOutstanding + $repay),
            'previous_emi'         => $prevEmi,
            'new_emi'              => $per,
            'carried_forward'      => self::round2($carried),
            'first_due_date'       => $schedule[0]['due_date'] ?? null,
            'last_due_date'        => $schedule[$n - 1]['due_date'] ?? null,
            'keep'                 => $keep,
            'replace'              => $replace,
            'schedule'             => $schedule,
        ];
    }

    /** Strip the working lists from a plan before it goes to the client. */
    public static function summary(array $plan): array
    {
        unset($plan['keep'], $plan['replace'], $plan['interest_delta'], $plan['repayment_delta']);
        return $plan;
    }

    /**
     * Write a planned top-up: rebuild the schedule, move the loan's totals and
     * record the history row. Runs inside the caller's transaction.
     */
    public static function apply(PDO $pdo, array $loan, array $plan, array $meta): array
    {
        if ($plan['replace']) {
            // Hard delete: these rows were never paid against, and the
            // (loan_id, installment_no) unique index counts soft-deleted rows.
            $ids = array_column($plan['replace'], 'id');
            $in  = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("DELETE FROM repayment_schedule WHERE id IN ($in)")->execute($ids);
        }

        $ins = $pdo->prepare(
            "INSERT INTO repayment_schedule
               (id, loan_id, installment_no, due_date, emi_amount, paid_amount, balance, status, created_at)
             VALUES (?, ?, ?, ?, ?, 0, ?, 'pending', NOW())"
        );
        foreach ($plan['schedule'] as $s) {
            $ins->execute([uuid4(), $loan['id'], $s['installment_no'], $s['due_date'], $s['emi_amount'], $s['emi_amount']]);
        }

        $set = [
            'loan_amount = loan_amount + ?',
            'total_interest = total_interest + ?',
            'total_repayment = total_repayment + ?',
            'topup_amount = topup_amount + ?',
        ];
        $binds = [$plan['topup_amount'], $plan['interest_delta'], $plan['repayment_delta'], $plan['topup_amount']];
        $set[] = 'emi = ?';
        $binds[] = $plan['new_emi'];
        $set[] = 'loan_duration = ?';
        $binds[] = count($plan['keep']) + count($plan['schedule']);
        if ($plan['loan_type'] === 'monthly_interest') {
            // The whole principal is charged at the new rate from now on.
            $set[] = 'interest_percentage = ?';
            $binds[] = $plan['interest_percentage'];
        }
        $binds[] = $loan['id'];
        $pdo->prepare('UPDATE loans SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($binds);

        $row = [
            'id'                   => uuid4(),
            'loan_id'              => $loan['id'],
            'loan_number'          => $loan['loan_number'] ?? null,
            'customer_id'          => $loan['customer_id'] ?? null,
            'customer_name'        => $loan['customer_name'] ?? null,
            'topup_date'           => $meta['topup_date'],
            'topup_amount'         => $plan['topup_amount'],
            'interest_amount'      => $plan['interest_amount'],
            'repayment_amount'     => $plan['repayment_amount'],
            'disbursed_amount'     => $plan['disbursed_amount'],
            'interest_percentage'  => $plan['interest_percentage'],
            'previous_interest_percentage' => $plan['previous_interest_percentage'],
            'installments'         => $plan['installments'],
            'previous_loan_amount' => $plan['previous_loan_amount'],
            'new_loan_amount'      => $plan['new_loan_amount'],
            'previous_outstanding' => $plan['previous_outstanding'],
            'new_outstanding'      => $plan['new_outstanding'],
            'previous_emi'         => $plan['previous_emi'],
            'new_emi'              => $plan['new_emi'],
            'payment_method'       => $meta['payment_method'] ?? null,
            'notes'                => $meta['notes'] ?? null,
            'created_by'           => $meta['created_by'] ?? null,
            'created_by_name'      => $meta['created_by_name'] ?? null,
        ];
        $cols = array_keys($row);
        $pdo->prepare(
            'INSERT INTO loan_topups (`' . implode('`, `', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')'
        )->execute(array_values($row));

        return $row;
    }
}
