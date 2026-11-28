<?php
// Branch offices.
//
//   - Read:   any signed-in user. A branch name is reference data — it shows on
//             a customer record, a receipt and an agent's profile — so hiding
//             the table would only mean every screen displaying a raw uuid.
//   - Write:  admin only. Opening, renaming or closing an office is not
//             something an agent does in the field.
//
// Deleting a branch that still has customers or staff attached is refused
// rather than allowed to quietly detach them: the foreign keys are ON DELETE
// SET NULL, so the delete would succeed and leave records belonging to
// nowhere, with no record of where they used to sit.
class BranchController extends ResourceController
{
    public function handle(): void
    {
        $claims = $this->requireAuth();
        $role   = strtolower(trim($claims['role'] ?? ''));
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($method !== 'GET' && $role !== 'admin') {
            json_error('Only administrators can manage branches', 403);
        }

        if ($method === 'POST') {
            $this->prepare();
        } elseif ($method === 'PATCH' || $method === 'PUT') {
            $this->prepare(true);
        } elseif ($method === 'DELETE') {
            $this->guardDelete();
        }

        parent::handle();
    }

    /**
     * Fill in what the server owns and normalise what the client sent.
     *
     * On create the branch code is generated here when one is not supplied, so
     * two admins adding a branch at the same time cannot both pick BR-0003.
     * On update ($partial) only the keys actually sent are touched — otherwise
     * a PATCH carrying just a phone number would blank the address and manager.
     */
    private function prepare(bool $partial = false): void
    {
        $body = $this->body();
        if ($body !== [] && array_keys($body) === range(0, count($body) - 1)) {
            json_error('Save one branch at a time', 400);
        }

        $out = [];
        $has = fn(string $k) => array_key_exists($k, $body);

        if (!$partial || $has('name')) {
            $name = self::clean($body['name'] ?? null, 150);
            if ($name === null) json_error('Branch name is required', 400);
            $out['name'] = $name;
        }

        foreach ([
            'address' => 512, 'city' => 100, 'pincode' => 16,
            'phone' => 32, 'email' => 150, 'notes' => 1000,
        ] as $field => $max) {
            if (!$partial || $has($field)) $out[$field] = self::clean($body[$field] ?? null, $max);
        }

        if (isset($out['email']) && $out['email'] !== null && !filter_var($out['email'], FILTER_VALIDATE_EMAIL)) {
            json_error('Enter a valid branch email address', 400);
        }
        if (isset($out['pincode']) && $out['pincode'] !== null && !preg_match('/^\d{6}$/', $out['pincode'])) {
            json_error('A PIN code is six digits', 400);
        }
        if (isset($out['phone']) && $out['phone'] !== null && !preg_match('/^\+?[\d\s-]{6,20}$/', $out['phone'])) {
            json_error('Enter a valid phone number', 400);
        }

        // The manager has to be a real staff profile, and their name is stored
        // beside the id rather than joined on every read.
        if (!$partial || $has('manager_id')) {
            $managerId = self::clean($body['manager_id'] ?? null, 36);
            $out['manager_id'] = null;
            $out['manager_name'] = null;
            if ($managerId !== null) {
                $manager = Profile::findPublic($managerId);
                if (!$manager) json_error('That manager is not a staff account', 400);
                if (strtolower(trim($manager['role'] ?? '')) === 'customer') {
                    json_error('A customer cannot manage a branch', 400);
                }
                $out['manager_id']   = $managerId;
                $out['manager_name'] = $manager['full_name'] ?? null;
            }
        }

        if (!$partial || $has('opened_on')) {
            $opened = self::clean($body['opened_on'] ?? null, 10);
            if ($opened !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $opened)) {
                json_error('Opening date must be a real date', 400);
            }
            $out['opened_on'] = $opened;
        }

        if (!$partial || $has('status')) {
            $out['status'] = ($body['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        }

        if (!$partial) {
            $out['id']          = uuid4();
            $out['branch_code'] = self::clean($body['branch_code'] ?? null, 32) ?? self::nextCode();
            $out['created_at']  = date('Y-m-d H:i:s');
            $out['delflag']     = 0;
            if (Branch::firstRaw(' WHERE branch_code = ?', [$out['branch_code']])) {
                json_error('That branch code is already in use', 409);
            }
        } elseif ($has('branch_code')) {
            $code = self::clean($body['branch_code'] ?? null, 32);
            if ($code === null) json_error('Branch code cannot be empty', 400);
            $clash = Branch::firstRaw(' WHERE branch_code = ? AND id <> ?', [$code, self::targetId()]);
            if ($clash) json_error('That branch code is already in use', 409);
            $out['branch_code'] = $code;
        }

        set_json_body($out);
    }

    /** Refuse to strand customers or staff at a branch that is being removed. */
    private function guardDelete(): void
    {
        $id = self::targetId();
        if ($id === '') return;   // ResourceController refuses an unfiltered delete anyway

        $pdo = Database::pdo();
        $counts = [];
        foreach (['customers' => 'customer', 'profiles' => 'staff member'] as $table => $noun) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE branch_id = ? AND delflag = 0");
            $stmt->execute([$id]);
            $n = (int)$stmt->fetchColumn();
            if ($n > 0) $counts[] = $n . ' ' . $noun . ($n === 1 ? '' : 's');
        }
        if ($counts) {
            json_error(
                'This branch still has ' . implode(' and ', $counts)
                . '. Move them to another branch first, or mark this one inactive.',
                409
            );
        }
    }

    /** The id this request targets, from ?id=eq.<uuid> or ?id=<uuid>. */
    private static function targetId(): string
    {
        $raw = (string)($_GET['id'] ?? '');
        return strncmp($raw, 'eq.', 3) === 0 ? substr($raw, 3) : $raw;
    }

    /** BR-0001, BR-0002 … continuing from the highest code already issued. */
    private static function nextCode(): string
    {
        $max = 0;
        foreach (Database::pdo()->query("SELECT branch_code FROM branches") as $row) {
            if (preg_match('/^BR-(\d+)$/i', (string)$row['branch_code'], $m)) {
                $max = max($max, (int)$m[1]);
            }
        }
        return sprintf('BR-%04d', $max + 1);
    }

    private static function clean($value, int $max): ?string
    {
        $v = is_string($value) ? trim($value) : '';
        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
