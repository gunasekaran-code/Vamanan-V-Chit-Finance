<?php
// Entry point → ResourceController.  Generic CRUD for ?table=<name>.
require_once __DIR__ . '/bootstrap.php';
send_cors();

$table = $_GET['table'] ?? '';
$model = Model::forTable($table);
if ($model === null) {
    json_error("Unknown table: $table", 404);
}

// Branch isolation, applied here rather than inside each controller so it
// reaches every whitelisted table through one seam — including the tables
// whose controller is the generic ResourceController and has no code of its
// own to remember it in. The clause is registered with QueryParser, which ANDs
// it onto the WHERE of reads, updates and deletes alike.
//
// The role and the branch are read from the profile row, never from the token:
// both are an admin's decision about this account, and a claim the client
// carries is a claim the client could edit.
$restToken = bearer_token();
$restClaims = $restToken ? Jwt::decode($restToken) : null;
if ($restClaims && !empty($restClaims['sub'])) {
    $restProfile = Profile::firstRaw(' WHERE id = ?', [$restClaims['sub']]);
    if ($restProfile) {
        BranchScope::apply(
            $table,
            strtolower(trim((string)($restProfile['role'] ?? ''))),
            $restProfile['branch_id'] ?? null,
            $restClaims['sub']
        );
    }
}

// Each whitelisted table gets a controller that enforces role-based writes.
// Reads are scoped per role by AgentScope / ChitScope / BranchScope above.
$controllers = [
    'funds'              => FundController::class,
    'fund_payments'      => FundPaymentController::class,
    'handovers'          => HandoverController::class,
    'loans'              => LoanController::class,
    'profiles'           => AgentController::class,
    'customers'          => CustomerRestController::class,
    'collections'        => CollectionController::class,
    'repayment_schedule' => ScheduleController::class,
    'chit_groups'        => ChitGroupController::class,
    'chit_members'       => ChitMemberController::class,
    'chit_schedules'     => ChitGroupController::class,
    'chit_payments'      => ChitPaymentController::class,
    'chit_passbook'      => ChitPassbookController::class,
    'notifications'      => NotificationController::class,
    'settings'           => SettingController::class,
    'push_subscriptions' => PushSubscriptionController::class,
    'promo_popups'       => PromoPopupController::class,
    'account_ledger'     => AccountLedgerController::class,
    'recycle_bin'        => RecycleBinController::class,
    'customer_payments'  => CustomerPaymentController::class,
    'branches'           => BranchController::class,
];
$controllerClass = $controllers[$table] ?? ResourceController::class;
$controller = new $controllerClass($model);
$controller->handle();
