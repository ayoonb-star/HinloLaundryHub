USE `labadahub`;

-- Additive state and audit records for the one-time authorized approver setup.
CREATE TABLE admin_provisioning_state (
  target_email VARCHAR(100) NOT NULL,
  status ENUM('not_authorized', 'authorized', 'expired', 'consumed')
    NOT NULL DEFAULT 'not_authorized',
  authorized_by_user_id BIGINT UNSIGNED NULL,
  authorized_at DATETIME NULL,
  expires_at DATETIME NULL,
  consumed_at DATETIME NULL,
  account_user_id BIGINT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (target_email),
  UNIQUE KEY uq_admin_provisioning_account (account_user_id),
  CONSTRAINT fk_admin_provisioning_authorizer
    FOREIGN KEY (authorized_by_user_id) REFERENCES users (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT fk_admin_provisioning_account
    FOREIGN KEY (account_user_id) REFERENCES users (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT chk_admin_provisioning_state
    CHECK (
      (status = 'not_authorized'
        AND authorized_by_user_id IS NULL
        AND authorized_at IS NULL
        AND expires_at IS NULL
        AND consumed_at IS NULL
        AND account_user_id IS NULL)
      OR (status = 'authorized'
        AND authorized_by_user_id IS NOT NULL
        AND authorized_at IS NOT NULL
        AND expires_at IS NOT NULL
        AND consumed_at IS NULL
        AND account_user_id IS NULL)
      OR (status = 'consumed'
        AND authorized_by_user_id IS NOT NULL
        AND authorized_at IS NOT NULL
        AND expires_at IS NOT NULL
        AND consumed_at IS NOT NULL
        AND account_user_id IS NOT NULL)
      OR (status = 'expired'
        AND authorized_by_user_id IS NOT NULL
        AND authorized_at IS NOT NULL
        AND expires_at IS NOT NULL
        AND consumed_at IS NULL
        AND account_user_id IS NULL)
    )
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE admin_provisioning_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  target_email VARCHAR(100) NOT NULL,
  action ENUM('authorized', 'expired', 'completed') NOT NULL,
  actor_user_id BIGINT UNSIGNED NULL,
  account_user_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_admin_provisioning_audit_target_created (target_email, created_at),
  CONSTRAINT fk_admin_provisioning_audit_target
    FOREIGN KEY (target_email) REFERENCES admin_provisioning_state (target_email)
    ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT fk_admin_provisioning_audit_actor
    FOREIGN KEY (actor_user_id) REFERENCES users (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT fk_admin_provisioning_audit_account
    FOREIGN KEY (account_user_id) REFERENCES users (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

INSERT INTO admin_provisioning_state (target_email)
VALUES ('labadahub7@gmail.com');
