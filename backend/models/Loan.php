<?php
class Loan extends Model
{
    protected static string $table = 'loans';

    /**
     * Sequential HP Number starting at VV001, auto-incrementing sequentially
     * (VV002, VV003, etc.) based on existing database entries.
     */
    public static function nextLoanNumber(): string
    {
        $pdo = Database::pdo();
        $stmt = $pdo->query("SELECT loan_number FROM loans WHERE loan_number LIKE 'VV%'");
        $numbers = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $max = 0;
        foreach ($numbers as $num) {
            if (preg_match('/^VV(\d+)$/i', trim($num), $m)) {
                $val = (int)$m[1];
                if ($val > $max) {
                    $max = $val;
                }
            }
        }

        $next = $max + 1;
        return 'VV' . str_pad((string)$next, 3, '0', STR_PAD_LEFT);
    }
}
