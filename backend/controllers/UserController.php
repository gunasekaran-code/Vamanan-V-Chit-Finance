<?php
// Staff user management: create/update login accounts with bcrypt hashing.
//
// An admin owns every account. A manager runs one branch, so they may staff
// that branch with agents — their own branch, agents only, and no deleting.
// Everything beyond that is the admin's.

class UserController extends Controller
{
    private const ROLES = ['admin', 'manager', 'agent', 'customer'];

    /** The signed-in account making the request, and its role. */
    private ?array $actor = null;
    private string $actorRole = '';

    public function handle(): void
    {
        $claims = $this->requireAuth();
        $role   = strtolower(trim($claims['role'] ?? ''));
        $p      = !empty($claims['sub']) ? Profile::firstRaw(' WHERE id = ?', [$claims['sub']]) : null;
        if (!$role && $p) {
            $role = strtolower(trim($p['role'] ?? ''));
        }
        // An agent is scoped to the rows assigned to them; handing one the user
        // table would let a field account mint an admin.
        if ($role !== 'admin' && $role !== 'manager') {
            json_error('Only admins or managers can manage user accounts', 403);
        }
        $this->actor     = $p;
        $this->actorRole = $role;
        switch ($_SERVER['REQUEST_METHOD'] ?? '') {
            case 'POST':   $this->store();   break;
            case 'PATCH':
            case 'PUT':    $this->update();  break;
            case 'DELETE': $this->destroy(); break;
            default:       json_error('Method not allowed', 405);
        }
    }

    private static function clean($v): ?string
    {
        $v = is_string($v) ? trim($v) : '';
        return $v === '' ? null : $v;
    }

    private function isManager(): bool
    {
        return $this->actorRole === 'manager';
    }

    /**
     * The one branch a manager may staff.
     *
     * A manager with no branch of their own has no branch to staff, and
     * falling back to "any branch" would quietly hand them the admin's reach —
     * so this refuses instead.
     */
    private function managerBranch(): string
    {
        $branch = self::clean($this->actor['branch_id'] ?? null);
        if ($branch === null) {
            json_error('Your account is not assigned to a branch, so it cannot manage agents. Ask an admin to set your branch.', 403);
        }
        return $branch;
    }

    private function role($role): string
    {
        $role = $role ?: 'agent';
        if (!in_array($role, self::ROLES, true)) {
            json_error('Invalid role', 400);
        }
        return $role;
    }

    public static function genUserCode(string $role): string
    {
        $pdo = Database::pdo();
        $prefix = USER_CODE_PREFIXES[$role] ?? 'VEV-CUS-';
        $stmt = $pdo->query("SELECT user_code FROM profiles WHERE user_code LIKE '{$prefix}%'");
        $maxNum = 0;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (preg_match('/' . preg_quote($prefix, '/') . '(\d+)/i', $row['user_code'], $m)) {
                $num = (int)$m[1];
                if ($num > $maxNum) $maxNum = $num;
            }
        }
        if ($maxNum === 0) {
            $maxNum = (int)$pdo->query("SELECT COUNT(*) FROM profiles WHERE role = " . $pdo->quote($role))->fetchColumn();
        }
        return sprintf('%s%04d', $prefix, $maxNum + 1);
    }

    private function store(): void
    {
        $b = $this->body();
        $full_name = self::clean($b['full_name'] ?? null);
        $email = strtolower((string)(self::clean($b['email'] ?? null) ?? ''));
        $password = (string)($b['password'] ?? '');

        if (!$full_name) json_error('Full name is required', 400);
        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) json_error('A valid email is required', 400);
        if (strlen($password) < 6) json_error('Password must be at least 6 characters', 400);
        if (Profile::emailTaken($email)) json_error('That email is already registered', 409);

        $userRole = $this->role($b['role'] ?? null);
        $branchId = self::clean($b['branch_id'] ?? null);
        if ($this->isManager()) {
            if ($userRole !== 'agent') {
                json_error('Managers can only create agent accounts', 403);
            }
            // Not merely validated — overwritten. What the browser sent is a
            // suggestion; the manager's own branch is the answer.
            $branchId = $this->managerBranch();
        }
        $userCode = self::clean($b['user_code'] ?? null) ?? self::genUserCode($userRole);

        $rows = Profile::insertRows([[
            'email'         => $email,
            'password_hash' => password_hash($password, PASSWORD_BCRYPT),
            'full_name'     => $full_name,
            'mobile'        => self::clean($b['mobile'] ?? null),
            'role'          => $userRole,
            'user_code'     => $userCode,
            'customer_id'   => self::clean($b['customer_id'] ?? null),
            'address'       => self::clean($b['address'] ?? null),
            'aadhaar'       => self::clean($b['aadhaar'] ?? null),
            'pan'           => self::clean($b['pan'] ?? null),
            'occupation'    => self::clean($b['occupation'] ?? null),
            'status'        => ($b['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active',
            'avatar_url'    => self::clean($b['avatar_url'] ?? null),
            'branch_id'     => $branchId,
        ]]);
        json_out($rows[0] ?? null, 201);
    }

    private function update(): void
    {
        $id = $_GET['id'] ?? '';
        if ($id === '') json_error('Missing user id', 400);
        $target = Profile::firstRaw(' WHERE id = ?', [$id]);
        if (!$target) json_error('User not found', 404);
        $b = $this->body();

        $data = [];
        if (array_key_exists('full_name', $b)) {
            $fn = self::clean($b['full_name']);
            if (!$fn) json_error('Full name cannot be empty', 400);
            $data['full_name'] = $fn;
        }
        foreach (['mobile', 'avatar_url', 'address', 'aadhaar', 'pan', 'occupation', 'branch_id'] as $f) {
            if (array_key_exists($f, $b)) $data[$f] = self::clean($b[$f]);
        }
        if (array_key_exists('status', $b)) $data['status'] = $b['status'] === 'inactive' ? 'inactive' : 'active';
        if (array_key_exists('role', $b))   $data['role'] = $this->role($b['role']);

        if ($this->isManager()) {
            $branch = $this->managerBranch();
            // Who they may touch: an agent already standing in their branch.
            if (($target['role'] ?? '') !== 'agent'
                || (string)($target['branch_id'] ?? '') !== $branch) {
                json_error('Managers can only edit agents in their own branch', 403);
            }
            // And what they may not do: promote that agent, or post them away
            // to a branch they do not run.
            if (isset($data['role']) && $data['role'] !== 'agent') {
                json_error('Managers can only create agent accounts', 403);
            }
            if (array_key_exists('branch_id', $data)) $data['branch_id'] = $branch;
        }

        if (array_key_exists('email', $b)) {
            $email = strtolower((string)(self::clean($b['email']) ?? ''));
            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) json_error('A valid email is required', 400);
            if (Profile::emailTaken($email, $id)) json_error('That email is already registered', 409);
            $data['email'] = $email;
        }
        if (!empty($b['password'])) {
            if (strlen((string)$b['password']) < 6) json_error('Password must be at least 6 characters', 400);
            $data['password_hash'] = password_hash((string)$b['password'], PASSWORD_BCRYPT);
        }
        if (!$data) json_error('Nothing to update', 400);

        $rows = Profile::updateWhere($data, ' WHERE id = ?', [$id]);
        json_out($rows[0] ?? null);
    }

    private function destroy(): void
    {
        $id = $_GET['id'] ?? '';
        if ($id === '') json_error('Missing user id', 400);
        // Deleting an account is the admin's, like every other delete in the
        // app: a manager staffs their branch, they do not close accounts.
        if ($this->actorRole !== 'admin') {
            json_error('Only admins can delete user accounts', 403);
        }
        try {
            // This endpoint deletes profiles directly instead of going through
            // ResourceController, so it has to archive for itself — otherwise a
            // user removed from User Management would skip the recycle bin.
            $claims = $this->requireAuth();
            RecycleBinService::capture('profiles', [['id' => $id]], $claims);

            // Soft delete, matching every other table. The email is released
            // first: it is UNIQUE, so a flagged row would keep it claimed and
            // the replacement account could never be created with it.
            $existing = Profile::firstRaw(' WHERE id = ?', [$id]);
            if ($existing) {
                release_unique_columns('profiles', [$existing]);
            }
            Profile::updateWhere(
                [
                    'delflag'    => 1,
                    'deleted_at' => date('Y-m-d H:i:s'),
                    'deleted_by' => $claims['sub'] ?? null,
                ],
                ' WHERE id = ?',
                [$id]
            );
            json_out(['success' => true]);
        } catch (\Throwable $e) {
            json_error('Delete failed: ' . $e->getMessage(), 400);
        }
    }
}
