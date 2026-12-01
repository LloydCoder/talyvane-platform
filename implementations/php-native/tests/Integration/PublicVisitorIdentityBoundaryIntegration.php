<?php
declare(strict_types=1);

use Talyvane\Application\CRM\EnquiryService;
use Talyvane\Application\Identity\AuthenticationService;
use Talyvane\Application\Identity\EmailVerificationService;
use Talyvane\Application\Identity\MfaService;
use Talyvane\Application\Identity\UserRegistrationService;
use Talyvane\Application\ModelAgency\ModelAgencyApplicationService;
use Talyvane\Infrastructure\Audit\AuditLogger;
use Talyvane\Infrastructure\Mail\Mailer;
use Talyvane\Infrastructure\Security\RateLimiter;
use Talyvane\Security\SecretBox;

final class PublicVisitorIdentityTestMailer implements Mailer
{
    public array $messages=[];
    public function send(string $recipient,string $subject,string $textBody):void
    {
        $this->messages[]=['recipient'=>$recipient,'subject'=>$subject,'body'=>$textBody];
    }
}

function runPublicVisitorIdentityBoundaryIntegration(PDO $pdo): int
{
    $assertions=0;
    $assert=static function(bool $ok,string $message) use (&$assertions):void {
        $assertions++;
        if (!$ok) throw new RuntimeException('Public visitor identity boundary integration failed: '.$message);
    };
    $adminId=(string)$pdo->query('SELECT id FROM users WHERE email="native-admin@example.test" LIMIT 1')->fetchColumn();
    if ($adminId==='') throw new RuntimeException('Identity boundary admin fixture is missing.');
    $beforeUsers=(int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $beforeEnquiries=(int)$pdo->query('SELECT COUNT(*) FROM enquiries')->fetchColumn();
    $beforeApplications=(int)$pdo->query('SELECT COUNT(*) FROM model_talent_applications')->fetchColumn();
    $appKey=str_repeat('I',32);
    $audit=new AuditLogger($pdo);
    $limiter=new RateLimiter($pdo,hash_hmac('sha256','public-visitor-boundary-rate-limit',$appKey,true));
    $mailer=new PublicVisitorIdentityTestMailer();
    $emailVerification=new EmailVerificationService(
        $pdo,$mailer,$limiter,$audit,hash_hmac('sha256','public-visitor-boundary-email-verification',$appKey,true)
    );
    $mfa=new MfaService($pdo,new SecretBox($appKey),$audit);
    $authentication=new AuthenticationService($pdo,$limiter,$mfa);

    $unknownLogin=$authentication->verifyPassword('not-registered@example.test','Some-Valid-Password-934!','portal','203.0.113.21');
    $assert(($unknownLogin['status']??'')==='invalid_credentials',
        'a visitor login attempt for an unknown email is rejected without account creation');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===$beforeUsers,
        'authentication never auto-provisions an account for an unknown email');

    $enquiries=new EnquiryService($pdo,$limiter,$audit,new SecretBox($appKey));
    $reference=$enquiries->submit([
        'name'=>'Public Visitor','email'=>'visitor-no-account@example.test','subject'=>'Service enquiry',
        'message'=>'Please provide more information about your published services.',
        'privacy_acknowledged'=>true,'country_code'=>'US','city'=>'New York',
    ],'203.0.113.22',bin2hex(random_bytes(16)),'https://example.test/contact','privacy-v1');
    $assert(is_string($reference)&&str_starts_with($reference,'TV-'),
        'public contact submission creates only a CRM enquiry reference');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===$beforeUsers&&
        (int)$pdo->query('SELECT COUNT(*) FROM enquiries')->fetchColumn()===$beforeEnquiries+1,
        'public contact submission creates an enquiry but never a login identity');

    $pdo->prepare(
        'INSERT INTO deployment_settings (setting_key,setting_json,version,updated_by,updated_at)
         VALUES ("model_agency.intake",:json,1,:actor,UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE setting_json=VALUES(setting_json),version=version+1,updated_by=VALUES(updated_by),updated_at=UTC_TIMESTAMP()'
    )->execute([
        'json'=>json_encode(['enabled'=>true,'privacy_notice_version'=>'model-privacy-v1','retention_days'=>365],JSON_THROW_ON_ERROR),
        'actor'=>$adminId,
    ]);
    $applications=new ModelAgencyApplicationService($pdo,$audit);
    $applicationId=$applications->submit(
        'Public Applicant','applicant-no-account@example.test',null,'US','New York',null,
        'Interested in applying to the model agency.',true,true,'model-privacy-v1',bin2hex(random_bytes(16))
    );
    $applicationLookup=$pdo->prepare('SELECT application_reference FROM model_talent_applications WHERE id=:id');
    $applicationLookup->execute(['id'=>$applicationId]);
    $applicationReference=$applicationLookup->fetchColumn();
    $assert(is_string($applicationReference)&&str_starts_with($applicationReference,'MOD-'),
        'model agency application receives a non-sequential application reference');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===$beforeUsers&&
        (int)$pdo->query('SELECT COUNT(*) FROM model_talent_applications')->fetchColumn()===$beforeApplications+1,
        'public model application creates an application record but never a portal/admin user');

    $registration=new UserRegistrationService($pdo,$emailVerification,$limiter,$audit);
    $registrationEmail='explicit-client-'.bin2hex(random_bytes(6)).'@example.test';
    $newUserId=$registration->register(
        $registrationEmail,'Explicit-Client-Password-934!','client','203.0.113.23',bin2hex(random_bytes(16))
    );
    $newUser=$pdo->prepare('SELECT status,email_verified_at FROM users WHERE id=:id');
    $newUser->execute(['id'=>$newUserId]);
    $newUserRow=$newUser->fetch();
    $role=$pdo->prepare('SELECT role_key FROM user_roles WHERE user_id=:id');
    $role->execute(['id'=>$newUserId]);
    $assert(is_array($newUserRow)&&$newUserRow['status']==='pending'&&$newUserRow['email_verified_at']===null,
        'explicit registration persists a separate pending account identity');
    $assert($role->fetchColumn()==='client'&&count($mailer->messages)===1&&
        $mailer->messages[0]['recipient']===$registrationEmail,
        'explicit public registration creates only the requested client role and starts primary-email verification');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===$beforeUsers+1,
        'only the explicit registration operation increases the user count');

    $afterExplicit=(int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    foreach(['super_admin','owner','admin','finance','verifier','safeguarding'] as $privilegedRole) {
        try {
            $registration->register(
                'privileged-'.$privilegedRole.'@example.test','Explicit-Invalid-Role-Password-934!',
                $privilegedRole,'203.0.113.24',bin2hex(random_bytes(16))
            );
            $assert(false,'public registration cannot request privileged role '.$privilegedRole);
        } catch (InvalidArgumentException) {
            $assert(true,'public registration rejects privileged role '.$privilegedRole);
        }
    }
    $assert((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===$afterExplicit,
        'rejected privileged-role registration attempts create no accounts');

    return $assertions;
}
