<?php
declare(strict_types=1);

use Talyvane\Application\Content\ContentManagementService;
use Talyvane\Infrastructure\Audit\AuditLogger;
use Talyvane\Security\Principal;

function runLegalPolicyApprovalIntegration(PDO $pdo): int
{
    $assertions=0;
    $assert=static function(bool $ok,string $message) use (&$assertions):void {
        $assertions++;
        if (!$ok) throw new RuntimeException('Legal policy approval integration failed: '.$message);
    };
    $authorId=(string)$pdo->query('SELECT id FROM users WHERE email="native-admin@example.test"')->fetchColumn();
    $reviewerId=(string)$pdo->query('SELECT id FROM users WHERE email="native-client@example.test"')->fetchColumn();
    if ($authorId===''||$reviewerId==='') throw new RuntimeException('Legal policy integration fixtures are missing.');
    $author=new Principal($authorId,['super_admin'],true);
    // The test principal models a distinct, authenticated Owner reviewer. Production role resolution is database-backed.
    $reviewer=new Principal($reviewerId,['owner'],true);
    $service=new ContentManagementService($pdo,new AuditLogger($pdo));
    $pageId=$service->savePage($author,null,'terms','Terms of Service','en',
        'Draft legal terms for independent review.','Terms of Service','Terms and conditions.',
        'Create legal terms draft',bin2hex(random_bytes(16)));
    try {
        $service->publishPage($author,$pageId,'Attempt publication without legal approval',bin2hex(random_bytes(16)));
        $assert(false,'legal pages cannot be published without an exact-version approval');
    } catch (DomainException) {
        $assert(true,'legal pages cannot be published without an exact-version approval');
    }
    try {
        $service->savePage($author,$pageId,'ordinary-page','Terms of Service','en',
            'Rename a legal page to avoid review.','Terms of Service',null,
            'Attempt to bypass legal review',bin2hex(random_bytes(16)));
        $assert(false,'reserved legal page slugs cannot be renamed to bypass review');
    } catch (DomainException) {
        $assert(true,'reserved legal page slugs cannot be renamed to bypass review');
    }
    $ordinaryId=$service->savePage($author,null,'ordinary-page','Ordinary Page','en',
        'Ordinary informational content.','Ordinary Page',null,'Create ordinary page',bin2hex(random_bytes(16)));
    try {
        $service->savePage($author,$ordinaryId,'terms','Terms of Service','en',
            'Convert an ordinary page to legal policy.','Terms of Service',null,
            'Attempt to convert an ordinary page',bin2hex(random_bytes(16)));
        $assert(false,'ordinary pages cannot be converted into reserved legal policy pages after creation');
    } catch (DomainException) {
        $assert(true,'ordinary pages cannot be converted into reserved legal policy pages after creation');
    }
    try {
        $service->approveLegalPolicyVersion($author,$pageId,1,'terms_of_service','LEGAL-REVIEW-REF-001',
            'The author cannot approve their own legal policy version',bin2hex(random_bytes(16)));
        $assert(false,'legal policy author cannot approve the same version');
    } catch (DomainException) {
        $assert(true,'legal policy author cannot approve the same version');
    }
    try {
        $mixedReviewer=new Principal($reviewerId,['owner','client'],true);
        $service->approveLegalPolicyVersion($mixedReviewer,$pageId,1,'terms_of_service','LEGAL-REVIEW-REF-001',
            'A mixed-role account cannot approve legal policy versions',bin2hex(random_bytes(16)));
        $assert(false,'legal policy review rejects mixed-role principals');
    } catch (DomainException) {
        $assert(true,'legal policy review rejects mixed-role principals');
    }
    try {
        $service->approveLegalPolicyVersion($reviewer,$pageId,2,'terms_of_service','LEGAL-REVIEW-REF-001',
            'Approval must reference the exact current policy version',bin2hex(random_bytes(16)));
        $assert(false,'approval cannot target a version that does not exist');
    } catch (DomainException) {
        $assert(true,'approval cannot target a version that does not exist');
    }
    $service->approveLegalPolicyVersion($reviewer,$pageId,1,'terms_of_service','LEGAL-REVIEW-REF-001',
        'External counsel reviewed this exact terms version',bin2hex(random_bytes(16)));
    $service->publishPage($author,$pageId,'Publish legal terms after independent review',bin2hex(random_bytes(16)));
    $public=$service->publicPage('terms','en');
    $assert(is_array($public)&&$public['version']===1,
        'approved legal policy version is publishable and exposed as an immutable public snapshot');
    $service->savePage($author,$pageId,'terms','Terms of Service','en',
        'Revised draft legal terms for independent review.','Terms of Service','Revised terms and conditions.',
        'Revise legal terms',bin2hex(random_bytes(16)));
    try {
        $service->publishPage($author,$pageId,'Attempt to publish unreviewed revised terms',bin2hex(random_bytes(16)));
        $assert(false,'previous approval cannot authorize a later draft version');
    } catch (DomainException) {
        $assert(true,'previous approval cannot authorize a later draft version');
    }
    $service->approveLegalPolicyVersion($reviewer,$pageId,2,'terms_of_service','LEGAL-REVIEW-REF-002',
        'External counsel reviewed the revised terms version',bin2hex(random_bytes(16)));
    $service->publishPage($author,$pageId,'Publish independently reviewed revised terms',bin2hex(random_bytes(16)));
    $updated=$service->publicPage('terms','en');
    $assert(is_array($updated)&&$updated['version']===2&&str_contains($updated['content'],'Revised draft'),
        'each legal publication requires and records independent approval of the exact immutable version');
    try {
        $service->approveLegalPolicyVersion($reviewer,$pageId,2,'privacy_notice','LEGAL-REVIEW-REF-003',
            'Wrong policy type must not be attached to terms content',bin2hex(random_bytes(16)));
        $assert(false,'policy type must match the reserved legal page slug');
    } catch (DomainException) {
        $assert(true,'policy type must match the reserved legal page slug');
    }
    $approvalId=(string)$pdo->query(
        'SELECT id FROM site_legal_policy_approvals WHERE page_id='.$pdo->quote($pageId).' AND page_version=2'
    )->fetchColumn();
    try {
        $pdo->prepare('UPDATE site_legal_policy_approvals SET review_reason="tampered" WHERE id=:id')->execute(['id'=>$approvalId]);
        $assert(false,'legal approval evidence cannot be updated');
    } catch (PDOException) {
        $assert(true,'legal approval evidence cannot be updated');
    }
    try {
        $pdo->prepare('DELETE FROM site_legal_policy_approvals WHERE id=:id')->execute(['id'=>$approvalId]);
        $assert(false,'legal approval evidence cannot be deleted');
    } catch (PDOException) {
        $assert(true,'legal approval evidence cannot be deleted');
    }
    $assert((int)$pdo->query(
        'SELECT COUNT(*) FROM site_legal_policy_approvals WHERE page_id='.$pdo->quote($pageId)
    )->fetchColumn()===2,'both approved legal versions remain in the append-only review ledger');
    return $assertions;
}
