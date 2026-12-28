<?php
// Temporary MariaDB reviewer only. Roll back the actual CALL before the
// application can commit. Never authorize a persistent historical decision here.
declare(strict_types=1);
require_once __DIR__ . '/appointment_test_support.php';

final class ReviewProbe extends PDOStatement
{
    public static bool $observed = false;
    public static bool $inspectAudit = false;
    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        global $reviewer, $item;
        $ok = parent::execute($params);
        if (str_starts_with($this->queryString, 'CALL cl10_resolve')) {
            $this->closeCursor();
            if (!self::$inspectAudit) {
                self::$observed = $reviewer->query('SELECT @@in_transaction')->fetchColumn() === 1;
                throw new RuntimeException('Controlled failure with EXECUTE only');
            }
            $probe = $reviewer->prepare("SELECT COUNT(*) FROM appointment_services s
                JOIN audit_logs l ON l.entity_id=s.id AND l.entity_type='appointment_services'
                WHERE s.id=? AND s.is_vaccination=0 AND l.actor_id=1 AND l.action='CL10_RESOLVE'
                  AND JSON_VALUE(l.details,'$.evidence')='Rollback-only evidence'
                  AND JSON_VALUE(l.details,'$.reason')='Integration probe'");
            $probe->execute([$item]);
            self::$observed = $probe->fetchColumn() === 1;
            throw new RuntimeException('Controlled failure before commit');
        }
        return $ok;
    }
}

$created = false;
$failed = false;
try {
    expect(REHEARSAL_TEST && TEST_DB === 'pawcare_v2_cl08_rehearsal', 'Requires --rehearsal');
    $pdo = connection();
    guard($pdo);
    loadEngine(true);
    verifyClinicalObjects($pdo);
    expect(!getenv('PAWCARE_CL10_REVIEW_SECRET', true) && !rows("SELECT 1 FROM mysql.user WHERE user=''
        OR user='pc_cl08_review_1'") && rows('SELECT @@global.general_log=0 AND @@global.log_bin=0 AS ok')[0]['ok'],
        'Unsafe reviewer environment');
    $pending = rows('SELECT id, appt_id FROM appointment_services WHERE is_vaccination IS NULL ORDER BY id LIMIT 1')[0];
    [$item,$visit] = array_values($pending);
    $before = rows('SELECT * FROM audit_logs ORDER BY audit_id');
    $login = "'pc_cl08_review_1'@'localhost'";
    $secret = bin2hex(random_bytes(32));
    $pdo->exec("CREATE USER $login IDENTIFIED BY " . $pdo->quote($secret));
    $created = true;
    $pdo->exec("GRANT EXECUTE ON PROCEDURE pawcare_v2_cl08_rehearsal.cl10_resolve TO $login");
    putenv('PAWCARE_CL10_REVIEW_SECRET=' . $secret);
    unset($secret);
    $_SESSION = ['user_id'=>1,'role'=>'admin'];
    $_POST = ['csrf_token'=>csrfToken()];
    try {
        checkReviewer($pdo);
        throw new TestFailure('Unexpected acceptance of setup identity');
    } catch (BookingUnavailable $e) {
        expect($e->getMessage() === REVIEW_DENIED, 'Unexpected identity rejection');
        echo "PASS setup connection cannot act as reviewer\n";
    }
    $reviewer = reviewerConnection($pdo);
    checkReviewer($reviewer);
    $reviewer->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ReviewProbe::class, []]);
    $args = ['classification'=>'0','expected_classification'=>'unknown',
        'evidence'=>'Rollback-only evidence','reason'=>'Integration probe'];
    foreach ([
        'invalid value'=>['classification'=>'2'], 'missing evidence'=>['evidence'=>' '],
        'missing reason'=>['reason'=>' '], 'stale'=>['expected_classification'=>'1'],
        'wrong appointment'=>[], 'EXECUTE only'=>[], 'approved CALL and rollback'=>[],
    ] as $label=>$overrides) {
        if ($label === 'approved CALL and rollback') {
            // Only this probe needs to inspect the uncommitted audit.
            unset($reviewer);
            $pdo->exec("GRANT SELECT(id,is_vaccination) ON pawcare_v2_cl08_rehearsal.appointment_services TO $login");
            $pdo->exec("GRANT SELECT ON pawcare_v2_cl08_rehearsal.audit_logs TO $login");
            $reviewer = reviewerConnection($pdo);
            $reviewer->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ReviewProbe::class, []]);
            ReviewProbe::$inspectAudit = true;
        }
        ReviewProbe::$observed = false;
        try {
            resolveHistoricalClassification($pdo, $reviewer, $label === 'wrong appointment' ? 0 : $visit,
                $item, $overrides + $args);
            throw new TestFailure('Unexpected commit');
        } catch (BookingUnavailable $e) {
            $shouldCall = in_array($label, ['EXECUTE only', 'approved CALL and rollback'], true);
            expect(ReviewProbe::$observed === $shouldCall, 'Unexpected review outcome');
        }
        expect($reviewer->query('SELECT @@in_transaction')->fetchColumn() === 0
            && rows('SELECT is_vaccination FROM appointment_services WHERE id=?',[$item])[0]['is_vaccination'] === null
            && rows('SELECT * FROM audit_logs ORDER BY audit_id') === $before, 'Review leaked changes');
        echo "PASS $label\n";
    }
    $_SESSION = ['user_id'=>4,'role'=>'customer'];
    expect(!classificationReviewEnabled($pdo), 'Customer access');
    echo "PASS reviewer unavailable for customer\n";
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, 'STOP ' . safeFailure($e) . PHP_EOL);
} finally {
    if ($created) {
        putenv('PAWCARE_CL10_REVIEW_SECRET');
        unset($reviewer);
        guard($pdo);
        $pdo->exec("DROP USER $login");
        expect(!rows("SELECT 1 FROM mysql.user WHERE user='pc_cl08_review_1'"), 'Temporary account cleanup');
        echo "Temporary reviewer removed\n";
    }
}
exit($failed ? 1 : 0);
