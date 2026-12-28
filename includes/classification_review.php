<?php
require_once __DIR__ . '/admin_appointments.php';

// V1 explicitly binds this local principal to administrator 1. Never borrow
// the application connection, accept a browser identity or fall back to it.
const REVIEW_DATABASE = 'pawcare_v2_cl08_rehearsal';
const REVIEW_LOGIN = 'pc_cl08_review_1';
const REVIEW_DENIED = 'Restricted classification review is unavailable. Contact the database administrator.';

function reviewDatabase(): string
{
    if (defined('PAWCARE_VERIFIED_TARGET')) {
        return PAWCARE_VERIFIED_TARGET;
    }
    // Original rehearsal is reserved for the isolated CLI regression.
    return PHP_SAPI === 'cli' ? REVIEW_DATABASE : '';
}

function classificationReviewEnabled(PDO $pdo): bool
{
    return ($_SESSION['role'] ?? '') === 'admin' && (int) ($_SESSION['user_id'] ?? 0) === 1
        && $pdo->query('SELECT DATABASE()')->fetchColumn() === reviewDatabase()
        && hasVaccinationSnapshots($pdo)
        && (defined('PAWCARE_REVIEW_FILE') ? PAWCARE_REVIEW_FILE !== '' && is_readable(PAWCARE_REVIEW_FILE)
            : (string) getenv('PAWCARE_CL10_REVIEW_SECRET', true) !== '');
}

function reviewerConnection(PDO $pdo): PDO
{
    requireRole('admin');
    verifyCsrf();
    if (!classificationReviewEnabled($pdo)) {
        throw new BookingUnavailable(REVIEW_DENIED);
    }
    try {
        if (defined('PAWCARE_VERIFIED_TARGET')) {
            $target = reviewDatabase();
            return PawCare\Deploy\connectAs($target, PawCare\Deploy\identities($target)['review'],
                defined('PAWCARE_REVIEW_FILE') ? pawCareSecretFile(PAWCARE_REVIEW_FILE)
                    : (string) getenv('PAWCARE_CL10_REVIEW_SECRET', true));
        }
        return new PDO('mysql:host=127.0.0.1;port=3306;dbname=' . REVIEW_DATABASE . ';charset=utf8mb4',
            REVIEW_LOGIN, getenv('PAWCARE_CL10_REVIEW_SECRET', true), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
                PDO::MYSQL_ATTR_LOCAL_INFILE => false,
            ]);
    } catch (Throwable) {
        throw new BookingUnavailable(REVIEW_DENIED);
    }
}

function checkReviewer(PDO $db): void
{
    $identity = $db->query('SELECT DATABASE(), CURRENT_USER(), USER(), CURRENT_ROLE()')->fetch(PDO::FETCH_NUM);
    $target = reviewDatabase();
    $login = defined('PAWCARE_VERIFIED_TARGET') ? PawCare\Deploy\identities($target)['review'] : REVIEW_LOGIN;
    if ($identity !== [$target, $login . '@localhost', $login . '@localhost', null]) {
        throw new BookingUnavailable(REVIEW_DENIED);
    }
    // Reject inherited or broader privileges. Never print or log grant text.
    $execute = false;
    foreach ($db->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        $grant = str_replace(chr(96), '', $grant);
        $scope = explode(' TO ', $grant, 2)[0];
        $allowed = [
            'GRANT USAGE ON *.*',
            'GRANT EXECUTE ON PROCEDURE ' . $target . '.cl10_resolve',
        ];
        if ($target === REVIEW_DATABASE && PHP_SAPI === 'cli') {
            $allowed[] = 'GRANT SELECT (id, is_vaccination) ON ' . REVIEW_DATABASE . '.appointment_services';
            $allowed[] = 'GRANT SELECT (is_vaccination, id) ON ' . REVIEW_DATABASE . '.appointment_services';
            $allowed[] = 'GRANT SELECT ON ' . REVIEW_DATABASE . '.audit_logs';
        }
        if (str_contains($grant, 'WITH GRANT OPTION') || !in_array($scope, $allowed, true)) {
            throw new BookingUnavailable(REVIEW_DENIED);
        }
        $execute = $execute || str_starts_with($scope, 'GRANT EXECUTE ON PROCEDURE ');
    }
    if (!$execute) {
        throw new BookingUnavailable(REVIEW_DENIED);
    }
}

function resolveHistoricalClassification(PDO $pdo, PDO $reviewer, int $visit, int $item, array $input): void
{
    requireRole('admin');
    verifyCsrf();
    if (!classificationReviewEnabled($pdo) || $pdo === $reviewer || $reviewer->inTransaction() || $pdo->inTransaction()) {
        throw new BookingUnavailable(REVIEW_DENIED);
    }
    $decision = $input['classification'] ?? null;
    if (!in_array($decision, ['0','1'], true) || ($input['expected_classification'] ?? null) !== 'unknown') {
        throw new BookingUnavailable('Choose a classification and review the current appointment.');
    }
    $evidence = documentationText($input['evidence'] ?? null, 'evidence reference', 500);
    $reason = documentationText($input['reason'] ?? null, 'reason', 1000);
    if (!preg_match('/[\pL\pN]/u', $evidence) || !preg_match('/[\pL\pN]/u', $reason)) {
        throw new BookingUnavailable('Supply a verifiable evidence reference and the reason for this decision.');
    }
    try {
        checkReviewer($reviewer);
        // Visit identity and clinical status are immutable in V1. The procedure
        // locks the active administrator and compares NULL under the item lock.
        if (!bookingQuery($pdo, 'SELECT id FROM appointment_services WHERE id=? AND appt_id=?
            AND requires_vet=1 AND is_vaccination IS NULL', [$item, $visit])->fetchColumn()) {
            throw new BookingUnavailable(ADMIN_STALE_VISIT);
        }
        $reviewer->beginTransaction();
        bookingQuery($reviewer, 'CALL cl10_resolve(?,?,?,?)', [$item, (int) $decision, $evidence, $reason])->closeCursor();
        $reviewer->commit();
    } catch (Throwable $e) {
        // V1 rolls back on any SQL exception. Refresh PDO's cached state.
        if ($reviewer->inTransaction() && $reviewer->query('SELECT @@in_transaction')->fetchColumn()) {
            $reviewer->rollBack();
        }
        if ($e instanceof BookingUnavailable) {
            throw $e;
        }
        throw new BookingUnavailable('Classification review failed. Refresh the visit and check the current decision.');
    }
}
