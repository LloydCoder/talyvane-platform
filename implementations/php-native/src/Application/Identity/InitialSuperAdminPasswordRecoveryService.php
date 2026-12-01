<?php
declare(strict_types=1);

namespace Talyvane\Application\Identity;

use PDO;
use Throwable;
use Talyvane\Infrastructure\Audit\AuditLogger;
use Talyvane\Infrastructure\Mail\Mailer;
use Talyvane\Infrastructure\Security\RateLimiter;

/** Two-verified-mailbox recovery for the designated Super Admin before first MFA enrolment. */
final class InitialSuperAdminPasswordRecoveryService
{
    public function __construct(
        private PDO $pdo,
        private EmailVerificationService $emailVerification,
        private Mailer $mailer,
        private RateLimiter $limiter,
        private AuditLogger $audit
    ) {}

    /** Always returns null for ineligible accounts and delivery failures to avoid account enumeration. */
    public function begin(string $primaryEmail,string $recoveryEmail,string $ipAddress): ?string
    {
        $primaryEmail=strtolower(trim($primaryEmail));
        $recoveryEmail=strtolower(trim($recoveryEmail));
        if (!filter_var($primaryEmail,FILTER_VALIDATE_EMAIL)||!filter_var($recoveryEmail,FILTER_VALIDATE_EMAIL)||
            strlen($primaryEmail)>254||strlen($recoveryEmail)>254||hash_equals($primaryEmail,$recoveryEmail)||
            strlen($ipAddress)>64) return null;
        $scope=hash('sha256',$primaryEmail.'|'.$recoveryEmail.'|'.$ipAddress);
        if (!$this->limiter->consume('admin.initial_password_recovery',$scope,5,60,900)) return null;

        $query=$this->pdo->prepare(
            'SELECT u.id FROM users u
             INNER JOIN user_roles ur ON ur.user_id=u.id AND ur.role_key="super_admin"
             INNER JOIN super_admin_recovery r ON r.singleton_id=1 AND r.super_admin_user_id=u.id
             WHERE LOWER(u.email)=:primary AND LOWER(r.recovery_email)=:recovery
               AND u.status="active" AND u.email_verified_at IS NOT NULL AND u.first_login_required=1
               AND LOWER(u.email)<>LOWER(r.recovery_email)
               AND r.offline_recovery_key_hash<>"" AND r.recovery_version>0
               AND NOT EXISTS (
                 SELECT 1 FROM admin_mfa_credentials m WHERE m.user_id=u.id AND m.enabled_at IS NOT NULL
               )
               AND NOT EXISTS (
                 SELECT 1 FROM users other WHERE LOWER(other.email)=LOWER(r.recovery_email) AND other.id<>u.id
               )
             LIMIT 1'
        );
        $query->execute(['primary'=>$primaryEmail,'recovery'=>$recoveryEmail]);
        $userId=$query->fetchColumn();
        if (!is_string($userId)) return null;

        try {
            $this->emailVerification->issue($userId,$primaryEmail,'admin_initial_primary');
            $this->emailVerification->issue($userId,$recoveryEmail,'admin_initial_recovery');
            return $userId;
        } catch (Throwable) {
            return null;
        }
    }

    public function complete(
        string $userId,string $primaryEmail,string $recoveryEmail,string $primaryCode,string $recoveryCode,
        string $newPassword,string $requestId
    ): bool {
        $primaryEmail=strtolower(trim($primaryEmail));
        $recoveryEmail=strtolower(trim($recoveryEmail));
        if (!preg_match('/^[0-9a-f-]{36}$/iD',$userId)||
            !filter_var($primaryEmail,FILTER_VALIDATE_EMAIL)||!filter_var($recoveryEmail,FILTER_VALIDATE_EMAIL)||
            !preg_match('/^[0-9]{6}$/D',$primaryCode)||!preg_match('/^[0-9]{6}$/D',$recoveryCode)||
            !$this->isStrongPassword($newPassword)||!preg_match('/^[A-Za-z0-9_-]{16,64}$/D',$requestId)||
            hash_equals($primaryEmail,$recoveryEmail)) return false;

        if (!$this->emailVerification->verify($userId,$primaryEmail,'admin_initial_primary',$primaryCode)||
            !$this->emailVerification->verify($userId,$recoveryEmail,'admin_initial_recovery',$recoveryCode)) {
            return false;
        }

        $sessionBefore=null;
        try {
            $this->pdo->beginTransaction();
            $controlQuery=$this->pdo->query('SELECT * FROM super_admin_recovery WHERE singleton_id=1 FOR UPDATE');
            $control=$controlQuery->fetch();
            if (!is_array($control)) throw new \DomainException('Initial recovery is no longer eligible.');
            $lockedUserQuery=$this->pdo->prepare(
                'SELECT id,email,password_hash,status,email_verified_at,first_login_required,admin_session_version
                 FROM users WHERE id=:id FOR UPDATE'
            );
            $lockedUserQuery->execute(['id'=>$userId]);
            $user=$lockedUserQuery->fetch();
            $roleQuery=$this->pdo->prepare('SELECT 1 FROM user_roles WHERE user_id=:user AND role_key="super_admin" LIMIT 1');
            $roleQuery->execute(['user'=>$userId]);
            $mfaQuery=$this->pdo->prepare('SELECT 1 FROM admin_mfa_credentials WHERE user_id=:user AND enabled_at IS NOT NULL LIMIT 1');
            $mfaQuery->execute(['user'=>$userId]);
            $otherAccount=$this->pdo->prepare('SELECT 1 FROM users WHERE LOWER(email)=:email AND id<>:user LIMIT 1');
            $otherAccount->execute(['email'=>$recoveryEmail,'user'=>$userId]);

            if (!is_array($user)||$user['status']!=='active'||$user['email_verified_at']===null||
                !(bool)$user['first_login_required']||$roleQuery->fetchColumn()===false||
                $mfaQuery->fetchColumn()!==false||$otherAccount->fetchColumn()!==false||
                !hash_equals(strtolower((string)$user['email']),$primaryEmail)||
                !hash_equals(strtolower((string)$control['recovery_email']),$recoveryEmail)||
                !hash_equals((string)$control['super_admin_user_id'],$userId)||
                trim((string)$control['offline_recovery_key_hash'])===''||(int)$control['recovery_version']<1||
                strcasecmp($primaryEmail,$recoveryEmail)===0) {
                throw new \DomainException('Initial recovery state changed or is no longer eligible.');
            }
            if (!$this->emailVerification->claimInitialPasswordRecoveryAddresses($userId,$primaryEmail,$recoveryEmail)) {
                throw new \DomainException('Both fresh recovery email proofs are required.');
            }

            $sessionBefore=(int)$user['admin_session_version'];
            if ($sessionBefore>=PHP_INT_MAX) throw new \RuntimeException('Administrator session version cannot be advanced.');
            $sessionAfter=$sessionBefore+1;
            $passwordHash=password_hash($newPassword,PASSWORD_DEFAULT);
            if (!is_string($passwordHash)) throw new \RuntimeException('New administrator password could not be secured.');
            $this->pdo->prepare(
                'UPDATE users SET password_hash=:password,first_login_required=0,admin_session_version=:version,
                 remember_token_hash=NULL,updated_at=UTC_TIMESTAMP() WHERE id=:id'
            )->execute(['password'=>$passwordHash,'version'=>$sessionAfter,'id'=>$userId]);
            $this->pdo->prepare('DELETE FROM admin_mfa_recovery_codes WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare('DELETE FROM admin_mfa_credentials WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare('DELETE FROM admin_step_up_challenges WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare('DELETE FROM auth_challenges WHERE user_id=:user')->execute(['user'=>$userId]);

            $body="The initial Super Admin password was recovered for your Talyvane installation after verification of both registered administrator email addresses.\n\n".
                "The new password is not included in this notice. Sign in with the new password and complete MFA enrolment. If you did not request this action, immediately secure the administrator account and deployment.\n\n".
                "Event reference: ".$requestId;
            try {
                $this->mailer->send($primaryEmail,'Talyvane initial Super Admin password recovered',$body);
                $this->mailer->send($recoveryEmail,'Talyvane initial Super Admin password recovered',$body);
            } catch (Throwable) {
                throw new \RuntimeException('Recovery notification delivery failed.');
            }

            $this->pdo->prepare(
                'INSERT INTO super_admin_recovery_events
                 (id,actor_user_id,event_key,reason,notification_status,session_version_before,session_version_after,request_id,created_at)
                 VALUES (:id,:actor,"initial_password_recovered",
                  "Initial Super Admin password reset after both registered email addresses were verified",
                  "sent",:before,:after,:request,UTC_TIMESTAMP())'
            )->execute([
                'id'=>self::uuid(),'actor'=>$userId,'before'=>$sessionBefore,'after'=>$sessionAfter,'request'=>$requestId,
            ]);
            $this->audit->record($userId,'super_admin.initial_password_recovered','super_admin_recovery','1',
                'Initial Super Admin password reset after both registered email addresses were verified',
                ['session_version'=>$sessionBefore,'first_login_required'=>true],
                ['session_version'=>$sessionAfter,'first_login_required'=>false,'notification_count'=>2],
                $requestId,'super-admin-initial-password-recovery-v1');
            $this->pdo->commit();
            return true;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($sessionBefore!==null) $this->recordFailure($userId,$requestId);
            if ($error instanceof \DomainException) return false;
            throw $error;
        }
    }

    private function isStrongPassword(string $password): bool
    {
        return strlen($password)>=14&&strlen($password)<=200&&
            preg_match('/[a-z]/',$password)===1&&preg_match('/[A-Z]/',$password)===1&&
            preg_match('/[0-9]/',$password)===1&&preg_match('/[^A-Za-z0-9]/',$password)===1;
    }

    private function recordFailure(string $userId,string $requestId): void
    {
        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare(
                'INSERT INTO super_admin_recovery_events
                 (id,actor_user_id,event_key,reason,notification_status,session_version_before,session_version_after,request_id,created_at)
                 VALUES (:id,:actor,"initial_password_recovery_failed",
                  "Initial Super Admin password recovery did not complete","failed",NULL,NULL,:request,UTC_TIMESTAMP())'
            )->execute(['id'=>self::uuid(),'actor'=>$userId,'request'=>$requestId]);
            $this->audit->record($userId,'super_admin.initial_password_recovery.failed','super_admin_recovery','1',
                'Initial Super Admin password recovery did not complete',null,null,$requestId,'super-admin-initial-password-recovery-v1');
            $this->pdo->commit();
        } catch (Throwable) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        }
    }

    private static function uuid(): string
    {
        $bytes=random_bytes(16);
        $bytes[6]=chr((ord($bytes[6])&0x0f)|0x40);
        $bytes[8]=chr((ord($bytes[8])&0x3f)|0x80);
        $hex=bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }
}
