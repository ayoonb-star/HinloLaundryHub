const db = require('../config/db');
const emailService = require('./email-service');
const {
  generateVerificationCode,
  formatVerificationCode,
  verificationCodeDigest,
} = require('../utils/verification-code');

const VERIFICATION_CODE_TTL_MINUTES = 15;
const VERIFICATION_DEADLINE_HOURS = 24;

function isTrue(value) {
  return Number(value) === 1;
}

function validateDecision(decision) {
  if (decision !== 'approve' && decision !== 'reject') {
    throw new TypeError('Admin application decision must be approve or reject.');
  }
}

function getApplicationId(value) {
  const applicationId = String(value);
  if (!/^[1-9]\d*$/.test(applicationId) || !Number.isSafeInteger(Number(applicationId))) {
    throw new TypeError('Admin application ID must be a positive safe integer.');
  }
  return Number(applicationId);
}

function getApprovalTokenHash(value) {
  if (typeof value !== 'string' || !/^[A-Fa-f0-9]{64}$/.test(value)) {
    throw new TypeError('Admin application approval token hash is invalid.');
  }
  return value;
}

async function findPendingApplication(connection, lookup) {
  const whereClause = lookup.type === 'applicationId'
    ? 'id = ? AND status = \'pending_approval\''
    : 'approval_token_hash = ? AND status = \'pending_approval\'';
  const [rows] = await connection.query(
    `SELECT id, full_name, email,
            (approval_expires_at <= CURRENT_TIMESTAMP) AS is_expired
     FROM admin_applications
     WHERE ${whereClause}
     FOR UPDATE`,
    [lookup.value],
  );
  return rows[0] || null;
}

async function decidePendingApplication(lookup, decision) {
  validateDecision(decision);
  const verificationCode = decision === 'approve' ? generateVerificationCode() : null;
  const verificationCodeHash = verificationCode
    ? verificationCodeDigest(verificationCode)
    : null;
  let connection;
  let transactionStarted = false;

  try {
    connection = await db.getConnection();
    await connection.beginTransaction();
    transactionStarted = true;
    const application = await findPendingApplication(connection, lookup);
    if (!application) {
      await connection.rollback();
      transactionStarted = false;
      return { outcome: 'unavailable' };
    }
    if (isTrue(application.is_expired)) {
      await connection.query(
        `UPDATE admin_applications
         SET status = 'expired',
             password_hash = NULL,
             approval_token_hash = NULL,
             approval_expires_at = NULL
         WHERE id = ? AND status = 'pending_approval'`,
        [application.id],
      );
      await connection.commit();
      transactionStarted = false;
      return { outcome: 'unavailable' };
    }

    if (decision === 'approve') {
      const [decisionResult] = await connection.query(
        `UPDATE admin_applications
         SET status = 'pending_verification',
             approval_token_hash = NULL,
             approval_expires_at = NULL,
             approved_at = CURRENT_TIMESTAMP,
             verification_code_hash = ?,
             verification_delivery_status = 'pending',
             verification_expires_at =
               DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ${VERIFICATION_CODE_TTL_MINUTES} MINUTE),
             verification_deadline_at =
               DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ${VERIFICATION_DEADLINE_HOURS} HOUR),
             verification_failed_attempts = 0,
             verification_resend_count = 0,
             verification_last_sent_at = CURRENT_TIMESTAMP
         WHERE id = ? AND status = 'pending_approval'`,
        [verificationCodeHash, application.id],
      );
      if (decisionResult.affectedRows !== 1) {
        const error = new Error('Admin application approval could not be recorded.');
        error.code = 'ADMIN_APPLICATION_DECISION_UPDATE_FAILED';
        throw error;
      }
    } else {
      const [decisionResult] = await connection.query(
        `UPDATE admin_applications
         SET status = 'rejected',
             password_hash = NULL,
             approval_token_hash = NULL,
             approval_expires_at = NULL,
             rejection_notification_status = 'pending',
             rejected_at = CURRENT_TIMESTAMP
         WHERE id = ? AND status = 'pending_approval'`,
        [application.id],
      );
      if (decisionResult.affectedRows !== 1) {
        const error = new Error('Admin application rejection could not be recorded.');
        error.code = 'ADMIN_APPLICATION_DECISION_UPDATE_FAILED';
        throw error;
      }
    }
    await connection.commit();
    transactionStarted = false;

    try {
      if (decision === 'approve') {
        await emailService.sendAdminApplicationVerification(
          application.email,
          formatVerificationCode(verificationCode),
          VERIFICATION_CODE_TTL_MINUTES,
        );
      } else {
        await emailService.sendAdminApplicationRejection(application.email);
      }
    } catch {
      if (decision === 'approve') {
        const [clearResult] = await db.query(
          `UPDATE admin_applications
           SET verification_code_hash = NULL,
               verification_expires_at = NULL,
               verification_delivery_status = 'unknown'
           WHERE id = ? AND verification_code_hash = ? AND status = 'pending_verification'`,
          [application.id, verificationCodeHash],
        );
        if (clearResult.affectedRows !== 1) {
          const clearError = new Error('Undelivered Admin verification code could not be invalidated.');
          clearError.code = 'ADMIN_VERIFICATION_INVALIDATION_FAILED';
          throw clearError;
        }
      } else {
        const [statusResult] = await db.query(
          `UPDATE admin_applications
           SET rejection_notification_status = 'unknown'
           WHERE id = ? AND status = 'rejected'
             AND rejection_notification_status = 'pending'`,
          [application.id],
        );
        if (statusResult.affectedRows !== 1) {
          const statusError = new Error('Undelivered Admin rejection status could not be recorded.');
          statusError.code = 'ADMIN_REJECTION_DELIVERY_UPDATE_FAILED';
          throw statusError;
        }
      }
      return { outcome: 'recorded', notificationSent: false };
    }

    const [statusResult] = await db.query(
      decision === 'approve'
        ? `UPDATE admin_applications
           SET verification_delivery_status = 'sent'
           WHERE id = ? AND status = 'pending_verification'
             AND verification_delivery_status = 'pending'`
        : `UPDATE admin_applications
           SET rejection_notification_status = 'sent'
           WHERE id = ? AND status = 'rejected'
             AND rejection_notification_status = 'pending'`,
      [application.id],
    );
    if (statusResult.affectedRows !== 1) {
      const statusError = new Error('Admin application notification status could not be recorded.');
      statusError.code = 'ADMIN_APPLICATION_DELIVERY_UPDATE_FAILED';
      throw statusError;
    }

    return { outcome: 'recorded', notificationSent: true };
  } catch (error) {
    if (transactionStarted) {
      try {
        await connection.rollback();
      } catch (rollbackError) {
        console.error(`Admin application decision rollback failed: ${rollbackError.code || rollbackError.name}`);
      }
    }
    throw error;
  } finally {
    if (connection) {
      connection.release();
    }
  }
}

function decideAdminApplicationById(applicationId, decision) {
  return decidePendingApplication({
    type: 'applicationId',
    value: getApplicationId(applicationId),
  }, decision);
}

function decideAdminApplicationByApprovalTokenHash(approvalTokenHash, decision) {
  return decidePendingApplication({
    type: 'approvalTokenHash',
    value: getApprovalTokenHash(approvalTokenHash),
  }, decision);
}

module.exports = {
  VERIFICATION_CODE_TTL_MINUTES,
  decideAdminApplicationById,
  decideAdminApplicationByApprovalTokenHash,
};
