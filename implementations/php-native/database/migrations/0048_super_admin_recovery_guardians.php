<?php
declare(strict_types=1);

/**
 * Migration 0048 — two-owner recovery governance.
 * Two distinct, immutable Owner guardians for deployment Super Admin break-glass recovery.
 * Assigned Owners cannot be deactivated or stripped of the Owner role until the assignment is cleared.
 */
return [
"CREATE TABLE IF NOT EXISTS super_admin_recovery_guardians (
    id CHAR(36) NOT NULL PRIMARY KEY,
    slot TINYINT UNSIGNED NOT NULL,
    user_id CHAR(36) NOT NULL,
    enrolled_at DATETIME NOT NULL,
    last_used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY super_admin_guardian_slot_unique (slot),
    UNIQUE KEY super_admin_guardian_user_unique (user_id),
    CONSTRAINT super_admin_guardian_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
"CREATE TRIGGER super_admin_guardians_reject_deactivation
 BEFORE UPDATE ON users
 FOR EACH ROW
 BEGIN
   IF NEW.status <> 'active' AND EXISTS (
     SELECT 1 FROM super_admin_recovery_guardians WHERE user_id = OLD.id
   ) THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Assigned break-glass guardian cannot be deactivated';
   END IF;
 END",
"CREATE TRIGGER super_admin_guardians_reject_owner_role_delete
 BEFORE DELETE ON user_roles
 FOR EACH ROW
 BEGIN
   IF OLD.role_key = 'owner' AND EXISTS (
     SELECT 1 FROM super_admin_recovery_guardians WHERE user_id = OLD.user_id
   ) THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Assigned break-glass guardian cannot lose the Owner role';
   END IF;
 END",
"CREATE TRIGGER super_admin_guardians_reject_owner_role_change
 BEFORE UPDATE ON user_roles
 FOR EACH ROW
 BEGIN
   IF OLD.role_key = 'owner' AND NEW.role_key <> 'owner' AND EXISTS (
     SELECT 1 FROM super_admin_recovery_guardians WHERE user_id = OLD.user_id
   ) THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Assigned break-glass guardian cannot lose the Owner role';
   END IF;
 END",
"CREATE TRIGGER super_admin_guardians_reject_identity_change
 BEFORE UPDATE ON super_admin_recovery_guardians
 FOR EACH ROW
 BEGIN
   IF OLD.slot <> NEW.slot OR OLD.user_id <> NEW.user_id OR OLD.enrolled_at <> NEW.enrolled_at THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Break-glass guardian assignments are immutable';
   END IF;
 END",
"CREATE TRIGGER super_admin_guardians_reject_mfa_disable
 BEFORE UPDATE ON admin_mfa_credentials
 FOR EACH ROW
 BEGIN
   IF NEW.enabled_at IS NULL AND OLD.enabled_at IS NOT NULL AND EXISTS (
     SELECT 1 FROM super_admin_recovery_guardians WHERE user_id = OLD.user_id
   ) THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Assigned break-glass guardian must retain enrolled MFA';
   END IF;
 END",
"CREATE TRIGGER super_admin_guardians_reject_mfa_delete
 BEFORE DELETE ON admin_mfa_credentials
 FOR EACH ROW
 BEGIN
   IF EXISTS (
     SELECT 1 FROM super_admin_recovery_guardians WHERE user_id = OLD.user_id
   ) THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Assigned break-glass guardian must retain enrolled MFA';
   END IF;
 END"
];
