<?php
declare(strict_types=1);

use Talyvane\Application\Identity\EmailVerificationService;
use Talyvane\Application\Identity\InitialSuperAdminPasswordRecoveryService;
use Talyvane\Infrastructure\Audit\AuditLogger;
use Talyvane\Infrastructure\Security\RateLimiter;

function runInitialSuperAdminPasswordRecoveryIntegration(PDO $pdo): int
{
    $assertions=0;
    $assert=static function(bool $ok,string $message) use (&$assertions):void {
        $assertions++;
        if (!$ok) throw new RuntimeException('Initial Super Admin password recovery integration failed: '.$message);
    };
    $control=$pdo->query('SELECT super_admin_user_id,recovery_email,offline_recovery_key_hash FROM super_admin_recovery WHERE singleton_id=1')->fetch();
    if (!is_array($control)) throw new RuntimeException('Initial Super Admin recovery fixture is missing.');
    $userId=(string)$control['super_admin_user_id'];
    $primaryEmail=(string)$pdo->query('SELECT email FROM users WHERE id='.$pdo->quote($userId))->fetchColumn();
    $oldPassword='Original-Initial-Password-934!';
    $oldRemember=hash('sha256','initial-recovery-old-remember-token');
    $pdo->prepare(
        'UPDATE users SET password_hash=:password,first_login_required=1,admin_session_version=60,
         remember_token_hash=:remember,updated_at=UTC_TIMESTAMP() WHERE id=:id'
    )->execute(['password'=>password_hash($oldPassword,PASSWORD_DEFAULT),'remember'=>$oldRemember,'id'=>$userId]);
    $pdo->prepare('DELETE FROM admin_mfa_recovery_codes WHERE user_id=:user')->execute(['user'=>$userId]);
    $pdo->prepare('DELETE FROM admin_mfa_credentials WHERE user_id=:user')->execute(['user'=>$userId]);
    $recoveryKeyHashBefore=(string)$control['offline_recovery_key_hash'];

    $appKey=str_repeat('R',32);
    $mailer=new SuperAdminRecoveryTestMailer();
    $audit=new AuditLogger($pdo);
    $verification=new EmailVerificationService(
        $pdo,$mailer,new RateLimiter($pdo,hash_hmac('sha256','talyvane-rate-limiter-v1',$appKey,true)),
        $audit,hash_hmac('sha256','talyvane-email-verification-v1',$appKey,true)
    );
    $service=new InitialSuperAdminPasswordRecoveryService(
        $pdo,$verification,$mailer,new RateLimiter($pdo,hash_hmac('sha256','talyvane-rate-limiter-v1',$appKey,true)),$audit
    );

    $user=$service->begin($primaryEmail,(string)$control['recovery_email'],'203.0.113.10');
    $assert($user===$userId,'only the designated first-login Super Admin with both registered addresses can start recovery');
    $primaryCodeFromMail=static function(array $message):string {
        if (!preg_match('/Your verification code is: ([0-9]{6})/',$message['body'],$match)) {
            throw new RuntimeException('A dual-address recovery verification code was not delivered.');
        }
        return $match[1];
    };
    $primaryCode=$primaryCodeFromMail($mailer->messages[0]);
    $recoveryCode=$primaryCodeFromMail($mailer->messages[1]);
    $newPassword='Recovered-Initial-Super-Admin-934!';

    $mailer->failAt=count($mailer->messages)+2;
    try {
        $service->complete($userId,$primaryEmail,(string)$control['recovery_email'],$primaryCode,$recoveryCode,
            $newPassword,bin2hex(random_bytes(16)));
        $assert(false,'failed second notification must abort the password recovery transaction');
    } catch (RuntimeException) {
        $assert(true,'failed second notification aborts the password recovery transaction');
    }
    $afterFailure=$pdo->query('SELECT password_hash,first_login_required,admin_session_version,remember_token_hash FROM users WHERE id='.$pdo->quote($userId))->fetch();
    $assert(is_array($afterFailure)&&password_verify($oldPassword,$afterFailure['password_hash'])&&
        (int)$afterFailure['first_login_required']===1&&(int)$afterFailure['admin_session_version']===60&&
        hash_equals($oldRemember,(string)$afterFailure['remember_token_hash']),
        'SMTP failure leaves the original password, first-login gate, sessions and remember token unchanged');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM super_admin_recovery_events WHERE event_key="initial_password_recovery_failed"')->fetchColumn()===1,
        'failed recovery is recorded without exposing verification data');

    $mailer->failAt=null;
    $before=count($mailer->messages);
    $secondUser=$service->begin($primaryEmail,(string)$control['recovery_email'],'203.0.113.10');
    $assert($secondUser===$userId,'a new request supersedes previous challenges and can start a fresh recovery attempt');
    $secondPrimary=$primaryCodeFromMail($mailer->messages[$before]);
    $secondRecovery=$primaryCodeFromMail($mailer->messages[$before+1]);
    $requestId=bin2hex(random_bytes(16));
    $completed=$service->complete(
        $userId,$primaryEmail,(string)$control['recovery_email'],$secondPrimary,$secondRecovery,
        $newPassword,$requestId
    );
    $assert($completed,'both fresh verified addresses complete initial password recovery');
    $updated=$pdo->query('SELECT password_hash,first_login_required,admin_session_version,remember_token_hash FROM users WHERE id='.$pdo->quote($userId))->fetch();
    $assert(is_array($updated)&&password_verify($newPassword,$updated['password_hash'])&&
        (int)$updated['first_login_required']===0&&(int)$updated['admin_session_version']===61&&
        $updated['remember_token_hash']===null,
        'successful recovery replaces the initial password and invalidates all previous administrator sessions');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM admin_mfa_credentials WHERE user_id='.$pdo->quote($userId))->fetchColumn()===0&&
        (int)$pdo->query('SELECT COUNT(*) FROM admin_mfa_recovery_codes WHERE user_id='.$pdo->quote($userId))->fetchColumn()===0,
        'initial recovery clears any incomplete MFA setup and stale recovery codes so MFA must be enrolled again');
    $assert((string)$pdo->query('SELECT offline_recovery_key_hash FROM super_admin_recovery WHERE singleton_id=1')->fetchColumn()===$recoveryKeyHashBefore,
        'initial password recovery preserves the separately held offline recovery key');
    $assert((int)$pdo->query(
        'SELECT COUNT(*) FROM email_verification_challenges WHERE user_id='.$pdo->quote($userId).
        ' AND purpose IN ("admin_initial_primary","admin_initial_recovery") AND claimed_at IS NOT NULL'
    )->fetchColumn()===2,'both verified email proofs are claimed once and cannot be replayed');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM super_admin_recovery_events WHERE event_key="initial_password_recovered"')->fetchColumn()===1,
        'successful initial password recovery creates an immutable recovery event');
    $notices=array_slice($mailer->messages,-2);
    $assert(array_column($notices,'recipient')===[$primaryEmail,(string)$control['recovery_email']]&&
        !str_contains($notices[0]['body'],$newPassword)&&!str_contains($notices[1]['body'],$newPassword),
        'both registered addresses receive completion notices without the new password');
    $beforeIneligible=count($mailer->messages);
    $assert($service->begin($primaryEmail,(string)$control['recovery_email'],'203.0.113.10')===null&&
        count($mailer->messages)===$beforeIneligible,
        'the generic recovery request cannot be used again after first-login recovery has completed');

    return $assertions;
}
