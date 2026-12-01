<?php
declare(strict_types=1);

namespace Talyvane\Application\ModelAgency;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;
use Talyvane\Infrastructure\Audit\AuditLogger;
use Talyvane\Infrastructure\Storage\PrivateMediaStorage;
use Talyvane\Security\Authorization;
use Talyvane\Security\Principal;
use Talyvane\Security\SecretBox;

/** Purpose-, territory-, channel- and term-bound image usage licences. */
final class ModelImageLicenceService
{
    private readonly Closure $usageRightsEnabled;
    private const PURPOSES=['editorial','commercial_campaign','e_commerce','social_media','advertising','casting_distribution','private_portfolio','other'];
    private const CHANNELS=['website','print','social_media','email','e_commerce','casting_platform','out_of_home','broadcast'];

    /** @param callable():bool $usageRightsEnabled */
    public function __construct(private PDO $pdo,private AuditLogger $audit,private SecretBox $cipher,private PrivateMediaStorage $storage,callable $usageRightsEnabled)
    {
        $this->usageRightsEnabled=Closure::fromCallable($usageRightsEnabled);
    }

    /** @return array{assets:list<array<string,mixed>>,agreements:list<array<string,mixed>>,licences:list<array<string,mixed>>} */
    public function dashboard(Principal $actor,int $limit=100): array
    {
        $this->authorize($actor);
        $limit=max(1,min(100,$limit));
        $assetsQuery=$this->pdo->prepare(
            'SELECT a.id,a.application_id,m.application_reference,m.country_code,a.status,a.mime_type,a.width,a.height,a.created_at
             FROM model_portfolio_assets a JOIN model_talent_applications m ON m.id=a.application_id
             JOIN consent_grants g ON g.id=a.consent_grant_id AND g.granted=1 AND g.withdrawn_at IS NULL
             WHERE a.status="approved" AND a.consent_withdrawn_at IS NULL AND a.private_storage_key IS NOT NULL
             ORDER BY a.created_at DESC LIMIT :limit'
        );
        $assetsQuery->bindValue(':limit',$limit,PDO::PARAM_INT);$assetsQuery->execute();
        $agreementsQuery=$this->pdo->prepare(
            'SELECT id,agreement_reference,application_id,effective_from,effective_until
             FROM model_representation_agreements WHERE status="executed" AND effective_until>UTC_TIMESTAMP()
             ORDER BY created_at DESC LIMIT :limit'
        );
        $agreementsQuery->bindValue(':limit',$limit,PDO::PARAM_INT);$agreementsQuery->execute();
        $licencesQuery=$this->pdo->prepare(
            'SELECT id,licence_reference,renewed_from_licence_id,application_id,portfolio_asset_id,status,purpose,territory_code,
                    channels,starts_on,ends_on,exclusivity,compensation_amount,currency_code,
                    licence_policy_version,activated_at,revoked_at,expired_at,created_at
             FROM model_image_licences ORDER BY created_at DESC LIMIT :limit'
        );
        $licencesQuery->bindValue(':limit',$limit,PDO::PARAM_INT);$licencesQuery->execute();
        return [
            'assets'=>$assetsQuery->fetchAll(PDO::FETCH_ASSOC),
            'agreements'=>$agreementsQuery->fetchAll(PDO::FETCH_ASSOC),
            'licences'=>$licencesQuery->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    /** @param array<string,mixed> $terms */
    public function createDraft(Principal $actor,string $assetId,string $agreementId,array $terms,string $requestId): string
    {
        $this->authorize($actor);$this->assertFeature();$this->assertRequestId($requestId);$this->validateTerms($terms);
        $this->pdo->beginTransaction();
        try {
            $asset=$this->lockRow('model_portfolio_assets',$assetId);
            $application=$this->lockRow('model_talent_applications',(string)$asset['application_id']);
            $agreement=$this->lockRow('model_representation_agreements',$agreementId);
            $policy=$this->approvedPolicy();
            $this->assertEligible($application,$asset,$agreement,$terms,$policy['policy_version']);
            $this->assertNoConflict($assetId,$terms);
            $id=self::uuid();$reference='MTL-'.gmdate('Y').'-'.strtoupper(bin2hex(random_bytes(6)));
            $grantId=self::uuid();
            $this->pdo->prepare(
                'INSERT INTO consent_grants (id,subject_type,subject_id,purpose,audience,policy_version,granted,granted_at,created_at)
                 VALUES (:id,"model_image_licence",:subject,"image_usage","agency_distribution",:policy,0,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
            )->execute(['id'=>$grantId,'subject'=>$id,'policy'=>$policy['policy_version']]);
            $start=$terms['starts_on'].' 00:00:00';$end=$terms['ends_on'].' 23:59:59';
            $this->pdo->prepare(
                'INSERT INTO model_image_licences
                 (id,licence_reference,portfolio_asset_id,agreement_id,purpose,territory_code,distribution_channel,
                  consent_grant_id,external_execution_reference,status,valid_from,valid_until,created_by,created_at,
                  application_id,licensee_name,licensee_reference,channels,purpose_details,starts_on,ends_on,exclusivity,
                  compensation_amount,currency_code,licence_policy_version,updated_at)
                 VALUES (:id,:reference,:asset,:agreement,:purpose,:territory,:channel,:grant,NULL,"draft",
                  :valid_from,:valid_until,:actor,UTC_TIMESTAMP(),:application,:licensee,:licensee_reference,:channels,
                  :details,:starts_on,:ends_on,:exclusive,:amount,:currency,:policy,UTC_TIMESTAMP())'
            )->execute([
                'id'=>$id,'reference'=>$reference,'asset'=>$assetId,'agreement'=>$agreementId,'purpose'=>$terms['purpose'],
                'territory'=>$terms['country_code'],'channel'=>$terms['channels'][0],'grant'=>$grantId,
                'valid_from'=>$start,'valid_until'=>$end,'actor'=>$actor->id,'application'=>$application['id'],
                'licensee'=>$this->encrypt($id,'licensee_name',trim($terms['licensee_name'])),
                'licensee_reference'=>isset($terms['licensee_reference'])?$this->encrypt($id,'licensee_reference',trim((string)$terms['licensee_reference'])):null,
                'channels'=>json_encode(array_values($terms['channels']),JSON_THROW_ON_ERROR),
                'details'=>$this->encrypt($id,'purpose_details',trim($terms['purpose_details'])),
                'starts_on'=>$terms['starts_on'],'ends_on'=>$terms['ends_on'],'exclusive'=>$terms['exclusivity']?1:0,
                'amount'=>$terms['compensation_amount']??null,'currency'=>$terms['currency_code']??null,'policy'=>$policy['policy_version'],
            ]);
            $this->event((string)$application['id'],$actor->id,'application.image_licence_drafted','Private purpose-specific image licence draft created; no distribution is authorized.',$policy['policy_version']);
            $this->audit->record($actor->id,'model_licence.created','model_image_licence',$id,
                'Created a private draft image usage licence',null,
                ['application_id'=>$application['id'],'portfolio_asset_id'=>$assetId,'purpose'=>$terms['purpose'],
                 'territory'=>$terms['country_code'],'channels'=>$terms['channels'],'starts_on'=>$terms['starts_on'],
                 'ends_on'=>$terms['ends_on'],'policy_version'=>$policy['policy_version']],
                $requestId,'model-image-licence-v1');
            $this->pdo->commit();return $id;
        } catch(Throwable $error) {
            if($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /**
     * Create a new renewal draft from a prior licence. The old licence and consent remain untouched;
     * the new record requires a fresh external execution reference and fresh model consent.
     */
    public function createRenewalDraft(
        Principal $actor,string $priorLicenceId,string $startsOn,string $endsOn,string $reason,string $requestId
    ): string {
        $this->authorize($actor);
        $this->assertFeature();
        $this->assertRequestId($requestId);
        $reason=trim($reason);
        if (strlen($reason)<20 || strlen($reason)>500 || preg_match('/[\x00-\x1F\x7F]/',$reason)===1) {
            throw new \InvalidArgumentException('A renewal reason between 20 and 500 characters is required.');
        }
        $fingerprint=hash('sha256',$requestId);
        $this->pdo->beginTransaction();
        try {
            $prior=$this->lockRow('model_image_licences',$priorLicenceId);
            $existing=$this->pdo->prepare(
                'SELECT id,renewed_from_licence_id,starts_on,ends_on,renewal_reason_ciphertext
                 FROM model_image_licences WHERE renewal_request_fingerprint=:fingerprint LIMIT 1 FOR UPDATE'
            );
            $existing->execute(['fingerprint'=>$fingerprint]);
            $existingRow=$existing->fetch(PDO::FETCH_ASSOC);
            if (is_array($existingRow)) {
                $existingReason=$this->decrypt((string)$existingRow['id'],'renewal_reason',(string)$existingRow['renewal_reason_ciphertext']);
                if ($existingRow['renewed_from_licence_id']!==$priorLicenceId ||
                    $existingRow['starts_on']!==$startsOn || $existingRow['ends_on']!==$endsOn ||
                    !hash_equals($existingReason,$reason)) {
                    throw new \DomainException('A renewal request reference cannot be reused for different terms.');
                }
                $this->pdo->commit();
                return (string)$existingRow['id'];
            }
            if ($prior['applicant_consent_decision']==='withdrawn') {
                throw new \DomainException('A model-withdrawn image usage cannot be re-offered through an agency renewal. A new request must be initiated by the model.');
            }
            if (!in_array($prior['status'],['active','expired','revoked'],true)) {
                throw new \DomainException('Only an active, expired or revoked image licence can be renewed.');
            }
            if (!is_string($prior['ends_on']) || $startsOn<=$prior['ends_on']) {
                throw new \InvalidArgumentException('A renewal must start after the prior licence end date.');
            }

            $terms=$this->termsFromLicence($prior);
            $terms['starts_on']=$startsOn;
            $terms['ends_on']=$endsOn;
            $this->validateTerms($terms);
            $asset=$this->lockRow('model_portfolio_assets',(string)$prior['portfolio_asset_id']);
            $application=$this->lockRow('model_talent_applications',(string)$prior['application_id']);
            $agreement=$this->lockRow('model_representation_agreements',(string)$prior['agreement_id']);
            $policy=$this->approvedPolicy();
            $this->assertEligible($application,$asset,$agreement,$terms,$policy['policy_version']);
            $this->assertNoConflict((string)$asset['id'],$terms);

            $id=self::uuid();
            $reference='MTL-'.gmdate('Y').'-'.strtoupper(bin2hex(random_bytes(6)));
            $grantId=self::uuid();
            $this->pdo->prepare(
                'INSERT INTO consent_grants (id,subject_type,subject_id,purpose,audience,policy_version,granted,granted_at,created_at)
                 VALUES (:id,"model_image_licence",:subject,"image_usage","agency_distribution",:policy,0,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
            )->execute(['id'=>$grantId,'subject'=>$id,'policy'=>$policy['policy_version']]);
            $start=$startsOn.' 00:00:00';
            $end=$endsOn.' 23:59:59';
            $this->pdo->prepare(
                'INSERT INTO model_image_licences
                 (id,licence_reference,renewed_from_licence_id,renewal_request_fingerprint,renewal_reason_ciphertext,
                  portfolio_asset_id,agreement_id,purpose,territory_code,distribution_channel,consent_grant_id,
                  external_execution_reference,status,valid_from,valid_until,created_by,created_at,application_id,
                  licensee_name,licensee_reference,channels,purpose_details,starts_on,ends_on,exclusivity,
                  compensation_amount,currency_code,licence_policy_version,updated_at)
                 VALUES (:id,:reference,:prior,:fingerprint,:renewal_reason,:asset,:agreement,:purpose,:territory,:channel,
                  :grant,NULL,"draft",:valid_from,:valid_until,:actor,UTC_TIMESTAMP(),:application,:licensee,
                  :licensee_reference,:channels,:details,:starts_on,:ends_on,:exclusive,:amount,:currency,:policy,UTC_TIMESTAMP())'
            )->execute([
                'id'=>$id,'reference'=>$reference,'prior'=>$priorLicenceId,'fingerprint'=>$fingerprint,
                'renewal_reason'=>$this->encrypt($id,'renewal_reason',$reason),
                'asset'=>$asset['id'],'agreement'=>$agreement['id'],'purpose'=>$terms['purpose'],
                'territory'=>$terms['country_code'],'channel'=>$terms['channels'][0],'grant'=>$grantId,
                'valid_from'=>$start,'valid_until'=>$end,'actor'=>$actor->id,'application'=>$application['id'],
                'licensee'=>$this->encrypt($id,'licensee_name',$terms['licensee_name']),
                'licensee_reference'=>isset($terms['licensee_reference'])&&$terms['licensee_reference']!==null
                    ?$this->encrypt($id,'licensee_reference',(string)$terms['licensee_reference']):null,
                'channels'=>json_encode(array_values($terms['channels']),JSON_THROW_ON_ERROR),
                'details'=>$this->encrypt($id,'purpose_details',$terms['purpose_details']),
                'starts_on'=>$startsOn,'ends_on'=>$endsOn,'exclusive'=>$terms['exclusivity']?1:0,
                'amount'=>$terms['compensation_amount'],'currency'=>$terms['currency_code'],'policy'=>$policy['policy_version'],
            ]);
            $this->event((string)$application['id'],$actor->id,'application.image_licence_renewal_drafted',
                'A new private image licence renewal draft was created. The prior licence and its consent remain unchanged.',$policy['policy_version']);
            $this->audit->record($actor->id,'model_licence.renewal_drafted','model_image_licence',$id,
                'Created a new purpose-specific image licence renewal draft',
                ['prior_licence_id'=>$priorLicenceId,'prior_status'=>$prior['status']],
                ['renewed_from_licence_id'=>$priorLicenceId,'status'=>'draft','starts_on'=>$startsOn,'ends_on'=>$endsOn,
                 'policy_version'=>$policy['policy_version'],'fresh_model_consent_required'=>true],
                $requestId,'model-image-licence-renewal-v1');
            $this->pdo->commit();
            return $id;
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Model-facing, redacted terms for licences that have been formally offered. */
    public function applicantPortalLicences(string $applicationId): array
    {
        if(!preg_match('/^[0-9a-f-]{36}$/iD',$applicationId)) throw new \InvalidArgumentException('Model application identifier is invalid.');
        $q=$this->pdo->prepare(
            'SELECT id,licence_reference,application_id,status,purpose,territory_code,channels,starts_on,ends_on,
                    exclusivity,compensation_amount,currency_code,licensee_name,purpose_details,licence_policy_version,
                    consent_offered_at,applicant_consent_decision,applicant_consent_at,applicant_consent_terms_hash,
                    applicant_consent_protocol_version
             FROM model_image_licences WHERE application_id=:application AND status<>"draft"
             ORDER BY created_at DESC LIMIT 100'
        );
        $q->execute(['application'=>$applicationId]);
        $result=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $visible=$this->applicantVisibleTerms($row);
            $row['channels']=$visible['channels'];
            $row['licensee_name']=$visible['licensee_name'];
            $row['purpose_details']=$visible['purpose_details'];
            $row['terms_hash_valid']=$row['status']!=='awaiting_model_consent' ||
                (is_string($row['applicant_consent_terms_hash']) && $row['applicant_consent_terms_hash']!=='' &&
                 hash_equals((string)$row['applicant_consent_terms_hash'],hash('sha256',json_encode($visible,JSON_THROW_ON_ERROR))));
            unset($row['applicant_consent_terms_hash']);
            $result[]=$row;
        }
        return $result;
    }

    /** Agency records external execution; the licence remains inactive until the model responds. */
    public function offerForApplicantConsent(Principal $actor,string $licenceId,string $executionEvidenceReference,string $requestId): void
    {
        $this->authorize($actor);$this->assertFeature();$this->assertRequestId($requestId);
        $this->assertEvidenceReference($executionEvidenceReference,'private/model-licences/');
        $this->pdo->beginTransaction();
        try {
            $licence=$this->lockRow('model_image_licences',$licenceId);
            if($licence['status']!=='draft') throw new \DomainException('Only a draft image licence can be offered for model consent.');
            $asset=$this->lockRow('model_portfolio_assets',(string)$licence['portfolio_asset_id']);
            $application=$this->lockRow('model_talent_applications',(string)$licence['application_id']);
            $agreement=$this->lockRow('model_representation_agreements',(string)$licence['agreement_id']);
            $policy=$this->approvedPolicy();
            $terms=$this->termsFromLicence($licence);
            $this->assertEligible($application,$asset,$agreement,$terms,$policy['policy_version']);
            $this->assertNoConflict((string)$asset['id'],$terms);
            $grant=$this->pdo->prepare(
                'SELECT granted,withdrawn_at,policy_version FROM consent_grants
                 WHERE id=:id AND subject_type="model_image_licence" AND subject_id=:subject
                 AND purpose="image_usage" AND audience="agency_distribution" LIMIT 1 FOR UPDATE'
            );
            $grant->execute(['id'=>$licence['consent_grant_id'],'subject'=>$licenceId]);$consent=$grant->fetch(PDO::FETCH_ASSOC);
            if(!is_array($consent) || (int)$consent['granted']!==0 || $consent['withdrawn_at']!==null ||
                !hash_equals($policy['policy_version'],(string)$consent['policy_version'])) {
                throw new \DomainException('A fresh, purpose-specific model consent record is required for this offer.');
            }
            $visible=$this->applicantVisibleTerms($licence);
            $termsHash=hash('sha256',json_encode($visible,JSON_THROW_ON_ERROR));
            $this->pdo->prepare(
                'UPDATE model_image_licences SET status="awaiting_model_consent",consent_offered_by=:actor,
                 consent_offered_at=UTC_TIMESTAMP(),execution_evidence_reference=:execution,
                 applicant_consent_terms_hash=:terms_hash,applicant_consent_protocol_version="model-image-licence-consent-v1",
                 updated_at=UTC_TIMESTAMP() WHERE id=:id AND status="draft"'
            )->execute([
                'actor'=>$actor->id,'execution'=>$this->encrypt($licenceId,'execution_evidence_reference',$executionEvidenceReference),
                'terms_hash'=>$termsHash,'id'=>$licenceId,
            ]);
            $this->queueApplicantConsentOffer((string)$application['email'],$licenceId,$termsHash);
            $this->event((string)$application['id'],$actor->id,'application.image_licence_consent_offered',
                'Externally executed image licence offered to the model for a separate consent decision.',$policy['policy_version']);
            $this->audit->record($actor->id,'model_licence.consent_offered','model_image_licence',$licenceId,
                'Offered externally executed image licence for model consent',['status'=>'draft'],
                ['status'=>'awaiting_model_consent','terms_hash'=>$termsHash,'execution_evidence_present'=>true],
                $requestId,'model-image-licence-consent-v1');
            $this->pdo->commit();
        } catch(Throwable $error) {
            if($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Applicant-originated grant/decline; only the verified model session may supply application identity. */
    public function respondByApplicant(string $applicationId,string $licenceId,string $decision,bool $attested,string $statement,string $requestId): void
    {
        $this->assertRequestId($requestId);
        if(!preg_match('/^[0-9a-f-]{36}$/iD',$applicationId)) throw new \InvalidArgumentException('Model application identifier is invalid.');
        if(!in_array($decision,['grant','decline'],true)) throw new \InvalidArgumentException('Choose grant or decline for this image-usage consent offer.');
        if(!$attested) throw new \DomainException('The model must explicitly attest that the image-usage decision is voluntary.');
        $statement=trim($statement);
        if(strlen($statement)<20 || strlen($statement)>2000) throw new \InvalidArgumentException('The consent decision statement must contain 20 to 2000 characters.');
        $fingerprint=hash('sha256',$requestId);
        $this->pdo->beginTransaction();
        try {
            $licence=$this->lockRow('model_image_licences',$licenceId);
            if(!hash_equals($applicationId,(string)$licence['application_id'])) {
                throw new \DomainException('This image licence does not belong to the verified model workspace.');
            }
            $replay=$this->pdo->prepare(
                'SELECT id,application_id,applicant_consent_decision,applicant_consent_terms_hash
                 FROM model_image_licences WHERE applicant_consent_request_fingerprint=:fingerprint LIMIT 1 FOR UPDATE'
            );
            $replay->execute(['fingerprint'=>$fingerprint]);$prior=$replay->fetch(PDO::FETCH_ASSOC);
            if(is_array($prior)) {
                if(!hash_equals((string)$prior['id'],$licenceId) || !hash_equals((string)$prior['application_id'],$applicationId) ||
                    !hash_equals((string)$prior['applicant_consent_decision'],$decision) ||
                    !hash_equals((string)$prior['applicant_consent_terms_hash'],(string)$licence['applicant_consent_terms_hash'])) {
                    throw new \DomainException('This request identifier was already used for a different consent decision.');
                }
                $this->pdo->commit();
                return;
            }
            if($licence['status']!=='awaiting_model_consent' || $licence['consent_offered_at']===null ||
                $licence['applicant_consent_terms_hash']===null || $licence['execution_evidence_reference']===null) {
                throw new \DomainException('This image licence is not awaiting a model consent decision.');
            }
            $visible=$this->applicantVisibleTerms($licence);
            $termsHash=hash('sha256',json_encode($visible,JSON_THROW_ON_ERROR));
            if(!hash_equals((string)$licence['applicant_consent_terms_hash'],$termsHash)) {
                throw new \DomainException('The offered image-usage terms changed; the agency must issue a new consent offer.');
            }
            $asset=$this->lockRow('model_portfolio_assets',(string)$licence['portfolio_asset_id']);
            $application=$this->lockRow('model_talent_applications',$applicationId);
            $agreement=$this->lockRow('model_representation_agreements',(string)$licence['agreement_id']);
            $policy=$this->approvedPolicy();
            $grant=$this->pdo->prepare(
                'SELECT granted,withdrawn_at,policy_version FROM consent_grants
                 WHERE id=:id AND subject_type="model_image_licence" AND subject_id=:subject
                 AND purpose="image_usage" AND audience="agency_distribution" LIMIT 1 FOR UPDATE'
            );
            $grant->execute(['id'=>$licence['consent_grant_id'],'subject'=>$licenceId]);$consent=$grant->fetch(PDO::FETCH_ASSOC);
            if(!is_array($consent) || (int)$consent['granted']!==0 || $consent['withdrawn_at']!==null ||
                !hash_equals($policy['policy_version'],(string)$consent['policy_version'])) {
                throw new \DomainException('This consent grant is no longer available; the agency must issue a fresh offer.');
            }
            if($decision==='grant') {
                $terms=$this->termsFromLicence($licence);
                $this->assertEligible($application,$asset,$agreement,$terms,$policy['policy_version']);
                $this->assertNoConflict((string)$asset['id'],$terms,$licenceId);
            }
            $evidenceHash=$decision==='grant'?hash('sha256',$statement.':'.$termsHash):null;
            if($decision==='grant') {
                $this->pdo->prepare('UPDATE consent_grants SET granted=1,granted_at=UTC_TIMESTAMP(),evidence_reference=:evidence WHERE id=:id AND granted=0')
                    ->execute(['evidence'=>$evidenceHash,'id'=>$licence['consent_grant_id']]);
            }
            $newStatus=$decision==='grant'?'active':'declined';
            $this->pdo->prepare(
                'UPDATE model_image_licences SET status=:status,activated_by=NULL,
                 activated_at=CASE WHEN :is_active=1 THEN UTC_TIMESTAMP() ELSE NULL END,
                 applicant_consent_decision=:decision,applicant_consent_statement=:statement,
                 applicant_consent_at=UTC_TIMESTAMP(),applicant_consent_request_fingerprint=:fingerprint,
                 applicant_consent_terms_hash=:terms_hash,applicant_consent_protocol_version="model-image-licence-consent-v1",
                 applicant_consent_evidence_hash=:evidence_hash,updated_at=UTC_TIMESTAMP()
                 WHERE id=:id AND status="awaiting_model_consent"'
            )->execute([
                'status'=>$newStatus,'is_active'=>$decision==='grant'?1:0,'decision'=>$decision,
                'statement'=>$this->encrypt($licenceId,'applicant_consent_statement',$statement),
                'fingerprint'=>$fingerprint,'terms_hash'=>$termsHash,'evidence_hash'=>$evidenceHash,'id'=>$licenceId,
            ]);
            $this->event($applicationId,null,$decision==='grant'?'application.image_licence_consent_granted':'application.image_licence_consent_declined',
                $decision==='grant'?'Model applicant granted consent for the exact offered image-usage terms.':'Model applicant declined the offered image-usage terms.',
                $policy['policy_version'],'applicant');
            $this->audit->record(null,'model_licence.applicant_consent_'.$decision,'model_image_licence',$licenceId,
                'Applicant recorded a purpose-specific image-usage consent decision',['status'=>'awaiting_model_consent'],
                ['status'=>$newStatus,'terms_hash'=>$termsHash,'decision'=>$decision,'evidence_hash'=>$evidenceHash],
                $requestId,'model-image-licence-consent-v1');
            $this->pdo->commit();
        } catch(Throwable $error) {
            if($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /**
     * Withdraw a model's consent for one specific image licence from the OTP-verified portal.
     * No agency feature flag or legal-hold status may prevent the consent withdrawal itself.
     */
    public function withdrawConsentByApplicant(string $applicationId,string $licenceId,string $requestId): void
    {
        $this->assertRequestId($requestId);
        if(!preg_match('/^[0-9a-f-]{36}$/iD',$applicationId)) throw new \InvalidArgumentException('Model application identifier is invalid.');
        $reason='Model applicant withdrew consent for this specific image usage.';
        $this->pdo->beginTransaction();
        try {
            $licence=$this->lockRow('model_image_licences',$licenceId);
            if(!hash_equals($applicationId,(string)$licence['application_id'])) {
                throw new \DomainException('This image licence does not belong to the verified model workspace.');
            }
            if(in_array($licence['status'],['revoked','expired'],true) &&
                $licence['applicant_consent_decision']==='withdrawn') {
                $this->pdo->commit();
                return;
            }
            if(!in_array($licence['status'],['active','draft','revoked','expired'],true)) {
                throw new \DomainException('This image licence cannot be withdrawn from the model workspace.');
            }
            if(in_array($licence['status'],['active','draft'],true)) {
                $this->pdo->prepare(
                    'UPDATE model_image_licences SET status="revoked",revoked_by=NULL,revoked_at=UTC_TIMESTAMP(),
                     revocation_reason=:reason,applicant_consent_decision="withdrawn",updated_at=UTC_TIMESTAMP() WHERE id=:id'
                )->execute(['reason'=>$this->encrypt($licenceId,'revocation_reason',$reason),'id'=>$licenceId]);
            } else {
                $this->pdo->prepare(
                    'UPDATE model_image_licences SET applicant_consent_decision="withdrawn",updated_at=UTC_TIMESTAMP() WHERE id=:id'
                )->execute(['id'=>$licenceId]);
            }
            $this->pdo->prepare('UPDATE consent_grants SET granted=0,withdrawn_at=COALESCE(withdrawn_at,UTC_TIMESTAMP()) WHERE id=:id')
                ->execute(['id'=>$licence['consent_grant_id']]);
            $pendingRenewals=$this->pdo->prepare(
                'SELECT id FROM model_image_licences
                 WHERE renewed_from_licence_id=:parent AND status IN ("draft","awaiting_model_consent")
                 ORDER BY id FOR UPDATE'
            );
            $pendingRenewals->execute(['parent'=>$licenceId]);
            $renewalsRevoked=0;
            foreach($pendingRenewals->fetchAll(PDO::FETCH_COLUMN) as $renewalId) {
                $renewal=$this->lockRow('model_image_licences',(string)$renewalId);
                $renewalReason='Pending renewal cancelled after applicant withdrew consent for the prior usage.';
                $this->pdo->prepare(
                    'UPDATE model_image_licences SET status="revoked",revoked_by=NULL,revoked_at=UTC_TIMESTAMP(),
                     revocation_reason=:reason,applicant_consent_decision="withdrawn",updated_at=UTC_TIMESTAMP() WHERE id=:id'
                )->execute(['reason'=>$this->encrypt((string)$renewalId,'revocation_reason',$renewalReason),'id'=>$renewalId]);
                $this->pdo->prepare(
                    'UPDATE consent_grants SET granted=0,withdrawn_at=COALESCE(withdrawn_at,UTC_TIMESTAMP()) WHERE id=:id'
                )->execute(['id'=>$renewal['consent_grant_id']]);
                $this->pdo->prepare(
                    'UPDATE communication_outbox SET status="cancelled",claim_token=NULL,claimed_at=NULL,
                     last_error_code="applicant_consent_withdrawn"
                     WHERE related_type="model_licence" AND related_id=:id AND status IN ("pending","failed")'
                )->execute(['id'=>$renewalId]);
                $this->invalidateSubmissions((string)$renewalId,null,$renewalReason,'applicant');
                $this->event((string)$renewal['application_id'],null,'application.image_licence_renewal_cancelled',
                    'Pending renewal offer cancelled after the model withdrew consent for the prior usage.',
                    $this->policyVersionOrLegacy($renewal),'applicant');
                $renewalsRevoked++;
            }
            $this->invalidateSubmissions($licenceId,null,$reason,'applicant');
            $this->event((string)$licence['application_id'],null,'application.image_licence_consent_withdrawn',
                'Model applicant withdrew consent for this image usage; dependent casting submissions were invalidated.',
                $this->policyVersionOrLegacy($licence),'applicant');
            $this->audit->record(null,'model_licence.applicant_consent_withdrawn','model_image_licence',$licenceId,
                'Model applicant withdrew consent for a specific image usage',['status'=>$licence['status']],
                ['status'=>'revoked','reason_hash'=>hash('sha256',$reason),'pending_renewals_revoked'=>$renewalsRevoked],$requestId,'model-image-licence-v1');
            $this->pdo->commit();
        } catch(Throwable $error) {
            if($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    public function revoke(Principal $actor,string $licenceId,string $reason,string $requestId): void
    {
        $this->authorize($actor);$this->assertRequestId($requestId);$reason=trim($reason);
        if(strlen($reason)<20 || strlen($reason)>2000) throw new \InvalidArgumentException('Licence revocation requires a reason of 20 to 2000 characters.');
        $this->pdo->beginTransaction();
        try {
            $licence=$this->lockRow('model_image_licences',$licenceId);
            if(!in_array($licence['status'],['draft','awaiting_model_consent','active'],true)) throw new \DomainException('Only a draft, offered or active image licence can be revoked.');
            $this->pdo->prepare(
                'UPDATE model_image_licences SET status="revoked",revoked_by=:actor,revoked_at=UTC_TIMESTAMP(),
                 revocation_reason=:reason,updated_at=UTC_TIMESTAMP() WHERE id=:id'
            )->execute(['actor'=>$actor->id,'reason'=>$this->encrypt($licenceId,'revocation_reason',$reason),'id'=>$licenceId]);
            $this->pdo->prepare('UPDATE consent_grants SET granted=0,withdrawn_at=UTC_TIMESTAMP() WHERE id=:id AND granted=1')
                ->execute(['id'=>$licence['consent_grant_id']]);
            $this->invalidateSubmissions($licenceId,$actor->id,$reason);
            $this->event((string)$licence['application_id'],$actor->id,'application.image_licence_revoked','Image usage licence revoked; dependent casting submissions were invalidated.',$this->policyVersionOrLegacy($licence));
            $this->audit->record($actor->id,'model_licence.revoked','model_image_licence',$licenceId,
                'Image usage licence revoked',['status'=>$licence['status']],['status'=>'revoked','reason_hash'=>hash('sha256',$reason)],
                $requestId,'model-image-licence-v1');
            $this->pdo->commit();
        } catch(Throwable $error) {
            if($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    public function expireDue(): int
    {
        $query=$this->pdo->query('SELECT id FROM model_image_licences WHERE status IN ("active","awaiting_model_consent") AND ends_on<UTC_DATE() ORDER BY ends_on ASC LIMIT 100');
        $ids=$query->fetchAll(PDO::FETCH_COLUMN);$expired=0;
        foreach($ids as $id) {
            $this->pdo->beginTransaction();
            try {
                $licence=$this->lockRow('model_image_licences',(string)$id);
                if(!in_array($licence['status'],['active','awaiting_model_consent'],true) || $licence['ends_on']>=gmdate('Y-m-d')) {$this->pdo->rollBack();continue;}
                $this->pdo->prepare('UPDATE model_image_licences SET status="expired",expired_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=:id')
                    ->execute(['id'=>$licence['id']]);
                $this->pdo->prepare('UPDATE consent_grants SET granted=0,withdrawn_at=UTC_TIMESTAMP() WHERE id=:id AND granted=1')
                    ->execute(['id'=>$licence['consent_grant_id']]);
                $this->invalidateSubmissions((string)$licence['id'],null,'Image licence expired at the end of its recorded term.');
                $this->event((string)$licence['application_id'],null,'application.image_licence_expired','Image licence expired and dependent casting submissions were invalidated.',$this->policyVersionOrLegacy($licence));
                $this->pdo->commit();$expired++;
            } catch(Throwable $error) {
                if($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $error;
            }
        }
        return $expired;
    }

    /** @param array<string,mixed> $application @param array<string,mixed> $asset @param array<string,mixed> $agreement @param array<string,mixed> $terms */
    private function assertEligible(array $application,array $asset,array $agreement,array $terms,string $policyVersion): void
    {
        if($application['status']!=='accepted' || (int)$application['legal_hold']===1 || $application['anonymized_at']!==null ||
            $asset['application_id']!==$application['id'] || $asset['status']!=='approved' || $asset['consent_withdrawn_at']!==null ||
            !is_string($asset['private_storage_key']) || $asset['private_storage_key']==='' ||
            $agreement['application_id']!==$application['id'] || $agreement['status']!=='executed' ||
            $agreement['effective_from']===null || $agreement['effective_until']===null) {
            throw new \DomainException('Image licences require an accepted verified applicant, approved private asset and executed representation agreement.');
        }
        $verification=$this->pdo->prepare('SELECT outcome,expires_at FROM model_applicant_verifications WHERE application_id=:application ORDER BY decision_order DESC LIMIT 1 FOR UPDATE');
        $verification->execute(['application'=>$application['id']]);$v=$verification->fetch(PDO::FETCH_ASSOC);
        if(!is_array($v) || $v['outcome']!=='verified' || $v['expires_at']===null ||
            new DateTimeImmutable((string)$v['expires_at'],new DateTimeZone('UTC'))<=new DateTimeImmutable('now',new DateTimeZone('UTC'))) {
            throw new \DomainException('A current independent adult-eligibility verification is required for image licensing.');
        }
        $this->assertMarketApproved((string)$application['country_code']);
        $assetGrant=$this->pdo->prepare('SELECT granted,withdrawn_at,policy_version FROM consent_grants WHERE id=:id LIMIT 1 FOR UPDATE');
        $assetGrant->execute(['id'=>$asset['consent_grant_id']]);$g=$assetGrant->fetch(PDO::FETCH_ASSOC);
        $portfolioPolicyQuery=$this->pdo->prepare('SELECT setting_json FROM deployment_settings WHERE setting_key="model_agency.portfolio" LIMIT 1');
        $portfolioPolicyQuery->execute();$portfolioRaw=$portfolioPolicyQuery->fetchColumn();
        $portfolioPolicy=is_string($portfolioRaw)?json_decode($portfolioRaw,true):null;
        if(!is_array($g) || (int)$g['granted']!==1 || $g['withdrawn_at']!==null ||
            !hash_equals((string)$asset['consent_policy_version'],(string)$g['policy_version']) ||
            !is_array($portfolioPolicy) || !($portfolioPolicy['enabled']??false) || !($portfolioPolicy['policy_approved']??false) ||
            !is_string($portfolioPolicy['policy_version']??null) || !hash_equals((string)$asset['consent_policy_version'],(string)$portfolioPolicy['policy_version'])) {
            throw new \DomainException('The underlying private portfolio consent and its current policy are not approved.');
        }
        $termsSnapshot=json_decode((string)$agreement['terms_snapshot'],true);
        $requiredScope=$terms['purpose']==='casting_distribution'?'casting_submissions':'portfolio_development';
        if(!is_array($termsSnapshot) || !in_array($requiredScope,$termsSnapshot['service_scope']??[],true)) {
            throw new \DomainException('The executed representation agreement does not cover the requested image usage purpose.');
        }
        $country=(string)$application['country_code'];
        if(($terms['country_code']??'')!==$country) throw new \DomainException('Image licence territory must match the model application and executed representation scope.');
        $start=(string)$terms['starts_on'];$end=(string)$terms['ends_on'];
        $agreementStart=substr((string)$agreement['effective_from'],0,10);$agreementEnd=substr((string)$agreement['effective_until'],0,10);
        if($start<gmdate('Y-m-d') || $end<$start || $start<$agreementStart || $end>$agreementEnd) {
            throw new \DomainException('Image licence dates must be current and remain within the executed representation agreement term.');
        }
        $version=$this->approvedPolicy()['policy_version'];
        if(!hash_equals($policyVersion,$version)) throw new \DomainException('Image licence policy version is no longer current.');
        $amount=$terms['compensation_amount']??null;$currency=$terms['currency_code']??null;
        if(($amount===null)!==($currency===null)) throw new \InvalidArgumentException('Compensation amount and currency must be supplied together.');
        if($amount!==null && (!is_string($amount) || preg_match('/^(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,4})?$/D',$amount)!==1 || (float)$amount<=0)) {
            throw new \InvalidArgumentException('Licence compensation must be a positive decimal amount.');
        }
        if($currency!==null) {
            $q=$this->pdo->prepare('SELECT enabled FROM currencies WHERE code=:code LIMIT 1 FOR UPDATE');$q->execute(['code'=>$currency]);
            if((int)$q->fetchColumn()!==1) throw new \DomainException('Licence compensation requires an enabled ISO currency.');
        }
        $assetBytes=$this->storage->read((string)$asset['private_storage_key']);
        if(!hash_equals((string)$asset['sha256'],hash('sha256',$assetBytes))) {
            throw new \DomainException('The approved portfolio asset is missing or failed integrity verification.');
        }
    }

    /** @param array<string,mixed> $terms */
    private function validateTerms(array $terms): void
    {
        $channels=$terms['channels']??null;
        $validDate=static function(mixed $value): bool {
            if(!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)!==1) return false;
            $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value,new DateTimeZone('UTC'));
            $errors=DateTimeImmutable::getLastErrors();
            return $date!==false && ($errors===false || ($errors['warning_count']===0 && $errors['error_count']===0)) && $date->format('Y-m-d')===$value;
        };
        if(!is_string($terms['licensee_name']??null) || strlen(trim($terms['licensee_name']))<2 || strlen($terms['licensee_name'])>160 ||
            !in_array($terms['purpose']??null,self::PURPOSES,true) || !is_array($channels) || !array_is_list($channels) ||
            $channels===[] || count($channels)>8 || count($channels)!==count(array_unique($channels)) ||
            array_diff($channels,self::CHANNELS)!==[] || !is_string($terms['purpose_details']??null) ||
            strlen(trim($terms['purpose_details']))<20 || strlen($terms['purpose_details'])>2000 ||
            !is_string($terms['country_code']??null) || preg_match('/^[A-Z]{2}$/D',$terms['country_code'])!==1 ||
            !$validDate($terms['starts_on']??null) || !$validDate($terms['ends_on']??null) ||
            !is_bool($terms['exclusivity']??null)) {
            throw new \InvalidArgumentException('Image licence terms are invalid.');
        }
        if($terms['purpose']==='casting_distribution' && !in_array('casting_platform',$channels,true)) {
            throw new \InvalidArgumentException('Casting-distribution licences must include the casting platform channel.');
        }
        if(isset($terms['licensee_reference']) && (!is_string($terms['licensee_reference']) || strlen($terms['licensee_reference'])>500)) {
            throw new \InvalidArgumentException('Licensee reference is invalid.');
        }
    }

    /** @param array<string,mixed> $terms */
    private function assertNoConflict(string $assetId,array $terms,?string $exceptLicenceId=null): void
    {
        $query=$this->pdo->prepare(
            'SELECT id,purpose,channels,exclusivity FROM model_image_licences
             WHERE portfolio_asset_id=:asset AND territory_code=:territory AND status IN ("active","awaiting_model_consent")
               AND starts_on<=:ends_on AND ends_on>=:starts_on
               AND (:except_null IS NULL OR id<>:except_match) FOR UPDATE'
        );
        $query->execute(['asset'=>$assetId,'territory'=>$terms['country_code'],'ends_on'=>$terms['ends_on'],'starts_on'=>$terms['starts_on'],'except_null'=>$exceptLicenceId,'except_match'=>$exceptLicenceId]);
        foreach($query->fetchAll(PDO::FETCH_ASSOC) as $existing) {
            $channels=json_decode((string)$existing['channels'],true);
            $overlap=is_array($channels)?array_intersect($terms['channels'],$channels):[];
            if($overlap!==[] && ($terms['exclusivity'] || (int)$existing['exclusivity']===1 || $existing['purpose']===$terms['purpose'])) {
                throw new \DomainException('The requested licence conflicts with an active licence for this asset, territory, channel and overlapping term.');
            }
        }
    }

    private function assertMarketApproved(string $country): void
    {
        $query=$this->pdo->prepare(
            'SELECT c.enabled,m.enabled AS market_enabled,m.decision,m.expires_at,m.evidence_reference
             FROM countries c LEFT JOIN market_policies m ON m.country_code=c.alpha2 WHERE c.alpha2=:country LIMIT 1 FOR UPDATE'
        );
        $query->execute(['country'=>$country]);$row=$query->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row) || (int)$row['enabled']!==1 || (int)($row['market_enabled']??0)!==1 ||
            $row['decision']!=='approved' || $row['expires_at']===null || $row['evidence_reference']===null ||
            new DateTimeImmutable((string)$row['expires_at'],new DateTimeZone('UTC'))<=new DateTimeImmutable('now',new DateTimeZone('UTC'))) {
            throw new \DomainException('Image licensing requires a current approved market with evidence.');
        }
    }

    /** Queue a minimal, encrypted notice in the same transaction as the consent offer. */
    private function queueApplicantConsentOffer(string $email,string $licenceId,string $termsHash): void
    {
        $email=strtolower(trim($email));
        if(filter_var($email,FILTER_VALIDATE_EMAIL)===false) {
            throw new \DomainException('The model application has no valid verified email destination for consent-offer notification.');
        }
        $id=self::uuid();
        $payload=json_encode([
            'subject'=>'An image-usage consent offer is waiting',
            'body'=>"An image-usage consent offer is waiting in your model workspace. The licence is not active unless you grant consent. Sign in using the address you already verified. If you did not expect this notice, contact support through the website's official contact details.",
        ],JSON_THROW_ON_ERROR);
        $this->pdo->prepare(
            'INSERT INTO communication_outbox
             (id,idempotency_key,related_type,related_id,channel,recipient_ciphertext,payload_ciphertext,status,attempts,available_at,created_at)
             VALUES (:id,:key,"model_licence",:related,"email",:recipient,:payload,"pending",0,UTC_TIMESTAMP(),UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE id=id'
        )->execute([
            'id'=>$id,
            'key'=>'model-licence-consent-offer:'.$licenceId.':'.$termsHash,
            'related'=>$licenceId,
            'recipient'=>$this->cipher->encrypt($email,'communication-outbox-v1:recipient:'.$id),
            'payload'=>$this->cipher->encrypt($payload,'communication-outbox-v1:payload:'.$id),
        ]);
    }

    /** @return array<string,mixed> */
    private function termsFromLicence(array $licence): array
    {
        return [
            'licensee_name'=>$this->decryptVisibleField((string)$licence['id'],'licensee_name',$licence['licensee_name']??null),
            'licensee_reference'=>is_string($licence['licensee_reference']??null) && $licence['licensee_reference']!==''?
                $this->decryptVisibleField((string)$licence['id'],'licensee_reference',$licence['licensee_reference']??null):null,
            'purpose'=>(string)$licence['purpose'],'channels'=>is_array($channels=json_decode((string)$licence['channels'],true))?$channels:[],
            'purpose_details'=>$this->decryptVisibleField((string)$licence['id'],'purpose_details',$licence['purpose_details']??null),
            'country_code'=>(string)$licence['territory_code'],'starts_on'=>(string)$licence['starts_on'],
            'ends_on'=>(string)$licence['ends_on'],'exclusivity'=>(bool)$licence['exclusivity'],
            'compensation_amount'=>$licence['compensation_amount']===null?null:(string)$licence['compensation_amount'],
            'currency_code'=>$licence['currency_code']===null?null:(string)$licence['currency_code'],
        ];
    }

    /** Exact applicant-visible terms; agency-only commission and internal evidence references are excluded. */
    private function applicantVisibleTerms(array $licence): array
    {
        $terms=$this->termsFromLicence($licence);
        return [
            'licence_reference'=>(string)$licence['licence_reference'],
            'licensee_name'=>$terms['licensee_name'],'purpose'=>$terms['purpose'],'channels'=>$terms['channels'],
            'purpose_details'=>$terms['purpose_details'],'territory_code'=>$terms['country_code'],
            'starts_on'=>$terms['starts_on'],'ends_on'=>$terms['ends_on'],'exclusivity'=>$terms['exclusivity'],
            'compensation_amount'=>$terms['compensation_amount'],'currency_code'=>$terms['currency_code'],
        ];
    }

    /** @return array{policy_version:string} */
    private function approvedPolicy(): array
    {
        $q=$this->pdo->prepare('SELECT setting_json FROM deployment_settings WHERE setting_key="model_agency.image_licence" LIMIT 1');$q->execute();
        $raw=$q->fetchColumn();$policy=is_string($raw)?json_decode($raw,true):null;
        if(!is_array($policy) || !($policy['enabled']??false) || !($policy['policy_approved']??false) ||
            !is_string($policy['policy_version']??null) || trim($policy['policy_version'])==='') {
            throw new \DomainException('A current, versioned image usage licence policy must be explicitly approved.');
        }
        return ['policy_version'=>trim($policy['policy_version'])];
    }

    private function invalidateSubmissions(string $licenceId,?string $actorId,string $reason,?string $actorType=null): void
    {
        $q=$this->pdo->prepare('SELECT id,casting_call_id FROM model_casting_submissions WHERE image_licence_id=:licence AND status IN ("submitted","shortlisted","selected") FOR UPDATE');
        $q->execute(['licence'=>$licenceId]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $submission) {
            $this->pdo->prepare('UPDATE model_casting_submissions SET status="invalidated",invalidated_at=UTC_TIMESTAMP(),invalidation_reason=:reason,updated_at=UTC_TIMESTAMP() WHERE id=:id')
                ->execute(['reason'=>$this->cipher->encrypt('Underlying image licence was revoked or expired.','model-casting-submission-v1:'.$submission['id'].':invalidation_reason'),'id'=>$submission['id']]);
            $this->pdo->prepare(
                'INSERT INTO model_casting_events (id,call_id,submission_id,actor_id,actor_type,event_type,reason,occurred_at,created_at,updated_at)
                 VALUES (:id,:call,:submission,:actor,:actor_type,"casting.submission_invalidated","Submission invalidated because its image licence is no longer active.",UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())'
            )->execute(['id'=>self::uuid(),'call'=>$submission['casting_call_id'],'submission'=>$submission['id'],'actor'=>$actorId,'actor_type'=>$actorType??($actorId===null?'system':'administrator')]);
        }
    }

    private function event(string $applicationId,?string $actorId,string $type,string $reason,string $policyVersion,?string $actorType=null): void
    {
        $q=$this->pdo->prepare('SELECT status FROM model_talent_applications WHERE id=:id LIMIT 1');$q->execute(['id'=>$applicationId]);$status=(string)$q->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO model_talent_application_events (id,application_id,actor_user_id,actor_type,from_status,to_status,reason,policy_version,created_at)
             VALUES (:id,:application,:actor,:actor_type,:from_status,:to_status,:reason,:policy,UTC_TIMESTAMP())'
        )->execute(['id'=>self::uuid(),'application'=>$applicationId,'actor'=>$actorId,'actor_type'=>$actorType??($actorId===null?'system':'administrator'),
            'from_status'=>$status,'to_status'=>$status,'reason'=>substr($reason,0,500),'policy'=>$policyVersion]);
    }

    private function lockRow(string $table,string $id): array
    {
        $allowed=['model_image_licences','model_portfolio_assets','model_talent_applications','model_representation_agreements'];
        if(!in_array($table,$allowed,true) || !preg_match('/^[0-9a-f-]{36}$/iD',$id)) throw new \InvalidArgumentException('Model image licence identifier is invalid.');
        $q=$this->pdo->prepare('SELECT * FROM '.$table.' WHERE id=:id LIMIT 1 FOR UPDATE');$q->execute(['id'=>$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)) throw new \DomainException('Model image licence resource does not exist.');
        return $row;
    }

    private function authorize(Principal $actor): void
    {
        Authorization::require($actor,'model_portfolio.manage',true);
        if(!$actor->hasRole('admin') && !$actor->hasRole('owner') && !$actor->hasRole('super_admin')) throw new \DomainException('MFA-verified agency administrator role is required.');
    }

    private function assertFeature(): void
    {
        if(!(($this->usageRightsEnabled)())) throw new \DomainException('Image usage licensing is disabled until legal, consent and market prerequisites are approved.');
    }

    private function assertRequestId(string $requestId): void
    {
        if(strlen($requestId)<16 || strlen($requestId)>64) throw new \InvalidArgumentException('Request identifier is invalid.');
    }

    private function assertEvidenceReference(string $reference,string $prefix): void
    {
        if(strlen($reference)<20 || strlen($reference)>200 || !str_starts_with($reference,$prefix) ||
            preg_match('#^'.preg_quote($prefix,'#').'[A-Za-z0-9][A-Za-z0-9._/-]{10,180}$#D',$reference)!==1 ||
            str_contains($reference,'..') || str_contains($reference,'\\')) {
            throw new \InvalidArgumentException('External execution evidence must use a valid private evidence reference.');
        }
    }

    private function encrypt(string $id,string $field,string $value): string
    {
        return $this->cipher->encrypt($value,'model-image-licence-v1:'.$id.':'.$field);
    }

    private function decrypt(string $id,string $field,string $value): string
    {
        return $this->cipher->decrypt($value,'model-image-licence-v1:'.$id.':'.$field);
    }

    private function decryptVisibleField(string $id,string $field,mixed $value): string
    {
        if(!is_string($value) || $value==='') return 'Not recorded in this legacy licence.';
        try {
            return $this->decrypt($id,$field,$value);
        } catch(Throwable) {
            return 'Not available in this legacy licence.';
        }
    }

    private function policyVersionOrLegacy(array $licence): string
    {
        return is_string($licence['licence_policy_version']??null) && $licence['licence_policy_version']!==''?(string)$licence['licence_policy_version']:'model-image-licence-legacy';
    }

    private static function uuid(): string
    {
        $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&15)|64);$bytes[8]=chr((ord($bytes[8])&63)|128);$hex=bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }
}
