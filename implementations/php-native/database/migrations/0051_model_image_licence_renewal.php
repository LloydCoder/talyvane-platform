<?php
declare(strict_types=1);

/**
 * Preserve explicit renewal lineage and idempotency without carrying forward consent.
 * Every renewal is a new draft with a fresh consent_grants row and a new applicant decision.
 */
return [
"ALTER TABLE model_image_licences
    ADD COLUMN renewed_from_licence_id CHAR(36) NULL AFTER licence_reference,
    ADD COLUMN renewal_request_fingerprint CHAR(64) NULL AFTER renewed_from_licence_id,
    ADD COLUMN renewal_reason_ciphertext TEXT NULL AFTER renewal_request_fingerprint,
    ADD UNIQUE KEY model_image_licence_renewal_request_unique (renewal_request_fingerprint),
    ADD KEY model_image_licence_renewal_parent_idx (renewed_from_licence_id),
    ADD CONSTRAINT model_image_licence_renewal_parent_fk
        FOREIGN KEY (renewed_from_licence_id) REFERENCES model_image_licences(id) ON DELETE RESTRICT"
];
