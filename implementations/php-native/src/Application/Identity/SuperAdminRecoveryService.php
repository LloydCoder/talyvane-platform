<?php
declare(strict_types=1);

namespace Talyvane\Application\Identity;

use PDO;
use Talyvane\Infrastructure\Audit\AuditLogger;
use Talyvane\Infrastructure\Mail\Mailer;
use Talyvane\Security\SecretBox;
use Talyvane\Security\Totp;

/**
 * Offline Super Admin recovery for a lost authenticator.
 *
 * The offline key is single-use: successful recovery rotates its hash,
 * revokes all administrator sessions and MFA factors, and notifies both
 * previously verified administrator addresses before committing.
 */
final class SuperAdminRecoveryService
{
    public function __construct(
        private PDO $pdo,
        private Mailer $mailer,
        private AuditLogger $audit,
        private ?EmailVerificationService $emailVerification = null,
        private ?SecretBox $secretBox = null
    ) {}

    /**
     * @return string New 43-character offline key, displayed only to the caller.
     */
    public function recover(string $password,string $offlineRecoveryKey,string $reason,string $requestId): string
    {
        $reason=trim($reason);
        if ($password==='' || strlen($password)>1024 ||
            preg_match('/^[A-Za-z0-9_-]{43}$/D',$offlineRecoveryKey)!==1 ||
            strlen($reason)<20 || strlen($reason)>500 ||
            strlen($requestId)<16 || strlen($requestId)>64) {
            throw new \InvalidArgumentException('Recovery input or audit context is invalid.');
        }

        $userId=null;
        $sessionVersion=null;
        try {
            $this->pdo->beginTransaction();
            $recoveryQuery=$this->pdo->query(
                'SELECT super_admin_user_id,recovery_email,offline_recovery_key_hash,recovery_version
                 FROM super_admin_recovery WHERE singleton_id=1 FOR UPDATE'
            );
            $recovery=$recoveryQuery->fetch();
            if (!is_array($recovery)) throw new SuperAdminRecoveryRejected();

            $userId=(string)$recovery['super_admin_user_id'];
            $userQuery=$this->pdo->prepare(
                'SELECT id,email,password_hash,status,email_verified_at,admin_session_version,remember_token_hash
                 FROM users WHERE id=:id FOR UPDATE'
            );
            $userQuery->execute(['id'=>$userId]);
            $user=$userQuery->fetch();
            if (!is_array($user)) throw new SuperAdminRecoveryRejected();

            $sessionVersion=(int)$user['admin_session_version'];
            $attemptQuery=$this->pdo->query(
                'SELECT COUNT(*) FROM super_admin_recovery_events
                 WHERE event_key IN ("recovery_rejected","recovery_rate_limited","recovery_enrollment_rejected","recovery_contacts_rotation_rejected")
                   AND created_at >= DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)'
            );
            if ((int)$attemptQuery->fetchColumn()>=5) throw new SuperAdminRecoveryRateLimited();

            $roleQuery=$this->pdo->prepare('SELECT 1 FROM user_roles WHERE user_id=:user AND role_key="super_admin" LIMIT 1');
            $roleQuery->execute(['user'=>$userId]);
            $mfaQuery=$this->pdo->prepare('SELECT enabled_at FROM admin_mfa_credentials WHERE user_id=:user LIMIT 1');
            $mfaQuery->execute(['user'=>$userId]);
            $mfa=$mfaQuery->fetch();
            $primaryEmail=(string)$user['email'];
            $recoveryEmail=(string)$recovery['recovery_email'];
            $valid=$user['status']==='active' && $user['email_verified_at']!==null &&
                filter_var($primaryEmail,FILTER_VALIDATE_EMAIL) && filter_var($recoveryEmail,FILTER_VALIDATE_EMAIL) &&
                strcasecmp($primaryEmail,$recoveryEmail)!==0 &&
                $roleQuery->fetchColumn()!==false && is_array($mfa) && $mfa['enabled_at']!==null &&
                password_verify($password,(string)$user['password_hash']) &&
                password_verify($offlineRecoveryKey,(string)$recovery['offline_recovery_key_hash']);
            if (!$valid) throw new SuperAdminRecoveryRejected();
            if ($sessionVersion>=PHP_INT_MAX || (int)$recovery['recovery_version']>=PHP_INT_MAX) {
                throw new \RuntimeException('Recovery version cannot be advanced.');
            }

            $newKey=self::newOfflineKey();
            $newKeyHash=password_hash($newKey,PASSWORD_DEFAULT);
            if (!is_string($newKeyHash)) throw new \RuntimeException('Could not rotate the offline recovery key.');
            $sessionAfter=$sessionVersion+1;
            $recoveryVersion=(int)$recovery['recovery_version']+1;

            $this->pdo->prepare(
                'UPDATE users SET admin_session_version=:version,remember_token_hash=NULL,updated_at=UTC_TIMESTAMP() WHERE id=:id'
            )->execute(['version'=>$sessionAfter,'id'=>$userId]);
            $this->pdo->prepare('DELETE FROM admin_mfa_recovery_codes WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare('DELETE FROM admin_mfa_credentials WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare('DELETE FROM admin_step_up_challenges WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare('DELETE FROM auth_challenges WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare(
                'UPDATE super_admin_recovery SET offline_recovery_key_hash=:hash,recovery_version=:version,updated_at=UTC_TIMESTAMP()
                 WHERE singleton_id=1'
            )->execute(['hash'=>$newKeyHash,'version'=>$recoveryVersion]);

            $subject='Super Admin recovery completed';
            $body="A Super Admin offline recovery attempt was initiated for your Talyvane installation.\n\n".
                "The system completes the key rotation and session invalidation only after both verified administrator addresses receive this notice. If this message arrives without a matching notice at the other address, treat the recovery as not completed; do not use a replacement key.\n\n".
                "If you did not authorise this action, immediately secure the administrator account and contact your platform operator.\n\n".
                "Event reference: ".$requestId;
            try {
                $this->mailer->send($primaryEmail,$subject,$body);
                $this->mailer->send($recoveryEmail,$subject,$body);
            } catch (\Throwable) {
                throw new SuperAdminRecoveryNotificationFailed();
            }

            $this->insertEvent($userId,'mfa_recovered',$reason,'sent',$sessionVersion,$sessionAfter,$requestId);
            $this->audit->record($userId,'super_admin.recovery.completed','super_admin_recovery','1',$reason,
                ['recovery_version'=>$recoveryVersion-1,'session_version'=>$sessionVersion,'mfa_enabled'=>true],
                ['recovery_version'=>$recoveryVersion,'session_version'=>$sessionAfter,'mfa_reset'=>true,'notifications'=>'sent'],
                $requestId,'super-admin-recovery-v1');
            $this->pdo->commit();
            return $newKey;
        } catch (SuperAdminRecoveryRateLimited) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'recovery_rate_limited',$requestId);
            throw new \DomainException('Recovery is temporarily unavailable. Wait before trying again.');
        } catch (SuperAdminRecoveryRejected) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'recovery_rejected',$requestId);
            throw new \DomainException('Recovery could not be completed. Verify the credentials and contact addresses or use the approved recovery process.');
        } catch (SuperAdminRecoveryNotificationFailed) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'recovery_notification_failed',$requestId,'failed',$sessionVersion,$sessionVersion);
            throw new \RuntimeException('Recovery notifications could not be delivered. No recovery changes were committed.');
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** @return array{user_id:string,primary_email:string,recovery_email:?string} */
    public function recoveryContactContext(): array
    {
        $query=$this->pdo->query(
            'SELECT u.id AS user_id,u.email AS primary_email,r.recovery_email
             FROM super_admin_recovery r JOIN users u ON u.id=r.super_admin_user_id
             WHERE r.singleton_id=1 LIMIT 1'
        );
        $row=$query->fetch();
        if (is_array($row)) {
            return [
                'user_id'=>(string)$row['user_id'],
                'primary_email'=>(string)$row['primary_email'],
                'recovery_email'=>is_string($row['recovery_email'])&&$row['recovery_email']!==''?(string)$row['recovery_email']:null,
            ];
        }
        $query=$this->pdo->query(
            'SELECT u.id AS user_id,u.email AS primary_email
             FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role_key="super_admin"
             JOIN admin_mfa_credentials m ON m.user_id=u.id AND m.enabled_at IS NOT NULL
             WHERE u.status="active" AND u.email_verified_at IS NOT NULL LIMIT 2'
        );
        $rows=$query->fetchAll();
        if (count($rows)!==1) throw new \DomainException('Exactly one active, verified Super Admin with enabled MFA is required.');
        return ['user_id'=>(string)$rows[0]['user_id'],'primary_email'=>(string)$rows[0]['primary_email'],'recovery_email'=>null];
    }

    /** Enrol verified recovery contacts and issue a fresh offline key without resetting MFA. */
    public function enrollRecovery(
        string $password,string $totpCode,string $recoveryEmail,string $reason,string $requestId
    ): string {
        $this->assertRecoveryDependencies();
        $recoveryEmail=strtolower(trim($recoveryEmail));
        $reason=trim($reason);
        if ($password==='' || strlen($password)>1024 || !preg_match('/^[0-9]{6}$/D',$totpCode) ||
            !filter_var($recoveryEmail,FILTER_VALIDATE_EMAIL) || strlen($recoveryEmail)>254 ||
            strlen($reason)<20 || strlen($reason)>500 || preg_match('/[\x00-\x1F\x7F]/',$reason)===1 ||
            strlen($requestId)<16 || strlen($requestId)>64) {
            throw new \InvalidArgumentException('Recovery enrollment input is invalid.');
        }

        $userId=null;
        $sessionBefore=null;
        try {
            $this->pdo->beginTransaction();
            $recoveryQuery=$this->pdo->query('SELECT * FROM super_admin_recovery WHERE singleton_id=1 FOR UPDATE');
            $recovery=$recoveryQuery->fetch();
            if (is_array($recovery)) {
                $userId=(string)$recovery['super_admin_user_id'];
            } else {
                $candidateQuery=$this->pdo->query(
                    'SELECT u.id FROM users u
                     JOIN user_roles r ON r.user_id=u.id AND r.role_key="super_admin"
                     JOIN admin_mfa_credentials m ON m.user_id=u.id AND m.enabled_at IS NOT NULL
                     WHERE u.status="active" AND u.email_verified_at IS NOT NULL LIMIT 2 FOR UPDATE'
                );
                $candidates=$candidateQuery->fetchAll();
                if (count($candidates)!==1) throw new SuperAdminRecoveryRejected();
                $userId=(string)$candidates[0]['id'];
            }

            $userQuery=$this->pdo->prepare(
                'SELECT id,email,password_hash,status,email_verified_at,admin_session_version
                 FROM users WHERE id=:id FOR UPDATE'
            );
            $userQuery->execute(['id'=>$userId]);
            $user=$userQuery->fetch();
            $roleQuery=$this->pdo->prepare('SELECT 1 FROM user_roles WHERE user_id=:user AND role_key="super_admin" LIMIT 1');
            $roleQuery->execute(['user'=>$userId]);
            if (!is_array($user) || $user['status']!=='active' || $user['email_verified_at']===null ||
                $roleQuery->fetchColumn()===false || !password_verify($password,(string)$user['password_hash']) ||
                strcasecmp((string)$user['email'],$recoveryEmail)===0) {
                throw new SuperAdminRecoveryRejected();
            }
            if (is_array($recovery) &&
                trim((string)$recovery['offline_recovery_key_hash'])!=='' &&
                trim((string)$recovery['recovery_email'])!=='') {
                throw new \DomainException('Super Admin recovery credentials are already enrolled.');
            }
            $primaryEmail=strtolower((string)$user['email']);
            if (!$this->emailVerification->bothAdminAddressesVerified($userId,$primaryEmail,$recoveryEmail)) {
                throw new SuperAdminRecoveryRejected();
            }

            $mfaQuery=$this->pdo->prepare(
                'SELECT encrypted_totp_secret,enabled_at,last_accepted_counter FROM admin_mfa_credentials WHERE user_id=:user FOR UPDATE'
            );
            $mfaQuery->execute(['user'=>$userId]);
            $mfa=$mfaQuery->fetch();
            if (!is_array($mfa) || $mfa['enabled_at']===null) throw new SuperAdminRecoveryRejected();
            $secret=$this->secretBox->decrypt((string)$mfa['encrypted_totp_secret'],'totp:'.$userId);
            $counter=Totp::verify($secret,$totpCode,time(),(int)$mfa['last_accepted_counter']);
            if ($counter===null) throw new SuperAdminRecoveryRejected();

            $this->assertRecoveryOperationRateLimit();
            $sessionBefore=(int)$user['admin_session_version'];
            if ($sessionBefore>=PHP_INT_MAX || (is_array($recovery)&&(int)$recovery['recovery_version']>=PHP_INT_MAX)) {
                throw new \RuntimeException('Recovery version cannot be advanced.');
            }
            $sessionAfter=$sessionBefore+1;
            $version=is_array($recovery)?(int)$recovery['recovery_version']+1:1;
            $newKey=self::newOfflineKey();
            $newHash=password_hash($newKey,PASSWORD_DEFAULT);
            if (!is_string($newHash)) throw new \RuntimeException('Could not create offline recovery key hash.');

            $this->pdo->prepare(
                'UPDATE users SET admin_session_version=:version,remember_token_hash=NULL,updated_at=UTC_TIMESTAMP() WHERE id=:id'
            )->execute(['version'=>$sessionAfter,'id'=>$userId]);
            $this->pdo->prepare(
                'UPDATE admin_mfa_credentials SET last_accepted_counter=:counter,updated_at=UTC_TIMESTAMP() WHERE user_id=:user'
            )->execute(['counter'=>$counter,'user'=>$userId]);
            $this->pdo->prepare('DELETE FROM admin_step_up_challenges WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare('DELETE FROM auth_challenges WHERE user_id=:user')->execute(['user'=>$userId]);
            if (is_array($recovery)) {
                $this->pdo->prepare(
                    'UPDATE super_admin_recovery SET recovery_email=:email,offline_recovery_key_hash=:hash,
                     recovery_version=:version,enrolled_at=COALESCE(enrolled_at,UTC_TIMESTAMP()),updated_at=UTC_TIMESTAMP()
                     WHERE singleton_id=1'
                )->execute(['email'=>$recoveryEmail,'hash'=>$newHash,'version'=>$version]);
            } else {
                $this->pdo->prepare(
                    'INSERT INTO super_admin_recovery
                     (singleton_id,super_admin_user_id,recovery_email,offline_recovery_key_hash,recovery_version,enrolled_at,updated_at)
                     VALUES (1,:user,:email,:hash,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
                )->execute(['user'=>$userId,'email'=>$recoveryEmail,'hash'=>$newHash]);
            }

            $body="Super Admin recovery credentials were enrolled for your Talyvane installation.\n\n".
                "A new offline recovery key was issued. All prior administrator sessions were invalidated. The key is displayed only in the trusted terminal that initiated enrollment.\n\n".
                "If you did not authorise this action, immediately secure the administrator account.\n\nEvent reference: ".$requestId;
            try {
                $this->mailer->send($primaryEmail,'Super Admin recovery credentials enrolled',$body);
                $this->mailer->send($recoveryEmail,'Super Admin recovery credentials enrolled',$body);
            } catch (\Throwable) {
                throw new SuperAdminRecoveryNotificationFailed();
            }
            $this->insertEvent($userId,'recovery_credentials_enrolled',$reason,'sent',$sessionBefore,$sessionAfter,$requestId);
            $this->insertEvent($userId,'notification_sent',null,'sent',$sessionBefore,$sessionAfter,$requestId);
            $this->audit->record($userId,'super_admin.recovery.enrolled','super_admin_recovery','1',$reason,
                ['recovery_version'=>is_array($recovery)?(int)$recovery['recovery_version']:0,'session_version'=>$sessionBefore],
                ['recovery_version'=>$version,'session_version'=>$sessionAfter,'verified_notification_addresses'=>2],
                $requestId,'super-admin-recovery-v1');
            $this->pdo->commit();
            return $newKey;
        } catch (SuperAdminRecoveryRateLimited) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'recovery_rate_limited',$requestId);
            throw new \DomainException('Recovery enrollment is temporarily unavailable. Wait before trying again.');
        } catch (SuperAdminRecoveryRejected) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'recovery_enrollment_rejected',$requestId);
            throw new \DomainException('Recovery enrollment could not be completed. Verify the password, authenticator and both email codes.');
        } catch (SuperAdminRecoveryNotificationFailed) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'recovery_notification_failed',$requestId,'failed',$sessionBefore,$sessionBefore);
            throw new \RuntimeException('Recovery enrollment notifications failed. No recovery changes were committed.');
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Rotate the separate recovery mailbox and the offline key after fresh dual-address verification. */
    public function rotateRecoveryContacts(
        string $password,string $totpCode,string $newRecoveryEmail,string $reason,string $requestId
    ): string {
        $this->assertRecoveryDependencies();
        $newRecoveryEmail=strtolower(trim($newRecoveryEmail));
        $reason=trim($reason);
        if ($password==='' || strlen($password)>1024 || !preg_match('/^[0-9]{6}$/D',$totpCode) ||
            !filter_var($newRecoveryEmail,FILTER_VALIDATE_EMAIL) || strlen($newRecoveryEmail)>254 ||
            strlen($reason)<20 || strlen($reason)>500 || preg_match('/[\x00-\x1F\x7F]/',$reason)===1 ||
            strlen($requestId)<16 || strlen($requestId)>64) {
            throw new \InvalidArgumentException('Recovery contact rotation input is invalid.');
        }

        $userId=null;
        $sessionBefore=null;
        try {
            $this->pdo->beginTransaction();
            $recoveryQuery=$this->pdo->query('SELECT * FROM super_admin_recovery WHERE singleton_id=1 FOR UPDATE');
            $recovery=$recoveryQuery->fetch();
            if (!is_array($recovery) || trim((string)$recovery['recovery_email'])==='' ||
                trim((string)$recovery['offline_recovery_key_hash'])==='') {
                throw new SuperAdminRecoveryRejected();
            }
            $userId=(string)$recovery['super_admin_user_id'];
            $userQuery=$this->pdo->prepare(
                'SELECT id,email,password_hash,status,email_verified_at,admin_session_version
                 FROM users WHERE id=:id FOR UPDATE'
            );
            $userQuery->execute(['id'=>$userId]);
            $user=$userQuery->fetch();
            if (!is_array($user) || $user['status']!=='active' || $user['email_verified_at']===null ||
                !password_verify($password,(string)$user['password_hash'])) {
                throw new SuperAdminRecoveryRejected();
            }
            $primaryEmail=strtolower((string)$user['email']);
            $oldRecoveryEmail=strtolower((string)$recovery['recovery_email']);
            if (strcasecmp($primaryEmail,$newRecoveryEmail)===0 || strcasecmp($oldRecoveryEmail,$newRecoveryEmail)===0 ||
                !$this->emailVerification->bothAdminAddressesVerified($userId,$primaryEmail,$newRecoveryEmail)) {
                throw new SuperAdminRecoveryRejected();
            }

            $mfaQuery=$this->pdo->prepare(
                'SELECT encrypted_totp_secret,enabled_at,last_accepted_counter FROM admin_mfa_credentials WHERE user_id=:user FOR UPDATE'
            );
            $mfaQuery->execute(['user'=>$userId]);
            $mfa=$mfaQuery->fetch();
            if (!is_array($mfa) || $mfa['enabled_at']===null) throw new SuperAdminRecoveryRejected();
            $secret=$this->secretBox->decrypt((string)$mfa['encrypted_totp_secret'],'totp:'.$userId);
            $counter=Totp::verify($secret,$totpCode,time(),(int)$mfa['last_accepted_counter']);
            if ($counter===null) throw new SuperAdminRecoveryRejected();

            $this->assertRecoveryOperationRateLimit();
            $sessionBefore=(int)$user['admin_session_version'];
            $recoveryVersion=(int)$recovery['recovery_version'];
            if ($sessionBefore>=PHP_INT_MAX || $recoveryVersion>=PHP_INT_MAX) {
                throw new \RuntimeException('Recovery version cannot be advanced.');
            }
            $sessionAfter=$sessionBefore+1;
            $newVersion=$recoveryVersion+1;
            $newKey=self::newOfflineKey();
            $newHash=password_hash($newKey,PASSWORD_DEFAULT);
            if (!is_string($newHash)) throw new \RuntimeException('Could not create offline recovery key hash.');

            $this->pdo->prepare(
                'UPDATE users SET admin_session_version=:version,remember_token_hash=NULL,updated_at=UTC_TIMESTAMP() WHERE id=:id'
            )->execute(['version'=>$sessionAfter,'id'=>$userId]);
            $this->pdo->prepare(
                'UPDATE admin_mfa_credentials SET last_accepted_counter=:counter,updated_at=UTC_TIMESTAMP() WHERE user_id=:user'
            )->execute(['counter'=>$counter,'user'=>$userId]);
            $this->pdo->prepare('DELETE FROM admin_step_up_challenges WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare('DELETE FROM auth_challenges WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare(
                'UPDATE super_admin_recovery SET recovery_email=:email,offline_recovery_key_hash=:hash,
                 recovery_version=:version,updated_at=UTC_TIMESTAMP() WHERE singleton_id=1'
            )->execute(['email'=>$newRecoveryEmail,'hash'=>$newHash,'version'=>$newVersion]);

            $body="Super Admin recovery notification contacts and the offline recovery key were rotated for your Talyvane installation.\n\n".
                "All prior administrator sessions were invalidated. A replacement offline key is displayed only in the trusted terminal that initiated this operation.\n\n".
                "If you did not authorise this change, immediately secure the administrator account.\n\nEvent reference: ".$requestId;
            try {
                $this->mailer->send($primaryEmail,'Super Admin recovery contacts rotated',$body);
                $this->mailer->send($oldRecoveryEmail,'Super Admin recovery contacts rotated',$body);
                $this->mailer->send($newRecoveryEmail,'Super Admin recovery contacts rotated',$body);
            } catch (\Throwable) {
                throw new SuperAdminRecoveryNotificationFailed();
            }
            $this->insertEvent($userId,'recovery_contacts_rotated',$reason,'sent',$sessionBefore,$sessionAfter,$requestId);
            $this->insertEvent($userId,'notification_sent',null,'sent',$sessionBefore,$sessionAfter,$requestId);
            $this->audit->record($userId,'super_admin.recovery.contacts_rotated','super_admin_recovery','1',$reason,
                ['recovery_contact_present'=>true,'recovery_version'=>$recoveryVersion,'session_version'=>$sessionBefore],
                ['recovery_contact_rotated'=>true,'recovery_version'=>$newVersion,'session_version'=>$sessionAfter,'notifications'=>3],
                $requestId,'super-admin-recovery-v1');
            $this->pdo->commit();
            return $newKey;
        } catch (SuperAdminRecoveryRateLimited) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'recovery_rate_limited',$requestId);
            throw new \DomainException('Recovery contact rotation is temporarily unavailable. Wait before trying again.');
        } catch (SuperAdminRecoveryRejected) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'recovery_contacts_rotation_rejected',$requestId);
            throw new \DomainException('Recovery contact rotation could not be completed. Verify the password, authenticator and both email codes.');
        } catch (SuperAdminRecoveryNotificationFailed) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'recovery_notification_failed',$requestId,'failed',$sessionBefore,$sessionBefore);
            throw new \RuntimeException('Recovery contact notifications failed. No recovery changes were committed.');
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** @return array{user_id:string,email:string} */
    public function findEligibleOwnerByEmail(string $email): array
    {
        $email=strtolower(trim($email));
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Owner email address is invalid.');
        $query=$this->pdo->prepare(
            'SELECT u.id,u.email FROM users u
             INNER JOIN user_roles r ON r.user_id=u.id AND r.role_key="owner"
             INNER JOIN admin_mfa_credentials m ON m.user_id=u.id AND m.enabled_at IS NOT NULL
             WHERE LOWER(u.email)=:email AND u.status="active" AND u.email_verified_at IS NOT NULL LIMIT 2'
        );
        $query->execute(['email'=>$email]);
        $rows=$query->fetchAll();
        if (count($rows)!==1) throw new \DomainException('A unique active, verified Owner with enabled MFA is required.');
        return ['user_id'=>(string)$rows[0]['id'],'email'=>(string)$rows[0]['email']];
    }

    /** @return list<array{slot:int,user_id:string,email:string}> */
    public function configuredBreakGlassGuardians(): array
    {
        $query=$this->pdo->query(
            'SELECT g.slot,g.user_id,u.email FROM super_admin_recovery_guardians g
             INNER JOIN users u ON u.id=g.user_id ORDER BY g.slot'
        );
        return array_map(static fn(array $row):array=>[
            'slot'=>(int)$row['slot'],'user_id'=>(string)$row['user_id'],'email'=>(string)$row['email'],
        ],$query->fetchAll());
    }

    /**
     * Configure exactly two distinct, independent, verified Owner custodians.
     * @param list<array{user_id:string,email:string,password:string,totp_code:string}> $guardians
     */
    public function configureBreakGlass(
        string $superAdminPassword,string $superAdminTotp,array $guardians,string $reason,string $requestId
    ): void {
        $this->assertBreakGlassDependencies();
        $this->validateBreakGlassInput($reason,$requestId);
        if (count($guardians)!==2 || (string)($guardians[0]['user_id']??'')===(string)($guardians[1]['user_id']??'')) {
            throw new \InvalidArgumentException('Exactly two distinct recovery guardians are required.');
        }
        $emails=array_map(static fn(array $g):string=>strtolower(trim((string)($g['email']??''))),$guardians);
        if (!filter_var($emails[0],FILTER_VALIDATE_EMAIL)||!filter_var($emails[1],FILTER_VALIDATE_EMAIL)||
            $emails[0]===$emails[1]) throw new \InvalidArgumentException('Two distinct guardian email addresses are required.');

        $userId=null;
        $sessionBefore=null;
        try {
            $this->pdo->beginTransaction();
            $controlQuery=$this->pdo->query('SELECT * FROM super_admin_recovery WHERE singleton_id=1 FOR UPDATE');
            $control=$controlQuery->fetch();
            if (!is_array($control) || trim((string)$control['recovery_email'])==='' ||
                trim((string)$control['offline_recovery_key_hash'])==='') throw new SuperAdminRecoveryRejected();
            $userId=(string)$control['super_admin_user_id'];
            $adminQuery=$this->pdo->prepare(
                'SELECT u.id,u.email,u.password_hash,u.status,u.email_verified_at,u.admin_session_version,
                        m.encrypted_totp_secret,m.enabled_at,m.last_accepted_counter
                 FROM users u
                 INNER JOIN user_roles r ON r.user_id=u.id AND r.role_key="super_admin"
                 INNER JOIN admin_mfa_credentials m ON m.user_id=u.id AND m.enabled_at IS NOT NULL
                 WHERE u.id=:id LIMIT 1 FOR UPDATE'
            );
            $adminQuery->execute(['id'=>$userId]);
            $admin=$adminQuery->fetch();
            if (!is_array($admin) || $admin['status']!=='active' || $admin['email_verified_at']===null ||
                !password_verify($superAdminPassword,(string)$admin['password_hash'])) {
                throw new SuperAdminRecoveryRejected();
            }
            if ((int)$this->pdo->query('SELECT COUNT(*) FROM super_admin_recovery_guardians')->fetchColumn()!==0) {
                throw new \DomainException('Break-glass guardians are already configured. Clear the existing assignment first.');
            }
            $adminSecret=$this->secretBox->decrypt((string)$admin['encrypted_totp_secret'],'totp:'.$userId);
            $adminStep=Totp::verify($adminSecret,$superAdminTotp,time(),(int)$admin['last_accepted_counter']);
            if ($adminStep===null) throw new SuperAdminRecoveryRejected();

            $verified=[];
            foreach ($guardians as $index=>$guardian) {
                $guardianId=(string)($guardian['user_id']??'');
                $guardianEmail=strtolower(trim((string)($guardian['email']??'')));
                $query=$this->pdo->prepare(
                    'SELECT u.id,u.email,u.password_hash,u.status,u.email_verified_at,
                            m.encrypted_totp_secret,m.enabled_at,m.last_accepted_counter
                     FROM users u
                     INNER JOIN user_roles r ON r.user_id=u.id AND r.role_key="owner"
                     INNER JOIN admin_mfa_credentials m ON m.user_id=u.id AND m.enabled_at IS NOT NULL
                     WHERE u.id=:id LIMIT 1 FOR UPDATE'
                );
                $query->execute(['id'=>$guardianId]);
                $row=$query->fetch();
                if (!is_array($row) || $row['status']!=='active' || $row['email_verified_at']===null ||
                    strcasecmp((string)$row['email'],$guardianEmail)!==0 ||
                    strcasecmp((string)$row['email'],(string)$admin['email'])===0 ||
                    strcasecmp((string)$row['email'],(string)$control['recovery_email'])===0 ||
                    !password_verify((string)($guardian['password']??''),(string)$row['password_hash']) ||
                    !$this->emailVerification->claimGuardianEmailVerification($guardianId,$guardianEmail)) {
                    throw new SuperAdminRecoveryRejected();
                }
                $secret=$this->secretBox->decrypt((string)$row['encrypted_totp_secret'],'totp:'.$guardianId);
                $step=Totp::verify($secret,(string)($guardian['totp_code']??''),time(),(int)$row['last_accepted_counter']);
                if ($step===null) throw new SuperAdminRecoveryRejected();
                $verified[]=['id'=>$guardianId,'email'=>(string)$row['email'],'secret'=>$secret,'step'=>$step,'password'=>(string)$guardian['password']];
            }
            if (hash_equals($verified[0]['secret'],$verified[1]['secret']) ||
                password_verify($verified[0]['password'],(string)$this->fetchPasswordHash($verified[1]['id'])) ||
                password_verify($verified[1]['password'],(string)$this->fetchPasswordHash($verified[0]['id']))) {
                throw new SuperAdminRecoveryRejected();
            }
            $sessionBefore=(int)$admin['admin_session_version'];
            if ($sessionBefore>=PHP_INT_MAX) throw new \RuntimeException('Administrator session version cannot be advanced.');
            $sessionAfter=$sessionBefore+1;
            $this->pdo->prepare(
                'UPDATE admin_mfa_credentials SET last_accepted_counter=:counter,updated_at=UTC_TIMESTAMP() WHERE user_id=:user'
            )->execute(['counter'=>$adminStep,'user'=>$userId]);
            $this->pdo->prepare(
                'UPDATE users SET admin_session_version=:version,remember_token_hash=NULL,updated_at=UTC_TIMESTAMP() WHERE id=:id'
            )->execute(['version'=>$sessionAfter,'id'=>$userId]);
            foreach ($verified as $index=>$guardian) {
                $this->pdo->prepare(
                    'UPDATE admin_mfa_credentials SET last_accepted_counter=:counter,updated_at=UTC_TIMESTAMP() WHERE user_id=:user'
                )->execute(['counter'=>$guardian['step'],'user'=>$guardian['id']]);
                $this->pdo->prepare(
                    'INSERT INTO super_admin_recovery_guardians (id,slot,user_id,enrolled_at,last_used_at,created_at,updated_at)
                     VALUES (:id,:slot,:user,UTC_TIMESTAMP(),NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
                )->execute(['id'=>self::uuid(),'slot'=>$index+1,'user'=>$guardian['id']]);
            }

            $addresses=array_values(array_unique([
                strtolower((string)$admin['email']),strtolower((string)$control['recovery_email']),
                strtolower($verified[0]['email']),strtolower($verified[1]['email']),
            ]));
            $body="Two-owner Super Admin break-glass recovery guardians were configured for your Talyvane installation.\n\n".
                "No recovery was performed. If you did not authorise this configuration, secure the administrator account immediately.\n\nEvent reference: ".$requestId;
            try {
                foreach ($addresses as $address) $this->mailer->send($address,'Talyvane break-glass guardians configured',$body);
            } catch (\Throwable) {
                throw new SuperAdminRecoveryNotificationFailed();
            }
            $this->insertEvent($userId,'break_glass_guardians_configured',$reason,'sent',$sessionBefore,$sessionAfter,$requestId);
            $this->insertEvent($userId,'notification_sent',null,'sent',$sessionBefore,$sessionAfter,$requestId);
            $this->audit->record($userId,'super_admin.break_glass.guardians_configured','super_admin_recovery_guardians','1',$reason,
                ['guardian_count'=>0,'session_version'=>$sessionBefore],
                ['guardian_count'=>2,'notification_count'=>count($addresses),'session_version'=>$sessionAfter],
                $requestId,'super-admin-break-glass-v1');
            $this->pdo->commit();
        } catch (SuperAdminRecoveryRejected) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'break_glass_rejected',$requestId);
            throw new \DomainException('Two-owner break-glass configuration could not be completed. Verify all three passwords, authenticator codes and fresh guardian email codes.');
        } catch (SuperAdminRecoveryNotificationFailed) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'break_glass_notification_failed',$requestId,'failed',$sessionBefore,$sessionBefore);
            throw new \RuntimeException('Break-glass configuration notices failed. No guardian assignment was committed.');
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** @param list<array{user_id:string,email:string,password:string,totp_code:string}> $guardians */
    public function recoverWithBreakGlass(array $guardians,string $newPassword,string $reason,string $requestId): string
    {
        $this->assertBreakGlassDependencies();
        $this->validateBreakGlassInput($reason,$requestId);
        if (!$this->isStrongBreakGlassPassword($newPassword) || count($guardians)!==2) {
            throw new \InvalidArgumentException('Break-glass recovery requires a strong new password and two guardians.');
        }
        $ids=array_map(static fn(array $g):string=>(string)($g['user_id']??''),$guardians);
        if ($ids[0]===''||$ids[1]===''||$ids[0]===$ids[1]) throw new \InvalidArgumentException('Two distinct configured guardians are required.');

        $userId=null;
        $sessionBefore=null;
        try {
            $this->pdo->beginTransaction();
            $controlQuery=$this->pdo->query('SELECT * FROM super_admin_recovery WHERE singleton_id=1 FOR UPDATE');
            $control=$controlQuery->fetch();
            if (!is_array($control) || trim((string)$control['recovery_email'])==='' ||
                trim((string)$control['offline_recovery_key_hash'])==='') throw new SuperAdminRecoveryRejected();
            $userId=(string)$control['super_admin_user_id'];
            $adminQuery=$this->pdo->prepare(
                'SELECT u.id,u.email,u.password_hash,u.status,u.email_verified_at,u.admin_session_version
                 FROM users u INNER JOIN user_roles r ON r.user_id=u.id AND r.role_key="super_admin"
                 WHERE u.id=:id LIMIT 1 FOR UPDATE'
            );
            $adminQuery->execute(['id'=>$userId]);
            $admin=$adminQuery->fetch();
            if (!is_array($admin)||$admin['status']!=='active'||$admin['email_verified_at']===null) {
                throw new SuperAdminRecoveryRejected();
            }
            $this->pdo->query('SELECT slot FROM super_admin_recovery_guardians ORDER BY slot FOR UPDATE')->fetchAll();
            $assignments=$this->configuredBreakGlassGuardians();
            if (count($assignments)!==2 || $assignments[0]['slot']!==1 || $assignments[1]['slot']!==2 ||
                [$assignments[0]['user_id'],$assignments[1]['user_id']]!==$ids) {
                throw new SuperAdminRecoveryRejected();
            }
            $this->assertBreakGlassRateLimit();
            $verified=[];
            foreach ($guardians as $guardian) {
                $guardianId=(string)$guardian['user_id'];
                $guardianEmail=strtolower(trim((string)$guardian['email']));
                $query=$this->pdo->prepare(
                    'SELECT u.id,u.email,u.password_hash,u.status,u.email_verified_at,
                            m.encrypted_totp_secret,m.enabled_at,m.last_accepted_counter
                     FROM users u INNER JOIN user_roles r ON r.user_id=u.id AND r.role_key="owner"
                     INNER JOIN admin_mfa_credentials m ON m.user_id=u.id AND m.enabled_at IS NOT NULL
                     WHERE u.id=:id LIMIT 1 FOR UPDATE'
                );
                $query->execute(['id'=>$guardianId]);
                $row=$query->fetch();
                if (!is_array($row)||$row['status']!=='active'||$row['email_verified_at']===null||
                    strcasecmp((string)$row['email'],$guardianEmail)!==0||
                    strcasecmp((string)$row['email'],(string)$admin['email'])===0||
                    strcasecmp((string)$row['email'],(string)$control['recovery_email'])===0||
                    !password_verify((string)($guardian['password']??''),(string)$row['password_hash'])||
                    !$this->emailVerification->claimGuardianEmailVerification($guardianId,$guardianEmail)) {
                    throw new SuperAdminRecoveryRejected();
                }
                $secret=$this->secretBox->decrypt((string)$row['encrypted_totp_secret'],'totp:'.$guardianId);
                $step=Totp::verify($secret,(string)($guardian['totp_code']??''),time(),(int)$row['last_accepted_counter']);
                if ($step===null) throw new SuperAdminRecoveryRejected();
                $verified[]=['id'=>$guardianId,'email'=>(string)$row['email'],'secret'=>$secret,'step'=>$step,'password'=>(string)$guardian['password']];
            }
            if (hash_equals($verified[0]['secret'],$verified[1]['secret']) ||
                password_verify($verified[0]['password'],(string)$this->fetchPasswordHash($verified[1]['id'])) ||
                password_verify($verified[1]['password'],(string)$this->fetchPasswordHash($verified[0]['id']))) {
                throw new SuperAdminRecoveryRejected();
            }

            $sessionBefore=(int)$admin['admin_session_version'];
            $recoveryVersion=(int)$control['recovery_version'];
            if ($sessionBefore>=PHP_INT_MAX||$recoveryVersion>=PHP_INT_MAX) throw new \RuntimeException('Recovery versions cannot be advanced.');
            $sessionAfter=$sessionBefore+1;
            $newKey=self::newOfflineKey();
            $newHash=password_hash($newKey,PASSWORD_DEFAULT);
            $passwordHash=password_hash($newPassword,PASSWORD_DEFAULT);
            if (!is_string($newHash)||!is_string($passwordHash)) throw new \RuntimeException('Break-glass credentials could not be rotated.');

            foreach ($verified as $guardian) {
                $this->pdo->prepare(
                    'UPDATE admin_mfa_credentials SET last_accepted_counter=:counter,updated_at=UTC_TIMESTAMP() WHERE user_id=:user'
                )->execute(['counter'=>$guardian['step'],'user'=>$guardian['id']]);
                $this->pdo->prepare(
                    'UPDATE super_admin_recovery_guardians SET last_used_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE user_id=:user'
                )->execute(['user'=>$guardian['id']]);
            }
            $this->pdo->prepare(
                'UPDATE users SET password_hash=:password,first_login_required=0,admin_session_version=:version,
                 remember_token_hash=NULL,updated_at=UTC_TIMESTAMP() WHERE id=:id'
            )->execute(['password'=>$passwordHash,'version'=>$sessionAfter,'id'=>$userId]);
            $this->pdo->prepare('DELETE FROM admin_mfa_recovery_codes WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare('DELETE FROM admin_mfa_credentials WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare('DELETE FROM admin_step_up_challenges WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare('DELETE FROM auth_challenges WHERE user_id=:user')->execute(['user'=>$userId]);
            $this->pdo->prepare(
                'UPDATE super_admin_recovery SET offline_recovery_key_hash=:hash,recovery_version=:version,
                 updated_at=UTC_TIMESTAMP() WHERE singleton_id=1'
            )->execute(['hash'=>$newHash,'version'=>$recoveryVersion+1]);

            $addresses=array_values(array_unique([
                strtolower((string)$admin['email']),strtolower((string)$control['recovery_email']),
                strtolower($verified[0]['email']),strtolower($verified[1]['email']),
            ]));
            $body="Two-owner break-glass recovery was completed for your Talyvane installation.\n\n".
                "The Super Admin password and offline recovery key were rotated, the prior MFA credential was revoked, and all prior administrator sessions were invalidated. Sign in with the replacement password and enrol MFA again.\n\n".
                "If you did not authorise this recovery, immediately secure the deployment and investigate the event.\n\nEvent reference: ".$requestId;
            try {
                foreach ($addresses as $address) $this->mailer->send($address,'Talyvane Super Admin break-glass recovery completed',$body);
            } catch (\Throwable) {
                throw new SuperAdminRecoveryNotificationFailed();
            }
            $this->insertEvent($userId,'break_glass_completed',$reason,'sent',$sessionBefore,$sessionAfter,$requestId);
            $this->insertEvent($userId,'notification_sent',null,'sent',$sessionBefore,$sessionAfter,$requestId);
            $this->audit->record($userId,'super_admin.break_glass.completed','super_admin_recovery','1',$reason,
                ['recovery_version'=>$recoveryVersion,'session_version'=>$sessionBefore,'guardian_count'=>2],
                ['recovery_version'=>$recoveryVersion+1,'session_version'=>$sessionAfter,'mfa_reset'=>true,'notification_count'=>count($addresses)],
                $requestId,'super-admin-break-glass-v1');
            $this->pdo->commit();
            return $newKey;
        } catch (SuperAdminRecoveryRateLimited) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'break_glass_rate_limited',$requestId);
            throw new \DomainException('Break-glass recovery is temporarily unavailable. Wait 15 minutes before retrying.');
        } catch (SuperAdminRecoveryRejected) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'break_glass_rejected',$requestId);
            throw new \DomainException('Break-glass recovery could not be completed. Verify both guardian passwords, authenticator codes and email approvals.');
        } catch (SuperAdminRecoveryNotificationFailed) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'break_glass_notification_failed',$requestId,'failed',$sessionBefore,$sessionBefore);
            throw new \RuntimeException('Break-glass notifications failed. No recovery changes were committed.');
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    public function clearBreakGlass(string $password,string $totpCode,string $reason,string $requestId): void
    {
        $this->assertBreakGlassDependencies();
        $this->validateBreakGlassInput($reason,$requestId);
        $userId=null;
        $sessionBefore=null;
        try {
            $this->pdo->beginTransaction();
            $controlQuery=$this->pdo->query('SELECT * FROM super_admin_recovery WHERE singleton_id=1 FOR UPDATE');
            $control=$controlQuery->fetch();
            if (!is_array($control)) throw new SuperAdminRecoveryRejected();
            $userId=(string)$control['super_admin_user_id'];
            $query=$this->pdo->prepare(
                'SELECT u.id,u.email,u.password_hash,u.status,u.admin_session_version,
                        m.encrypted_totp_secret,m.enabled_at,m.last_accepted_counter
                 FROM users u INNER JOIN user_roles r ON r.user_id=u.id AND r.role_key="super_admin"
                 INNER JOIN admin_mfa_credentials m ON m.user_id=u.id AND m.enabled_at IS NOT NULL
                 WHERE u.id=:id LIMIT 1 FOR UPDATE'
            );
            $query->execute(['id'=>$userId]);
            $admin=$query->fetch();
            if (!is_array($admin)||$admin['status']!=='active'||
                !password_verify($password,(string)$admin['password_hash'])) throw new SuperAdminRecoveryRejected();
            $secret=$this->secretBox->decrypt((string)$admin['encrypted_totp_secret'],'totp:'.$userId);
            $step=Totp::verify($secret,$totpCode,time(),(int)$admin['last_accepted_counter']);
            if ($step===null) throw new SuperAdminRecoveryRejected();

            $this->pdo->query('SELECT slot FROM super_admin_recovery_guardians ORDER BY slot FOR UPDATE')->fetchAll();
            $assignments=$this->configuredBreakGlassGuardians();
            if ($assignments===[]) throw new \DomainException('No break-glass guardian assignment is configured.');
            $addresses=[strtolower((string)$admin['email'])];
            if (filter_var((string)$control['recovery_email'],FILTER_VALIDATE_EMAIL)) $addresses[]=strtolower((string)$control['recovery_email']);
            foreach ($assignments as $assignment) $addresses[]=strtolower($assignment['email']);
            $addresses=array_values(array_unique($addresses));
            $sessionBefore=(int)$admin['admin_session_version'];
            if ($sessionBefore>=PHP_INT_MAX) throw new \RuntimeException('Administrator session version cannot be advanced.');
            $sessionAfter=$sessionBefore+1;
            $this->pdo->prepare('UPDATE admin_mfa_credentials SET last_accepted_counter=:counter,updated_at=UTC_TIMESTAMP() WHERE user_id=:user')
                ->execute(['counter'=>$step,'user'=>$userId]);
            $this->pdo->exec('DELETE FROM super_admin_recovery_guardians');
            $this->pdo->prepare(
                'UPDATE users SET admin_session_version=:version,remember_token_hash=NULL,updated_at=UTC_TIMESTAMP() WHERE id=:id'
            )->execute(['version'=>$sessionAfter,'id'=>$userId]);

            $body="Two-owner break-glass recovery guardians were removed from your Talyvane installation.\n\n".
                "The two-owner recovery path is unavailable until two new independent Owners are enrolled. If you did not authorise this change, secure the administrator account immediately.\n\nEvent reference: ".$requestId;
            try {
                foreach ($addresses as $address) $this->mailer->send($address,'Talyvane break-glass guardians cleared',$body);
            } catch (\Throwable) {
                throw new SuperAdminRecoveryNotificationFailed();
            }
            $this->insertEvent($userId,'break_glass_guardians_cleared',$reason,'sent',$sessionBefore,$sessionAfter,$requestId);
            $this->audit->record($userId,'super_admin.break_glass.guardians_cleared','super_admin_recovery_guardians','1',$reason,
                ['guardian_count'=>count($assignments),'session_version'=>$sessionBefore],
                ['guardian_count'=>0,'session_version'=>$sessionAfter,'notification_count'=>count($addresses)],
                $requestId,'super-admin-break-glass-v1');
            $this->pdo->commit();
        } catch (SuperAdminRecoveryRejected) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'break_glass_rejected',$requestId);
            throw new \DomainException('Break-glass guardian removal could not be completed. Verify the Super Admin password and authenticator.');
        } catch (SuperAdminRecoveryNotificationFailed) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->recordFailure($userId,'break_glass_notification_failed',$requestId,'failed',$sessionBefore,$sessionBefore);
            throw new \RuntimeException('Break-glass removal notices failed. No guardian assignment was cleared.');
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    private function assertBreakGlassDependencies(): void
    {
        $this->assertRecoveryDependencies();
    }

    private function validateBreakGlassInput(string $reason,string $requestId): void
    {
        if (strlen(trim($reason))<20||strlen(trim($reason))>500||preg_match('/[\x00-\x1F\x7F]/',$reason)===1||
            strlen($requestId)<16||strlen($requestId)>64) {
            throw new \InvalidArgumentException('Break-glass audit context is invalid.');
        }
    }

    private function assertBreakGlassRateLimit(): void
    {
        $query=$this->pdo->query(
            'SELECT COUNT(*) FROM super_admin_recovery_events
             WHERE event_key IN ("break_glass_rejected","break_glass_rate_limited","break_glass_notification_failed")
               AND created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)'
        );
        if ((int)$query->fetchColumn()>=5) throw new SuperAdminRecoveryRateLimited();
    }

    private function isStrongBreakGlassPassword(string $password): bool
    {
        return strlen($password)>=14&&strlen($password)<=1024&&
            preg_match('/[a-z]/',$password)===1&&preg_match('/[A-Z]/',$password)===1&&
            preg_match('/[0-9]/',$password)===1&&preg_match('/[^A-Za-z0-9]/',$password)===1;
    }

    private function fetchPasswordHash(string $userId): string
    {
        $query=$this->pdo->prepare('SELECT password_hash FROM users WHERE id=:id LIMIT 1');
        $query->execute(['id'=>$userId]);
        $value=$query->fetchColumn();
        return is_string($value)?$value:'';
    }

    private function assertRecoveryOperationRateLimit(): void
    {
        $query=$this->pdo->query(
            'SELECT COUNT(*) FROM super_admin_recovery_events
             WHERE event_key IN ("recovery_rejected","recovery_rate_limited","recovery_enrollment_rejected","recovery_contacts_rotation_rejected")
               AND created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)'
        );
        if ((int)$query->fetchColumn()>=5) throw new SuperAdminRecoveryRateLimited();
    }

    private function assertRecoveryDependencies(): void
    {
        if (!$this->emailVerification instanceof EmailVerificationService || !$this->secretBox instanceof SecretBox) {
            throw new \RuntimeException('Recovery enrollment and contact rotation require email verification and application encryption services.');
        }
    }

    private function recordFailure(
        ?string $userId,string $eventKey,string $requestId,?string $notificationStatus=null,
        ?int $sessionBefore=null,?int $sessionAfter=null
    ): void {
        $this->pdo->beginTransaction();
        try {
            $this->insertEvent($userId,$eventKey,null,$notificationStatus,$sessionBefore,$sessionAfter,$requestId);
            $this->audit->record($userId,'super_admin.recovery.attempt_recorded','super_admin_recovery','1',
                'Offline recovery attempt was not completed',
                null,['event_key'=>$eventKey,'notification_status'=>$notificationStatus],
                $requestId,'super-admin-recovery-v1');
            $this->pdo->commit();
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    private function insertEvent(
        ?string $userId,string $eventKey,?string $reason,?string $notificationStatus,
        ?int $sessionBefore,?int $sessionAfter,string $requestId
    ): void {
        $this->pdo->prepare(
            'INSERT INTO super_admin_recovery_events
             (id,actor_user_id,event_key,reason,notification_status,session_version_before,session_version_after,request_id,created_at)
             VALUES (:id,:actor,:event,:reason,:notification,:before,:after,:request,UTC_TIMESTAMP())'
        )->execute([
            'id'=>self::uuid(),'actor'=>$userId,'event'=>$eventKey,'reason'=>$reason,
            'notification'=>$notificationStatus,'before'=>$sessionBefore,'after'=>$sessionAfter,'request'=>$requestId,
        ]);
    }

    private static function newOfflineKey(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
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

final class SuperAdminRecoveryRejected extends \RuntimeException {}
final class SuperAdminRecoveryRateLimited extends \RuntimeException {}
final class SuperAdminRecoveryNotificationFailed extends \RuntimeException {}
