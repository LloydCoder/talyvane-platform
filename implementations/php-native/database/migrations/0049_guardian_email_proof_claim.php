<?php
declare(strict_types=1);

/**
 * A verified guardian email challenge can authorize only one break-glass action.
 */
return [
"ALTER TABLE email_verification_challenges
    ADD COLUMN claimed_at DATETIME NULL,
    ADD KEY email_challenge_claim_idx (user_id,purpose,claimed_at,verified_at)"
];
