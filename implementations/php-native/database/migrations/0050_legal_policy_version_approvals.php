<?php
declare(strict_types=1);

/**
 * Independent, version-specific legal review evidence for public policy pages.
 * The platform records an approval attestation; it does not provide legal advice
 * or verify the external reviewer/provider's professional status.
 */
return [
"CREATE TABLE site_legal_policy_approvals (
    id CHAR(36) NOT NULL PRIMARY KEY,
    page_id CHAR(36) NOT NULL,
    page_version INT UNSIGNED NOT NULL,
    policy_key VARCHAR(64) NOT NULL,
    reviewer_user_id CHAR(36) NOT NULL,
    evidence_reference VARCHAR(200) NOT NULL,
    review_reason VARCHAR(500) NOT NULL,
    approved_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY site_legal_policy_approval_version_unique (page_id,page_version,policy_key),
    KEY site_legal_policy_approval_reviewer_idx (reviewer_user_id,approved_at),
    CONSTRAINT site_legal_policy_approval_page_fk FOREIGN KEY (page_id) REFERENCES site_pages(id) ON DELETE RESTRICT,
    CONSTRAINT site_legal_policy_approval_reviewer_fk FOREIGN KEY (reviewer_user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
"UPDATE site_pages SET status='draft',published_version=NULL,updated_at=UTC_TIMESTAMP()
 WHERE slug IN ('privacy','terms','model-applicant-privacy','model-adult-eligibility','safeguarding-policy','consent-policy')
   AND published_version IS NOT NULL",
"CREATE TRIGGER site_legal_policy_approvals_no_update BEFORE UPDATE ON site_legal_policy_approvals FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Legal policy approval evidence is immutable'",
"CREATE TRIGGER site_legal_policy_approvals_no_delete BEFORE DELETE ON site_legal_policy_approvals FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Legal policy approval evidence is immutable'"
];
