const db = require('../config/db');
const { adminApplicationApproverEmail } = require('../config/env');
const emailService = require('./email-service');
const {
  STAFF_INVITATION_TTL_DAYS,
  generateStaffInvitationCode,
  staffInvitationDigest,
} = require('./staff-invitation-security');

function getApplicationId(value) {
  const applicationId = String(value);
  if (!/^[1-9]\d*$/.test(applicationId) || !Number.isSafeInteger(Number(applicationId))) {
    throw new TypeError('Staff application ID must be a positive safe integer.');
  }
  return Number(applicationId);
}

function validateDecision(decision) {
  if (decision !== 'approve' && decision !== 'decline') {
    throw new TypeError('Staff application decision must be approve or decline.');
  }
}

async function setNotificationStatus(applicationId, invitationId, decision, status) {
  let result;
  if (decision === 'approve' && status === 'sent') {
    [result] = await db.query(
      `UPDATE staff_applications
       SET invitation_delivery_status = 'sent',
           invitation_sent_at = CURRENT_TIMESTAMP
       WHERE id = ? AND status = 'approved'
         AND staff_invitation_id = ? AND invitation_delivery_status = 'pending'`,
      [applicationId, invitationId],
    );
  } else if (decision === 'approve') {
    [result] = await db.query(
      `UPDATE staff_applications
       SET invitation_delivery_status = 'unknown'
       WHERE id = ? AND status = 'approved'
         AND staff_invitation_id = ? AND invitation_delivery_status = 'pending'`,
      [applicationId, invitationId],
    );
  } else if (status === 'sent') {
    [result] = await db.query(
      `UPDATE staff_applications
       SET rejection_notification_status = 'sent'
       WHERE id = ? AND status = 'rejected' AND rejection_notification_status = 'pending'`,
      [applicationId],
    );
  } else {
    [result] = await db.query(
      `UPDATE staff_applications
       SET rejection_notification_status = 'unknown'
       WHERE id = ? AND status = 'rejected' AND rejection_notification_status = 'pending'`,
      [applicationId],
    );
  }

  if (result.affectedRows !== 1) {
    const error = new Error('Staff application notification status could not be recorded.');
    error.code = 'STAFF_APPLICATION_NOTIFICATION_UPDATE_FAILED';
    throw error;
  }
}

async function decideStaffApplicationById(applicationIdValue, decision) {
  validateDecision(decision);
  const applicationId = getApplicationId(applicationIdValue);
  const invitationCode = decision === 'approve' ? generateStaffInvitationCode() : null;
  const invitationCodeHash = invitationCode
    ? staffInvitationDigest(invitationCode)
    : null;
  let connection;
  let transactionStarted = false;
  let application;
  let invitationId = null;

  try {
    connection = await db.getConnection();
    await connection.beginTransaction();
    transactionStarted = true;

    const [applications] = await connection.query(
      `SELECT id, full_name, email
       FROM staff_applications
       WHERE id = ? AND status = 'pending_approval'
       FOR UPDATE`,
      [applicationId],
    );
    application = applications[0];
    if (!application) {
      await connection.rollback();
      transactionStarted = false;
      return { outcome: 'unavailable' };
    }

    const [approvers] = await connection.query(
      `SELECT id
       FROM users
       WHERE email = ? AND role = 'admin' AND is_active = TRUE
       LIMIT 1
       FOR UPDATE`,
      [adminApplicationApproverEmail],
    );
    const approver = approvers[0];
    if (!approver) {
      const error = new Error('The configured Staff application approver has no active Admin account.');
      error.code = 'STAFF_APPROVER_ADMIN_UNAVAILABLE';
      throw error;
    }

    if (decision === 'approve') {
      const [invitationResult] = await connection.query(
        `INSERT INTO staff_invitations
           (code_hash, invited_email, role, created_by, expires_at)
         VALUES (?, ?, 'staff', ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ${STAFF_INVITATION_TTL_DAYS} DAY))`,
        [invitationCodeHash, application.email, approver.id],
      );
      invitationId = invitationResult.insertId;
      if (!Number.isSafeInteger(Number(invitationId)) || Number(invitationId) < 1) {
        const error = new Error('Staff invitation could not be recorded.');
        error.code = 'STAFF_INVITATION_INSERT_FAILED';
        throw error;
      }

      const [updateResult] = await connection.query(
        `UPDATE staff_applications
         SET status = 'approved',
             approved_by_email = ?,
             approved_at = CURRENT_TIMESTAMP,
             invitation_delivery_status = 'pending',
             staff_invitation_id = ?
         WHERE id = ? AND status = 'pending_approval'`,
        [adminApplicationApproverEmail, invitationId, application.id],
      );
      if (updateResult.affectedRows !== 1) {
        const error = new Error('Staff application approval could not be recorded.');
        error.code = 'STAFF_APPLICATION_DECISION_UPDATE_FAILED';
        throw error;
      }
    } else {
      const [updateResult] = await connection.query(
        `UPDATE staff_applications
         SET status = 'rejected',
             rejected_by_email = ?,
             rejected_at = CURRENT_TIMESTAMP,
             rejection_notification_status = 'pending'
         WHERE id = ? AND status = 'pending_approval'`,
        [adminApplicationApproverEmail, application.id],
      );
      if (updateResult.affectedRows !== 1) {
        const error = new Error('Staff application decline could not be recorded.');
        error.code = 'STAFF_APPLICATION_DECISION_UPDATE_FAILED';
        throw error;
      }
    }

    await connection.commit();
    transactionStarted = false;
  } catch (error) {
    if (transactionStarted) {
      try {
        await connection.rollback();
      } catch (rollbackError) {
        console.error(`Staff application decision rollback failed: ${rollbackError.code || rollbackError.name}`);
      }
    }
    throw error;
  } finally {
    if (connection) {
      connection.release();
    }
  }

  try {
    if (decision === 'approve') {
      await emailService.sendStaffApplicationInvitation(
        application.email,
        invitationCode,
        STAFF_INVITATION_TTL_DAYS,
      );
    } else {
      await emailService.sendStaffApplicationRejection(application.email);
    }
  } catch {
    await setNotificationStatus(application.id, invitationId, decision, 'unknown');
    return { outcome: 'recorded', notificationStatus: 'unknown' };
  }

  await setNotificationStatus(application.id, invitationId, decision, 'sent');
  return { outcome: 'recorded', notificationStatus: 'sent' };
}

module.exports = {
  decideStaffApplicationById,
};
