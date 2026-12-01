# Super Admin recovery and credential enrollment

## Security model

The deployment Super Admin is a singleton principal. The recovery path is CLI-only; there is no public or browser-accessible recovery endpoint.

The offline deployment recovery key is generated with a cryptographically secure random generator, shown once at provisioning or enrollment, and stored only as a password hash. It is a separate credential from the user's TOTP recovery codes. A successful recovery consumes the old key by replacing its hash with a newly generated key.

Recovery requires both:
1. The current Super Admin password.
2. The one-time offline deployment recovery key.

This follows the recovery pattern of a saved recovery code combined with a bound single-factor authenticator. It is not a claim of NIST certification or an AAL assessment.

## First-time provisioning

Before provisioning:

- Apply all database migrations.
- Configure a working SMTP mailer: `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, SMTP credentials and a valid `MAIL_FROM_ADDRESS`.
- Use HTTPS and a valid `APP_URL`.
- Ensure the operator has access to the primary administrator email and a separate recovery notification email.

Run:

```bash
php artisan talyvane:super-admin:create admin@example.com
```

The command:

1. Requires a strong password.
2. Requires a distinct recovery notification address.
3. Sends separate short-lived verification codes to both addresses.
4. Requires both codes to be entered in the active terminal session within five minutes.
5. Marks the two addresses verified only after both checks pass.
6. Creates the designated Super Admin and stores a hash of a new 64-character offline recovery key.
7. Writes an append-only bootstrap audit event.
8. Displays the offline recovery key once.

Store the key in an approved offline secret vault with restricted access. Do not put it in source control, tickets, email, chat, shell arguments, screenshots or deployment logs. If the terminal output is captured by a hosting provider, rotate the key immediately using the recovery workflow.

## Existing deployments

For an existing designated Super Admin that already has MFA but has no enrolled offline recovery key or verified recovery address, run:

```bash
php artisan talyvane:super-admin:enroll-recovery
```

The command requires the current password and a fresh TOTP code, verifies the primary and separate recovery email addresses, issues the offline recovery key, records the enrollment and invalidates all previous administrator sessions. It does not reset the existing TOTP authenticator.

## Rotating recovery notification contacts

When the separate recovery mailbox changes, run:

```bash
php artisan talyvane:super-admin:rotate-recovery-contacts
```

This requires the current password and a fresh TOTP code. It verifies the primary administrator address and the new recovery address, sends a change notice to the primary, previous recovery and new recovery addresses, rotates the offline recovery key, increments the session version and records the reason. The old recovery address is retained for notification only during the transaction; it is replaced after successful delivery.

The new offline key is displayed once. Store it offline and replace the previous key in the approved secret vault.

## Recovering a lost authenticator

Use this only when the Super Admin can still provide the current password and the offline deployment recovery key:

```bash
php artisan talyvane:super-admin:recover
```

The command:

- Requires the current password and offline key; neither is accepted as a command-line argument.
- Requires a reason between 20 and 500 characters. Do not include secrets or unnecessary personal information.
- Locks and rechecks the designated principal and recovery record in a database transaction.
- Clears the TOTP secret, enabled timestamp, TOTP replay state and TOTP recovery codes.
- Rotates the offline recovery key and stores only its hash.
- Increments the administrator session-version counter and rotates the remember token.
- Sends security notices to both verified notification addresses before committing the transaction.
- Records the recovery reason, session-version transition and notification result in the append-only recovery audit table.
- Displays the replacement offline recovery key once.

After recovery, sign in with the password and complete MFA enrollment again. All existing administrator sessions must be rejected; users must authenticate again.

If SMTP delivery fails, the transaction is rolled back and the recovery is not committed. Because mail delivery is external to the database, one recipient may receive a conservative false-positive notice if a later delivery or database commit fails. Verify both contacts and the audit record before retrying.

## Audit and session invalidation

`super_admin_recovery_events` records bootstrap issuance, recovery enrollment, rejected credential attempts, completed MFA recovery and notification delivery. The Eloquent model rejects update and delete operations. This is application-level append-only protection; a database administrator or direct SQL connection can bypass model events. Production database credentials must therefore be restricted, and database audit/backup controls must be enabled by the hosting operator.

Authenticated admin sessions and pending MFA challenges carry the current `admin_session_version`. Recovery, recovery enrollment/contact rotation and administrator password changes increment this value and rotate `remember_token`. The middleware rejects sessions whose stored version is missing or stale, including file-based sessions; pending MFA challenges are also discarded if the version changes between password verification and MFA completion.

## Native PHP deployment — lost-authenticator recovery

The native PHP implementation provides the lost-authenticator operation through a private CLI script. Run it from the cPanel Terminal as the private application owner, not through a browser or public URL:

```bash
php /home/CPANEL_USER/talyvane-app/bin/recover-super-admin-authenticator.php
```

If the account has more than one Talyvane installation, set `TALYVANE_CONFIG` to that installation's private `config/app.php` path. The script validates that the file is under the account's private `.talyvane/talyvane/` directory and has owner-only permissions.

The native command:
- Prompts for the current Super Admin password and 43-character offline key without echoing either value; it uses argument-array `proc_open` to run `stty` and fails closed if a real interactive terminal or safe echo suppression is unavailable.
- Requires a 20–500 character reason. Do not include secrets or unnecessary personal information.
- Requires the current password, the stored offline key hash, an active Super Admin, two distinct verified administrator notification addresses and an enabled MFA credential.
- Applies a five-attempt rolling 15-minute throttle.
- Rotates the offline key, revokes the MFA credential and old MFA recovery codes, invalidates administrator sessions, remember tokens, pending step-up challenges and pending authentication challenges.
- Sends a security notice to both verified administrator addresses before committing. If either send fails, database changes roll back and a failed-notification event is recorded.
- Stores only the replacement key's password hash and displays the 43-character base64url key once in the initiating terminal. The key contains 256 bits of random entropy; keep it offline and separate from the server.

After recovery, sign in with the password and complete MFA enrollment again. All previous administrator sessions must be rejected.

**Native parity boundary:** this CLI currently ports lost-authenticator recovery only. Native first-time recovery enrollment, recovery-contact rotation, and two-owner break-glass configuration/recovery remain open parity work. The Laravel Artisan commands described in the sections below are not available in the native PHP implementation.

## Two-owner break-glass recovery

Configure this before production, while the designated Super Admin still has the current password, MFA and offline recovery key:

\`\`\`bash
php artisan talyvane:super-admin:configure-break-glass
\`\`\`

Configuration requires:
- The designated Super Admin's current password and fresh TOTP.
- Exactly two different active, email-verified \`owner\` accounts.
- Each Owner's own password and fresh TOTP.
- Separate email verification codes sent to both Owner mailboxes, entered within five minutes.
- Distinct Owner email addresses that differ from both Super Admin notification addresses.
- Different Owner passwords and different authenticator secrets.
- A recorded reason and working SMTP delivery.

The setup increments the Super Admin session version, consumes the TOTP steps, stores two guardian assignments and sends security notices to the Super Admin primary/recovery addresses and both guardians. No guardian password, TOTP secret or verification code is stored in the guardian table.

If the two Owner custodians later change, remove the existing assignment with:

\`\`\`bash
php artisan talyvane:super-admin:clear-break-glass
\`\`\`

This requires the current Super Admin password and fresh TOTP, records a reason, invalidates administrator sessions and notifies all affected addresses. The recovery path is unavailable until two new guardians are configured.

When both the Super Admin password and offline recovery key are lost, run:

\`\`\`bash
php artisan talyvane:super-admin:break-glass
\`\`\`

The command requires both configured Owners to authenticate independently with their own password, fresh TOTP and a one-time email code. It also requires a new strong Super Admin password and a reason. Five rejected break-glass attempts in a rolling 15-minute window temporarily block further attempts.

A successful break-glass operation:
- Rechecks the designated Super Admin, both guardian assignments and both Owner identities under database row locks.
- Rechecks each Owner's role, activation, verified email, password, TOTP replay state and distinct authenticator/password requirements.
- Consumes both Owners' TOTP steps and records the use time.
- Replaces the Super Admin password, clears the old MFA secret/recovery codes, increments the session version and rotates the remember token.
- Replaces the lost offline recovery key with a new 64-character key, storing only its hash.
- Sends security notices to the Super Admin primary/recovery addresses and both Owners.
- Writes an append-only application audit event with the reason, guardian account IDs and session-version transition.
- Displays the new offline key once. The Super Admin must sign in and enroll MFA again.

Assigned guardian accounts cannot be demoted, deactivated, deleted, have their email changed or have their MFA enrollment reset through Eloquent while assigned. Clear the assignment first using the controlled command. Direct SQL remains outside these application-level guards and must be restricted operationally.

**Dual-control boundary:** this is strict 2-of-2 recovery: both assigned Owner principals are required; it is not a 2-of-3 quorum. Loss of either guardian prevents break-glass until the Super Admin can authenticate and clear/reconfigure the assignment. Keep both guardians operational and test their access periodically. The application requires two distinct Owner principals with different passwords and authenticator secrets, but software cannot prove that the accounts are controlled by two different human beings. The deployment owner must designate independent custodians, prohibit credential sharing, verify their identities out of band and ensure neither person controls both mailboxes. If both guardian accounts or their common infrastructure are compromised, this recovery path is compromised. Do not claim certification or independent identity proofing from this workflow.

There is deliberately no public reset link, support override, model-driven approval or unauthenticated database-reset endpoint. Do not improvise direct SQL changes on a live deployment.


## Standards references and scope

This implementation adopts relevant recovery patterns from [NIST SP 800-63B-4, Section 4.2 (Account Recovery)](https://pages.nist.gov/800-63-4/sp800-63b.html) and [OWASP Multifactor Authentication Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Multifactor_Authentication_Cheat_Sheet.html): offline saved recovery material, one-time replacement after use, verified multiple notification addresses, independent event notifications, and throttling of rejected recovery attempts.

The 64-character recovery key exceeds the NIST 64-bit minimum for saved recovery codes. The password plus saved recovery key follows one of the NIST AAL2 recovery method patterns. This is an implementation reference, not an AAL2 or NIST conformance claim: the full platform has not undergone an independent digital-identity assessment, and phishing-resistant authentication and identity-proofing controls remain separate work.

## Native PHP deployment — initial password recovery before MFA

The native login screen links to `/admin/first-login/recover`. This is the browser recovery path for the designated deployment Super Admin only while first login is still required and no MFA credential (including a pending enrolment) exists. It requires the account's primary email and the recovery email already registered and verified during installation. The installation recovery-key hash and completed-install state must also exist.

The response is deliberately generic for eligible and ineligible accounts. When eligible, separate six-digit codes are sent to the primary and recovery mailboxes. Codes are stored as keyed hashes in the private database, expire, are rate-limited and can be claimed only once by a successful recovery transaction. The browser session expires after five minutes and is limited to five attempts. The new password must be at least 14 characters and contain lowercase, uppercase, number and symbol characters.

A successful reset increments the administrator session version, clears remember tokens and pending authentication/MFA artifacts, records an audit/recovery event and notifies both addresses before commit. The offline recovery key is not rotated by this initial-password flow. The user is returned to sign-in and must enrol MFA before accessing the control room.

This route is unavailable once MFA enrolment has started or completed. For a later lost-authenticator event where the current password and offline key are still available, use the private `manage-super-admin-recovery.php` CLI workflow below. If both the Super Admin password and offline key are lost, the preconfigured two-Owner break-glass workflow is required. Do not treat this initial recovery route as a substitute for the offline key or two-owner governance.

## Native PHP deployment — enrollment and recovery-contact rotation

The native implementation provides the same recovery enrollment and contact-rotation operations through a private CLI script. Run as the private application owner from a trusted cPanel Terminal session:

```bash
php /home/CPANEL_USER/talyvane-app/bin/manage-super-admin-recovery.php enroll
php /home/CPANEL_USER/talyvane-app/bin/manage-super-admin-recovery.php rotate
```

Both operations require the current Super Admin password, fresh verification codes delivered separately to the primary and proposed recovery mailboxes, and a current non-replayed TOTP code. Rotation also notifies the old recovery mailbox. The script rejects non-interactive input and fails closed unless it can disable terminal echo; secrets and verification codes are not command-line arguments. The offline key is displayed once in the initiating terminal. Store it in an approved offline secret vault.

## Native PHP deployment — two-owner break-glass governance

Configure this while the designated Super Admin still has the current password, MFA and verified recovery contacts:

```bash
php /home/CPANEL_USER/talyvane-app/bin/manage-super-admin-break-glass.php configure
```

Configuration requires the Super Admin's password and TOTP plus exactly two distinct active, verified Owner accounts. Each Owner must independently provide their own password, TOTP and a fresh one-time email code delivered to their verified mailbox. Guardian mailboxes must differ from each other and from both Super Admin notification addresses. Guardian passwords and authenticator secrets must be distinct. A reason is recorded and notices are sent to all affected addresses before the database transaction commits.

To remove the current assignment while the Super Admin can still authenticate:

```bash
php /home/CPANEL_USER/talyvane-app/bin/manage-super-admin-break-glass.php clear
```

This requires the current Super Admin password and non-replayed TOTP, records a reason, invalidates prior administrator sessions and notifies the Super Admin primary/recovery addresses and both guardians. The recovery path remains unavailable until two new Owners are configured.

When both the Super Admin password and offline recovery key are lost:

```bash
php /home/CPANEL_USER/talyvane-app/bin/manage-super-admin-break-glass.php recover
```

Both configured Owners must authenticate independently using their own password, TOTP and fresh email verification code. The operation rechecks guardian slot assignments, roles, account status, email verification, MFA state, password independence and authenticator-secret independence under database locks. It requires a new strong Super Admin password and a reason. A successful operation rotates the offline recovery key, clears the lost Super Admin MFA factor and recovery codes, increments the session version, invalidates remember tokens and pending challenges, notifies all four addresses, records the event and displays the new key once. Both guardians remain assigned; after the Super Admin signs in and re-enrols MFA, they can continue as the configured custodians.

The native database guards prevent an assigned guardian from being deactivated, losing the Owner role, disabling/deleting their MFA credential, or having the guardian identity/slot mutated while assigned. Clear the assignment through the controlled CLI command before changing those properties. The database foreign key prevents deleting an assigned guardian account. Each guardian email proof is bound to the current active Owner and can be claimed by only one break-glass action; new codes supersede previous challenges. The database stores only the challenge hash and timestamps, not the plaintext email code.

Set `TALYVANE_CONFIG` to the exact private `config/app.php` path if the cPanel account has more than one Talyvane installation. The script validates that the config resides below the account's private `.talyvane/talyvane/` directory and has owner-only permissions. The script requires an interactive terminal with `stty`; if safe hidden input is unavailable, it refuses to proceed. Never run these scripts through a browser, cron, web shell or a captured CI terminal.

**Native dual-control boundary:** the configured workflow is 2-of-2, not 2-of-3. Loss of either guardian prevents recovery until the Super Admin can authenticate and clear/reconfigure the assignment. The software cannot prove that two Owner accounts are controlled by two different humans. The deployment owner must designate independent custodians, prohibit credential sharing, verify identities out of band and ensure no single person controls both mailboxes. This is not independent identity proofing or a NIST certification.

## Operational requirements

- SMTP must deliver to both verified addresses.
- Keep the offline key separate from the server and application database.
- Back up the database and protect backup access.
- Review recovery audit events after every enrollment or recovery.
- Treat unexpected recovery notifications as security incidents.
- Rotate the offline key after every successful recovery.
- Do not claim NIST conformance without a full independent assessment.
