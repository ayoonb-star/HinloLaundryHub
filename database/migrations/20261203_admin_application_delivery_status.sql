USE `labadahub`;

-- Track applicant notification delivery without changing existing application states.
ALTER TABLE admin_applications
  ADD COLUMN verification_delivery_status
    ENUM('not_sent', 'pending', 'sent', 'unknown')
    NOT NULL DEFAULT 'unknown'
    AFTER verification_last_sent_at;

ALTER TABLE admin_applications
  ADD COLUMN rejection_notification_status
    ENUM('not_sent', 'pending', 'sent', 'unknown')
    NOT NULL DEFAULT 'unknown'
    AFTER verification_delivery_status;
