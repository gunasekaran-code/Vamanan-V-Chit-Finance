<?php
// Profiles (users, incl. agents) reached through rest.php?table=profiles.
//   - Read:   any authenticated user — the frontend needs the agent list for
//             assignment dropdowns, the field map, dashboards, etc. Hidden columns
//             (password_hash, reset_otp_*) are stripped by the Profile model.
//   - Create / Update / Delete: admin only.
//     Regular user creation goes through users.php (UserController, which hashes
//     passwords) and self-service edits through auth.php?action=update_profile;
//     so any write that reaches rest.php here is an admin management action.

class AgentController extends ResourceController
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

        // Admin only, and deliberately narrower than users.php: that endpoint
        // lets a manager add an agent to their own branch under rules it
        // enforces itself, while this generic one enforces none of them. An
        // agent is not admitted at all — a field account editing the profiles
        // table is how a field account becomes an admin.
        if (in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true) && $role !== 'admin') {
            json_error('Only admins can manage user accounts here', 403);
        }

        parent::handle();
    }
}
