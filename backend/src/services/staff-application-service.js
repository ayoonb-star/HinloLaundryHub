const db = require('../config/db');
const emailService = require('./email-service');

async function submitStaffApplication({ fullName, email }) {
  let applicationId;
  try {
    const [result] = await db.query(
      `INSERT INTO staff_applications
         (full_name, email, requested_role, status, approver_notification_status)
       VALUES (?, ?, 'staff', 'pending_approval', 'pending')`,
      [fullName, email],
    );
    applicationId = result.insertId;
  } catch (error) {
    if (error.code === 'ER_DUP_ENTRY') {
      const [rows] = await db.query(
        `SELECT approver_notification_status
         FROM staff_applications
         WHERE active_email = ?
         LIMIT 1`,
        [email],
      );
      if (rows[0] && rows[0].approver_notification_status === 'failed') {
        return { outcome: 'notification_failed' };
      }
      if (rows[0]) {
        return { outcome: 'already_active' };
      }
    }
    throw error;
  }

  const application = {
    id: applicationId,
    fullName,
    email,
    requestedRole: 'staff',
  };
  try {
    await emailService.sendStaffApplicationNotification(application);
  } catch {
    const [updateResult] = await db.query(
      `UPDATE staff_applications
       SET approver_notification_status = 'failed'
       WHERE id = ? AND status = 'pending_approval'`,
      [applicationId],
    );
    if (updateResult.affectedRows !== 1) {
      const error = new Error('Staff application notification failure could not be recorded.');
      error.code = 'STAFF_APPLICATION_NOTIFICATION_UPDATE_FAILED';
      throw error;
    }
    return { outcome: 'notification_failed' };
  }

  const [updateResult] = await db.query(
    `UPDATE staff_applications
     SET approver_notification_status = 'sent',
         approver_notification_sent_at = CURRENT_TIMESTAMP
     WHERE id = ? AND status = 'pending_approval'`,
    [applicationId],
  );
  if (updateResult.affectedRows !== 1) {
    const error = new Error('Staff application notification status could not be recorded.');
    error.code = 'STAFF_APPLICATION_NOTIFICATION_UPDATE_FAILED';
    throw error;
  }

  return { outcome: 'submitted' };
}

module.exports = {
  submitStaffApplication,
};
