<?php
declare(strict_types=1);

use Talyvane\Application\Identity\EmailVerificationService;
use Talyvane\Application\Identity\SuperAdminRecoveryService;
use Talyvane\Infrastructure\Audit\AuditLogger;
use Talyvane\Infrastructure\Security\RateLimiter;
use Talyvane\Security\SecretBox;
use Talyvane\Security\Totp;

function runSuperAdminBreakGlassIntegration(PDO $pdo): int
{
    $assertions=0;
    $assert=static function(bool $ok,string $message) use (&$assertions):void {
        $assertions++;
        if (!$ok) throw new RuntimeException('Super Admin break-glass integration failed: '.$message);
    };
    $uuid=static function():string {
        $bytes=random_bytes(16);
        $bytes[6]=chr((ord($bytes[6])&0x0f)|0x40);
        $bytes[8]=chr((ord($bytes[8])&0x3f)|0x80);
        $hex=bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    };

    $seed=$pdo->query('SELECT super_admin_user_id,recovery_email,recovery_version FROM super_admin_recovery WHERE singleton_id=1')->fetch();
    if (!is_array($seed)||trim((string)$seed['recovery_email'])==='') {
        throw new RuntimeException('A verified Super Admin recovery contact must exist before break-glass integration.');
    }
    $adminId=(string)$seed['super_admin_user_id'];
    $adminEmail=(string)$pdo->query('SELECT email FROM users WHERE id='.$pdo->quote($adminId))->fetchColumn();
    $appKey=str_repeat('R',32);
    $box=new SecretBox($appKey);
    $adminSecret=Totp::generateSecret();
    $adminPassword='Existing-Super-Admin-Password-934!';
    $pdo->prepare(
        'UPDATE users SET password_hash=:password,admin_session_version=50,remember_token_hash=:remember,
         first_login_required=0,updated_at=UTC_TIMESTAMP() WHERE id=:id'
    )->execute([
        'password'=>password_hash($adminPassword,PASSWORD_DEFAULT),
        'remember'=>hash('sha256','break-glass-old-remember-token'),'id'=>$adminId,
    ]);
    $pdo->prepare(
        'UPDATE admin_mfa_credentials SET encrypted_totp_secret=:secret,encryption_key_version="test-key",
         enabled_at=UTC_TIMESTAMP(),last_accepted_counter=-1,updated_at=UTC_TIMESTAMP() WHERE user_id=:user'
    )->execute(['secret'=>$box->encrypt($adminSecret,'totp:'.$adminId),'user'=>$adminId]);

    $pdo->exec('INSERT INTO roles (role_key,label) VALUES ("owner","Owner") ON DUPLICATE KEY UPDATE label=VALUES(label)');
    $guardians=[];
    foreach ([
        ['guardian-one@example.test','Guardian-One-Password-934!'],
        ['guardian-two@example.test','Guardian-Two-Password-934!'],
    ] as $index=>$fixture) {
        $id=$uuid();
        $secret=Totp::generateSecret();
        $password=$fixture[1];
        $pdo->prepare(
            'INSERT INTO users (id,email,password_hash,status,email_verified_at,first_login_required,admin_session_version,remember_token_hash,created_at,updated_at)
             VALUES (:id,:email,:password,"active",UTC_TIMESTAMP(),0,1,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
        )->execute(['id'=>$id,'email'=>$fixture[0],'password'=>password_hash($password,PASSWORD_DEFAULT)]);
        $pdo->prepare(
            'INSERT INTO user_roles (user_id,role_key,granted_by,granted_at) VALUES (:user,"owner",:admin,UTC_TIMESTAMP())'
        )->execute(['user'=>$id,'admin'=>$adminId]);
        $pdo->prepare(
            'INSERT INTO admin_mfa_credentials (user_id,encrypted_totp_secret,encryption_key_version,enabled_at,last_accepted_counter,created_at,updated_at)
             VALUES (:user,:secret,"test-key",UTC_TIMESTAMP(),-1,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
        )->execute(['user'=>$id,'secret'=>$box->encrypt($secret,'totp:'.$id)]);
        $guardians[]=['user_id'=>$id,'email'=>$fixture[0],'password'=>$password,'totp_code'=>Totp::codeAt($secret,time()),'secret'=>$secret];
    }

    $mailer=new SuperAdminRecoveryTestMailer();
    $audit=new AuditLogger($pdo);
    $verification=new EmailVerificationService(
        $pdo,$mailer,new RateLimiter($pdo,hash_hmac('sha256','talyvane-rate-limiter-v1',$appKey,true)),
        $audit,hash_hmac('sha256','talyvane-email-verification-v1',$appKey,true)
    );
    $service=new SuperAdminRecoveryService($pdo,$mailer,$audit,$verification,$box);

    $verifyGuardianEmails=static function() use ($verification,$mailer,$guardians,$assert):void {
        foreach($guardians as $guardian) {
            $before=count($mailer->messages);
            $verification->issue($guardian['user_id'],$guardian['email'],'guardian_break_glass');
            $message=$mailer->messages[$before]??null;
            if (!is_array($message)||!preg_match('/Your verification code is: ([0-9]{6})/',$message['body'],$match)) {
                throw new RuntimeException('Guardian email verification code was not delivered by the test mailer.');
            }
            $assert($verification->verify($guardian['user_id'],$guardian['email'],'guardian_break_glass',$match[1]),
                'fresh one-time guardian email challenge verifies');
            $assert($verification->guardianEmailVerified($guardian['user_id'],$guardian['email']),
                'guardian email proof is bound to an active verified Owner with MFA');
        }
    };

    $verifyGuardianEmails();
    $service->configureBreakGlass(
        $adminPassword,Totp::codeAt($adminSecret,time()),$guardians,
        'Configure two independent Owner recovery guardians',bin2hex(random_bytes(16))
    );
    $assigned=$service->configuredBreakGlassGuardians();
    $adminVersion=(int)$pdo->query('SELECT admin_session_version FROM users WHERE id='.$pdo->quote($adminId))->fetchColumn();
    $assert(count($assigned)===2 && $assigned[0]['slot']===1 && $assigned[1]['slot']===2,
        'configuration persists exactly two distinct, ordered Owner guardian assignments');
    $assert($adminVersion===51,'configuration invalidates previous Super Admin sessions');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM super_admin_recovery_events WHERE event_key="break_glass_guardians_configured"')->fetchColumn()===1,
        'configuration creates an attributable recovery event');
    foreach($guardians as $guardian) {
        $assert(!$verification->guardianEmailVerified($guardian['user_id'],$guardian['email']),
            'verified guardian email proof cannot be replayed after configuration consumes it');
    }

    try {
        $pdo->prepare('UPDATE users SET status="disabled" WHERE id=:id')->execute(['id'=>$guardians[0]['user_id']]);
        $assert(false,'assigned guardian deactivation must be blocked by the database');
    } catch (PDOException) {
        $assert(true,'assigned guardian deactivation is blocked by the database');
    }
    try {
        $pdo->prepare('DELETE FROM user_roles WHERE user_id=:id AND role_key="owner"')->execute(['id'=>$guardians[1]['user_id']]);
        $assert(false,'assigned guardian Owner-role removal must be blocked by the database');
    } catch (PDOException) {
        $assert(true,'assigned guardian Owner-role removal is blocked by the database');
    }
    try {
        $pdo->prepare('UPDATE super_admin_recovery_guardians SET user_id=:other WHERE user_id=:id')
            ->execute(['other'=>$adminId,'id'=>$guardians[0]['user_id']]);
        $assert(false,'guardian identity mutation must be blocked by the database');
    } catch (PDOException) {
        $assert(true,'guardian identity mutation is blocked by the database');
    }

    try {
        $pdo->prepare('UPDATE admin_mfa_credentials SET enabled_at=NULL WHERE user_id=:id')
            ->execute(['id'=>$guardians[0]['user_id']]);
        $assert(false,'assigned guardian MFA disablement must be blocked by the database');
    } catch (PDOException) {
        $assert(true,'assigned guardian MFA disablement is blocked by the database');
    }
    try {
        $pdo->prepare('DELETE FROM admin_mfa_credentials WHERE user_id=:id')->execute(['id'=>$guardians[1]['user_id']]);
        $assert(false,'assigned guardian MFA deletion must be blocked by the database');
    } catch (PDOException) {
        $assert(true,'assigned guardian MFA deletion is blocked by the database');
    }

    $pdo->prepare('UPDATE admin_mfa_credentials SET last_accepted_counter=-1 WHERE user_id=:id')->execute(['id'=>$adminId]);
    $service->clearBreakGlass(
        $adminPassword,Totp::codeAt($adminSecret,time()),
        'Clear guardian assignment after controlled governance test',bin2hex(random_bytes(16))
    );
    $assert((int)$pdo->query('SELECT COUNT(*) FROM super_admin_recovery_guardians')->fetchColumn()===0,
        'current Super Admin password and non-replayed TOTP clear both guardian assignments');
    $assert((int)$pdo->query('SELECT admin_session_version FROM users WHERE id='.$pdo->quote($adminId))->fetchColumn()===52,
        'clearing guardian assignments invalidates all prior sessions');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM super_admin_recovery_events WHERE event_key="break_glass_guardians_cleared"')->fetchColumn()===1,
        'clearing guardians is recorded in the recovery event ledger');

    $pdo->prepare('UPDATE admin_mfa_credentials SET last_accepted_counter=-1 WHERE user_id=:id')->execute(['id'=>$adminId]);
    foreach($guardians as $index=>$guardian) {
        $pdo->prepare('UPDATE admin_mfa_credentials SET last_accepted_counter=-1 WHERE user_id=:id')->execute(['id'=>$guardian['user_id']]);
        $guardians[$index]['totp_code']=Totp::codeAt($guardian['secret'],time());
    }
    $verifyGuardianEmails();
    $service->configureBreakGlass(
        $adminPassword,Totp::codeAt($adminSecret,time()),$guardians,
        'Reconfigure two independent Owner recovery guardians',bin2hex(random_bytes(16))
    );

    foreach($guardians as $index=>$guardian) {
        $pdo->prepare('UPDATE admin_mfa_credentials SET last_accepted_counter=-1 WHERE user_id=:id')->execute(['id'=>$guardian['user_id']]);
        $guardians[$index]['totp_code']=Totp::codeAt($guardian['secret'],time());
    }
    $verifyGuardianEmails();
    $newPassword='Break-Glass-New-Super-Admin-Password-934!';
    $beforeRecoveryVersion=(int)$pdo->query('SELECT recovery_version FROM super_admin_recovery WHERE singleton_id=1')->fetchColumn();
    $newKey=$service->recoverWithBreakGlass(
        $guardians,$newPassword,'Recover Super Admin using two independent Owner custodians',bin2hex(random_bytes(16))
    );
    $admin=$pdo->query('SELECT password_hash,admin_session_version,remember_token_hash,first_login_required FROM users WHERE id='.$pdo->quote($adminId))->fetch();
    $recovery=$pdo->query('SELECT offline_recovery_key_hash,recovery_version FROM super_admin_recovery WHERE singleton_id=1')->fetch();
    $assert(is_array($admin)&&password_verify($newPassword,$admin['password_hash'])&&
        (int)$admin['admin_session_version']===54&&$admin['remember_token_hash']===null&&
        (int)$admin['first_login_required']===0,
        'two independent guardians reset the Super Admin password and revoke all existing sessions');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM admin_mfa_credentials WHERE user_id='.$pdo->quote($adminId))->fetchColumn()===0&&
        (int)$pdo->query('SELECT COUNT(*) FROM admin_mfa_recovery_codes WHERE user_id='.$pdo->quote($adminId))->fetchColumn()===0,
        'break-glass recovery revokes the lost Super Admin MFA factor and recovery codes');
    $assert(is_array($recovery)&&strlen($newKey)===43&&password_verify($newKey,$recovery['offline_recovery_key_hash'])&&
        (int)$recovery['recovery_version']===$beforeRecoveryVersion+1,
        'break-glass recovery rotates the offline key and recovery version');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM super_admin_recovery_events WHERE event_key="break_glass_completed"')->fetchColumn()===1,
        'successful two-owner recovery is recorded in the append-only recovery ledger');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM super_admin_recovery_guardians WHERE last_used_at IS NOT NULL')->fetchColumn()===2,
        'both guardians have their successful use recorded');

    return $assertions;
}
