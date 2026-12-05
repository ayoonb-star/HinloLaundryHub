USE `labadahub`;

-- Additive intake and review records for Staff applicants.
CREATE TABLE staff_applications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  full_name VARCHAR(100) NOT NULL,
  email VARCHAR(100) NOT NULL,
  requested_role ENUM('staff') NOT NULL DEFAULT 'staff',
  status ENUM(
    'pending_approval',
    'approved',
    'rejected',
    'expired',
    'completed'
  ) NOT NULL DEFAULT 'pending_approval',
  active_email VARCHAR(100)
    GENERATED ALWAYS AS (
      CASE
        WHEN status IN ('pending_approval', 'approved') THEN email
        ELSE NULL
      END
    ) STORED,
  approver_notification_status ENUM('pending', 'sent', 'failed')
    NOT NULL DEFAULT 'pending',
  approver_notification_sent_at DATETIME NULL,
  approved_by_email VARCHAR(100) NULL,
  approved_at DATETIME NULL,
  rejected_by_email VARCHAR(100) NULL,
  rejected_at DATETIME NULL,
  invitation_delivery_status ENUM('not_sent', 'pending', 'sent', 'unknown', 'failed')
    NOT NULL DEFAULT 'not_sent',
  rejection_notification_status ENUM('not_sent', 'pending', 'sent', 'unknown')
    NOT NULL DEFAULT 'not_sent',
  staff_invitation_id BIGINT UNSIGNED NULL,
  invitation_sent_at DATETIME NULL,
  completed_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_staff_applications_active_email (active_email),
  UNIQUE KEY uq_staff_applications_invitation (staff_invitation_id),
  KEY idx_staff_applications_status_created (status, created_at),
  CONSTRAINT fk_staff_applications_invitation
    FOREIGN KEY (staff_invitation_id) REFERENCES staff_invitations (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT chk_staff_applications_completion
    CHECK (
      (status = 'completed' AND completed_at IS NOT NULL)
      OR (status <> 'completed' AND completed_at IS NULL)
    )
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
