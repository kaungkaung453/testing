<?php
declare(strict_types=1);
namespace PawCare\Deploy;
use PDO;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function principal(string $login): string
{
    demand((bool) preg_match('/^pc_[a-z0-9_]+$/D', $login), 'login');
    return "'$login'@'localhost'";
}

// DBA control connection only. Refuse collisions, anonymous authentication,
// credential logging and any attempt to adopt an existing principal.
function checkProvisioning(PDO $db, string $target, array $secrets): void
{
    targetOnlyHere($db, $target);
    checkNewPrincipals($db,$target,$secrets);
}

// Also run before CREATE DATABASE on a server connection with no selected schema.
function checkNewPrincipals(PDO $db, string $target, array $secrets): void
{
    demand(!isset(APPROVED[$target]) || (defined('PAWCARE_DEPLOY_CLI')
        && getenv('PAWCARE_MAINTENANCE_TARGET',true) === $target), 'provision-approval');
    demand($db->query("SELECT @@general_log=0 AND @@log_bin=0 AND @@slow_query_log=0")->fetchColumn() === 1,
        'server-logging');
    $ids = identities($target);
    foreach ($ids as $role=>$login) {
        demand(!sql($db, "SELECT 1 FROM mysql.user WHERE user IN ('',?)", [$login])->fetchColumn(), 'login-exists');
    }
    demand(count(array_unique($secrets)) === 2, 'distinct-secrets');
    foreach (['app','review'] as $role) {
        demand(is_string($secrets[$role] ?? null) && strlen($secrets[$role]) >= 32, 'missing-secret');
    }
}

function provision(PDO $db, string $target, array $secrets, array &$created): void
{
    checkProvisioning($db,$target,$secrets);
    $ids = identities($target);
    foreach ($ids as $role=>$login) {
        $lock = $role === 'owner' ? ' ACCOUNT LOCK' : '';
        $password = $role === 'owner' ? bin2hex(random_bytes(32)) : $secrets[$role];
        $db->exec('CREATE USER '.principal($login).' IDENTIFIED BY '.$db->quote($password).$lock);
        $created[$role] = $login;
    }
    foreach (rights($target) as $role=>$tables) {
        foreach ($tables as $table=>$perms) {
            $kind = $perms === 'EXECUTE' ? 'PROCEDURE ' : '';
            $db->exec("GRANT $perms ON $kind$target.$table TO ".principal($ids[$role]));
        }
    }
    verifyPrincipals($db, $target);
}

function verifyPrincipals(PDO $db, string $target): void
{
    targetOnlyHere($db, $target);
    foreach (identities($target) as $role=>$login) {
        $who = principal($login);
        $locked = sql($db, "SELECT COALESCE(JSON_VALUE(Priv,'$.account_locked'),0) FROM mysql.global_priv
            WHERE User=? AND Host='localhost'", [$login])->fetchColumn();
        demand($locked !== false && in_array((string)$locked, $role==='owner' ? ['1','true'] : ['0','false'], true),
            'account-lock');
        verifyGrants($db->query("SHOW GRANTS FOR $who")->fetchAll(PDO::FETCH_COLUMN), $target, $role);
    }
}
