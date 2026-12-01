<?php
declare(strict_types=1);

use Talyvane\Application\Identity\EmailVerificationService;
use Talyvane\Application\Identity\SuperAdminRecoveryService;
use Talyvane\Infrastructure\Audit\AuditLogger;
use Talyvane\Infrastructure\Database\ConnectionFactory;
use Talyvane\Infrastructure\Mail\SmtpMailer;
use Talyvane\Installer\PrivateCliConfig;
use Talyvane\Security\RateLimiter;
use Talyvane\Security\SecretBox;

if (PHP_SAPI!=='cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/bootstrap.php';

function breakGlassStty(array $arguments): ?array
{
    if (!function_exists('proc_open')) return null;
    $process=proc_open(array_merge(['stty'],$arguments),[
        0=>STDIN,1=>['pipe','w'],2=>['pipe','w'],
    ],$pipes);
    if (!is_resource($process)) return null;
    $output=stream_get_contents($pipes[1]); fclose($pipes[1]);
    $error=stream_get_contents($pipes[2]); fclose($pipes[2]);
    $status=proc_close($process);
    if (!is_string($output)||!is_string($error)) return null;
    return ['status'=>$status,'output'=>trim($output)];
}

function breakGlassRestoreTerminal(string $state): void
{
    breakGlassStty([$state]);
}

function breakGlassHidden(string $label): string
{
    fwrite(STDOUT,$label);
    $state=breakGlassStty(['-g']);
    if (!is_array($state)||$state['status']!==0||$state['output']===''||
        preg_match('/^[0-9a-fA-F:;]+$/D',$state['output'])!==1) {
        throw new RuntimeException('A real interactive terminal is required for hidden credential input.');
    }
    $original=$state['output'];
    register_shutdown_function(static function() use ($original): void { breakGlassRestoreTerminal($original); });
    $disabled=breakGlassStty(['-echo']);
    if (!is_array($disabled)||$disabled['status']!==0) {
        throw new RuntimeException('Terminal input could not be protected from echo.');
    }
    try {
        $value=fgets(STDIN);
    } finally {
        $restored=breakGlassStty([$original]);
        fwrite(STDOUT,PHP_EOL);
        if (!is_array($restored)||$restored['status']!==0) {
            throw new RuntimeException('Terminal echo could not be restored safely.');
        }
    }
    if (!is_string($value)) throw new RuntimeException('Credential input could not be read.');
    return rtrim($value,"\r\n");
}

function breakGlassVisible(string $label): string
{
    fwrite(STDOUT,$label);
    $value=fgets(STDIN);
    if (!is_string($value)) throw new RuntimeException('Input could not be read.');
    return trim($value);
}

/** @param array{user_id:string,email:string,password:string,totp_code:string} $guardian */
function breakGlassVerifyGuardianEmail(EmailVerificationService $verification,array $guardian,int $startedAt): void
{
    $verification->issue($guardian['user_id'],$guardian['email'],'guardian_break_glass');
    $code=breakGlassHidden('Fresh verification code sent to '.$guardian['email'].' (hidden): ');
    if (time()-$startedAt>300 || !$verification->verify($guardian['user_id'],$guardian['email'],'guardian_break_glass',$code)) {
        throw new RuntimeException('A guardian email verification code was invalid or expired.');
    }
    if (!$verification->guardianEmailVerified($guardian['user_id'],$guardian['email'])) {
        throw new RuntimeException('A guardian email verification is no longer current.');
    }
}

try {
    $action=$argv[1]??'';
    if (!in_array($action,['configure','recover','clear'],true)) {
        throw new InvalidArgumentException('Choose exactly one action: configure, recover or clear.');
    }
    $homeValue=getenv('HOME')?:($_SERVER['HOME']??'');
    $home=is_string($homeValue)&&$homeValue!==''?realpath($homeValue):false;
    if ($home===false||!is_dir($home)) throw new RuntimeException('Private cPanel account home could not be resolved.');
    $configCandidate=getenv('TALYVANE_CONFIG');
    if (!is_string($configCandidate)||$configCandidate==='') {
        $matches=glob($home.DIRECTORY_SEPARATOR.'.talyvane'.DIRECTORY_SEPARATOR.'talyvane'.
            DIRECTORY_SEPARATOR.'*'.DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'app.php')?:[];
        if (count($matches)!==1) throw new RuntimeException('Set TALYVANE_CONFIG to the private app.php path for exactly one installation.');
        $configCandidate=$matches[0];
    }
    if (is_link($configCandidate)) throw new RuntimeException('Private application configuration must not be a symlink.');
    $configPath=realpath($configCandidate);
    $privatePrefix=$home.DIRECTORY_SEPARATOR.'.talyvane'.DIRECTORY_SEPARATOR.'talyvane'.DIRECTORY_SEPARATOR;
    if ($configPath===false||!str_starts_with($configPath,$privatePrefix)||
        basename($configPath)!=='app.php'||basename(dirname($configPath))!=='config'||
        !is_file($configPath)||!is_readable($configPath)||(fileperms($configPath)&0077)!==0) {
        throw new RuntimeException('Private application configuration is invalid or has unsafe permissions.');
    }
    $config=require $configPath;
    if (!is_array($config)||!is_array($config['paths']??null)||
        !is_string($config['paths']['document_root']??null)||
        realpath($config['paths']['config']??'')!==dirname($configPath)) {
        throw new RuntimeException('Private application configuration is incomplete.');
    }
    $config=PrivateCliConfig::load($configPath,$config['paths']['document_root']);
    $pdo=ConnectionFactory::mysql($config['database']);
    $mailer=new SmtpMailer($config['mail']);
    $audit=new AuditLogger($pdo);
    $appKey=$config['app_key'];
    $emailVerification=new EmailVerificationService(
        $pdo,$mailer,new RateLimiter($pdo,hash_hmac('sha256','talyvane-rate-limiter-v1',$appKey,true)),
        $audit,hash_hmac('sha256','talyvane-email-verification-v1',$appKey,true)
    );
    $service=new SuperAdminRecoveryService($pdo,$mailer,$audit,$emailVerification,new SecretBox($appKey));
    $context=$service->recoveryContactContext();

    fwrite(STDOUT,"Talyvane — two-owner Super Admin break-glass: ".$action."\n");
    fwrite(STDOUT,"This is a CLI-only emergency governance operation. All passwords, authenticator codes and emailed codes must be entered through a trusted interactive terminal.\n");

    if ($action==='configure') {
        if ($service->configuredBreakGlassGuardians()!==[]) throw new RuntimeException('Break-glass guardians are already configured; clear them before replacement.');
        $rootPassword=breakGlassHidden('Current Super Admin password (hidden): ');
        $rootTotp=breakGlassHidden('Current Super Admin authenticator code (hidden): ');
        $guardians=[];
        for($slot=1;$slot<=2;$slot++) {
            $email=strtolower(breakGlassVisible('Recovery guardian '.$slot.' email: '));
            $owner=$service->findEligibleOwnerByEmail($email);
            foreach($guardians as $existing) if ($existing['user_id']===$owner['user_id']) throw new RuntimeException('Two distinct Owner accounts are required.');
            $guardians[]=[
                'user_id'=>$owner['user_id'],'email'=>$owner['email'],
                'password'=>breakGlassHidden('Guardian '.$slot.' password (hidden): '),
                'totp_code'=>breakGlassHidden('Guardian '.$slot.' authenticator code (hidden): '),
            ];
        }
        $verificationStartedAt=time();
        foreach($guardians as $guardian) breakGlassVerifyGuardianEmail($emailVerification,$guardian,$verificationStartedAt);
        $reason=breakGlassVisible('Reason for break-glass configuration (20–500 characters): ');
        $service->configureBreakGlass($rootPassword,$rootTotp,$guardians,$reason,bin2hex(random_bytes(16)));
        fwrite(STDOUT,"Two-owner break-glass recovery is configured. All prior administrator sessions were invalidated.\n");
        exit(0);
    }

    if ($action==='recover') {
        $assignments=$service->configuredBreakGlassGuardians();
        if (count($assignments)!==2||$assignments[0]['slot']!==1||$assignments[1]['slot']!==2) {
            throw new RuntimeException('Exactly two configured break-glass Owners are required.');
        }
        $guardians=[];
        foreach($assignments as $assignment) {
            fwrite(STDOUT,'Guardian '.$assignment['slot'].' account: '.$assignment['email'].PHP_EOL);
            $guardians[]=[
                'user_id'=>$assignment['user_id'],'email'=>$assignment['email'],
                'password'=>breakGlassHidden('Guardian '.$assignment['slot'].' password (hidden): '),
                'totp_code'=>breakGlassHidden('Guardian '.$assignment['slot'].' authenticator code (hidden): '),
            ];
        }
        $verificationStartedAt=time();
        foreach($guardians as $guardian) breakGlassVerifyGuardianEmail($emailVerification,$guardian,$verificationStartedAt);
        $newPassword=breakGlassHidden('New Super Admin password (hidden, 14+ chars with mixed case, digit and symbol): ');
        $confirmation=breakGlassHidden('Confirm new Super Admin password (hidden): ');
        if (!hash_equals($newPassword,$confirmation)) throw new RuntimeException('New Super Admin password confirmation does not match.');
        $reason=breakGlassVisible('Reason for break-glass recovery (20–500 characters): ');
        $newKey=$service->recoverWithBreakGlass($guardians,$newPassword,$reason,bin2hex(random_bytes(16)));
        fwrite(STDOUT,"\nTwo-owner break-glass recovery completed. Store this replacement offline key once:\n\n".$newKey."\n");
        fwrite(STDOUT,"The previous Super Admin password, MFA and offline recovery key are invalid. Sign in and enrol MFA again.\n");
        exit(0);
    }

    if ($service->configuredBreakGlassGuardians()===[]) throw new RuntimeException('No break-glass guardian assignment is configured.');
    $rootPassword=breakGlassHidden('Current Super Admin password (hidden): ');
    $rootTotp=breakGlassHidden('Current Super Admin authenticator code (hidden): ');
    $reason=breakGlassVisible('Reason for clearing break-glass guardians (20–500 characters): ');
    $service->clearBreakGlass($rootPassword,$rootTotp,$reason,bin2hex(random_bytes(16)));
    fwrite(STDOUT,"Break-glass guardian assignments cleared. Recovery is unavailable until two new Owners are configured.\n");
    exit(0);
} catch (Throwable) {
    fwrite(STDERR,"\nBreak-glass operation was not completed. No recovery key was printed. Verify the private config, guardian eligibility, fresh email codes, authenticator codes and SMTP service, then retry or contact the approved platform operator.\n");
    exit(1);
}
