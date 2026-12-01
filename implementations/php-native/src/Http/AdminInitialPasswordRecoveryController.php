<?php
declare(strict_types=1);

namespace Talyvane\Http;

use Talyvane\Application\Identity\InitialSuperAdminPasswordRecoveryService;
use Talyvane\Security\Csrf;
use Talyvane\Security\SessionManager;

/** Public-facing, non-enumerating recovery for the designated Super Admin before first MFA enrolment. */
final class AdminInitialPasswordRecoveryController
{
    public function __construct(
        private ?InitialSuperAdminPasswordRecoveryService $recovery,
        private ViewRenderer $views,
        private string $brandName
    ) {}

    public function create(Request $request): Response
    {
        SessionManager::start();
        return $this->page('initial_recovery');
    }

    public function send(Request $request): Response
    {
        SessionManager::start();
        if (!Csrf::verify($this->field($request,'_csrf'))) {
            return $this->page('initial_recovery',['error'=>'Your session expired. Refresh this page and try again.'],419);
        }
        $primaryEmail=strtolower(trim($this->field($request,'email')));
        $recoveryEmail=strtolower(trim($this->field($request,'recovery_email')));
        if (!filter_var($primaryEmail,FILTER_VALIDATE_EMAIL)||!filter_var($recoveryEmail,FILTER_VALIDATE_EMAIL)||
            strlen($primaryEmail)>254||strlen($recoveryEmail)>254||hash_equals($primaryEmail,$recoveryEmail)) {
            return $this->page('initial_recovery',['error'=>'Enter two different valid email addresses.'],422);
        }

        try {
            $userId=$this->recovery?->begin($primaryEmail,$recoveryEmail,$request->ipAddress);
        } catch (\\Throwable) {
            $userId=null;
        }
        $_SESSION['_admin_initial_password_recovery']=[
            'user_id'=>$userId,
            'email'=>$primaryEmail,
            'recovery_email'=>$recoveryEmail,
            'started_at'=>time(),
            'attempts'=>0,
        ];
        SessionManager::rotateAfterAuthentication();
        return Response::redirect('/admin/first-login/recover/verify');
    }

    public function verifyForm(Request $request): Response
    {
        SessionManager::start();
        if (!$this->validPending()) {
            unset($_SESSION['_admin_initial_password_recovery']);
            return Response::redirect('/admin/first-login/recover');
        }
        return $this->page('initial_recovery_verify',[
            'status'=>'If both addresses match the designated Super Admin record, verification codes have been sent to both.',
        ]);
    }

    public function complete(Request $request): Response
    {
        SessionManager::start();
        if (!Csrf::verify($this->field($request,'_csrf'))) {
            return $this->page('initial_recovery_verify',['error'=>'Your session expired. Refresh this page and try again.'],419);
        }
        if (!$this->validPending()) {
            unset($_SESSION['_admin_initial_password_recovery']);
            return Response::redirect('/admin/first-login/recover');
        }
        $pending=$_SESSION['_admin_initial_password_recovery'];
        $primaryCode=$this->field($request,'primary_code');
        $recoveryCode=$this->field($request,'recovery_code');
        $password=$this->field($request,'password');
        $confirmation=$this->field($request,'confirm_password');
        if (!hash_equals($password,$confirmation)) {
            return $this->page('initial_recovery_verify',['error'=>'The new password entries do not match.'],422);
        }
        if (!$this->strongPassword($password)) {
            return $this->page('initial_recovery_verify',[
                'error'=>'Use at least 14 characters with lowercase, uppercase, number and symbol characters.',
            ],422);
        }

        try {
            $completed=is_string($pending['user_id']) && $this->recovery!==null &&
                $this->recovery->complete(
                    $pending['user_id'],$pending['email'],$pending['recovery_email'],
                    $primaryCode,$recoveryCode,$password,$request->requestId
                );
        } catch (\Throwable) {
            $completed=false;
        }
        if (!$completed) {
            $pending['attempts']=(int)$pending['attempts']+1;
            if ($pending['attempts']>=5) {
                unset($_SESSION['_admin_initial_password_recovery']);
                SessionManager::rotateAfterAuthentication();
                return Response::redirect('/admin/first-login/recover');
            }
            $_SESSION['_admin_initial_password_recovery']=$pending;
            return $this->page('initial_recovery_verify',[
                'error'=>'The recovery verification could not be completed. Check both codes, or start again if either code has expired.',
            ],422);
        }

        unset($_SESSION['_admin_initial_password_recovery']);
        SessionManager::rotateAfterAuthentication();
        return Response::redirect('/admin/login?recovered=1');
    }

    private function validPending(): bool
    {
        $pending=$_SESSION['_admin_initial_password_recovery']??null;
        return is_array($pending)&&isset($pending['email'],$pending['recovery_email'],$pending['started_at'],$pending['attempts'])&&
            is_string($pending['email'])&&is_string($pending['recovery_email'])&&
            (is_string($pending['user_id'])||$pending['user_id']===null)&&
            is_int($pending['started_at'])&&is_int($pending['attempts'])&&
            time()-(int)$pending['started_at']<=300&&(int)$pending['attempts']<5;
    }

    private function strongPassword(string $password): bool
    {
        return strlen($password)>=14&&strlen($password)<=200&&
            preg_match('/[a-z]/',$password)===1&&preg_match('/[A-Z]/',$password)===1&&
            preg_match('/[0-9]/',$password)===1&&preg_match('/[^A-Za-z0-9]/',$password)===1;
    }

    private function field(Request $request,string $name): string
    {
        $value=$request->body[$name]??'';
        return is_string($value)?$value:(is_int($value)||is_float($value)?(string)$value:'');
    }

    /** @param array<string,mixed> $data */
    private function page(string $screen,array $data=[],int $status=200): Response
    {
        $payload=$data+[
            'screen'=>$screen,'brandName'=>$this->brandName,'csrf'=>Csrf::issue(),
            'error'=>'','status'=>'','email'=>'','secret'=>'','recoveryCodes'=>[],'roles'=>[],
        ];
        return new Response($this->views->render('auth/screen',$payload),$status,[
            'content-type'=>'text/html; charset=utf-8',
            'cache-control'=>'no-store, no-cache, must-revalidate, private',
            'pragma'=>'no-cache','expires'=>'0','x-content-type-options'=>'nosniff','x-frame-options'=>'DENY',
            'referrer-policy'=>'strict-origin-when-cross-origin','permissions-policy'=>'camera=(), microphone=(), geolocation=()',
            'content-security-policy'=>"default-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'; style-src 'self' 'unsafe-inline'",
        ]);
    }
}
