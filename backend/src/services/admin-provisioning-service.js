const bcrypt = require('bcrypt');
const db = require('../config/db');
const {
  adminApplicationApproverEmail,
  firstAdminEmail,
} = require('../config/env');

const AUTHORIZATION_TTL_MINUTES = 15;
const PASSWORD_MIN_LENGTH = 8;
const PASSWORD_MAX_BYTES = 72;

function createError(message, code) {
  const error = new Error(message);
  error.code = code;
  return error;
}

function validateTargetEmail(targetEmail) {
  if (targetEmail !== adminApplicationApproverEmail) {
    throw createError('The provisioning target is not authorized.', 'ADMIN_PROVISIONING_INVALID_TARGET');
  }
}

function validatePassword(password) {
  if (
    typeof password !== 'string' ||
    password.length < PASSWORD_MIN_LENGTH ||
    Buffer.byteLength(password, 'utf8') > PASSWORD_MAX_BYTES
  ) {
    throw createError('The password does not meet the requirements.', 'ADMIN_PROVISIONING_INVALID_PASSWORD');
  }
}

async function lockProvisioningState(connection) {
  const [rows] = await connection.query(
    `SELECT target_email, status, authorized_by_user_id, expires_at, consumed_at,
            account_user_id,
            (expires_at IS NOT NULL AND expires_at <= CURRENT_TIMESTAMP) AS is_expired
     FROM admin_provisioning_state
     WHERE target_email = ?
     FOR UPDATE`,
    [adminApplicationApproverEmail],
  );
  return rows[0] || null;
}

async function accountExists(connection) {
  const [rows] = await connection.query(
    'SELECT id FROM users WHERE email = ? LIMIT 1 FOR UPDATE',
    [adminApplicationApproverEmail],
  );
  return rows.length > 0;
}

async function recordAudit(connection, action, actorUserId, accountUserId = null) {
  await connection.query(
    `INSERT INTO admin_provisioning_audit
       (target_email, action, actor_user_id, account_user_id)
     VALUES (?, ?, ?, ?)`,
    [adminApplicationApproverEmail, action, actorUserId, accountUserId],
  );
}

async function authorizeProvisioning({ adminUserId, targetEmail, currentPassword }) {
  validateTargetEmail(targetEmail);
  if (!firstAdminEmail) {
    throw createError(
      'The configured First Admin is unavailable.',
      'ADMIN_PROVISIONING_AUTHORIZER_UNAVAILABLE',
    );
  }
  if (
    typeof currentPassword !== 'string' ||
    Buffer.byteLength(currentPassword, 'utf8') < 1 ||
    Buffer.byteLength(currentPassword, 'utf8') > PASSWORD_MAX_BYTES
  ) {
    return { outcome: 'unauthorized' };
  }

  let connection;
  let transactionStarted = false;
  try {
    connection = await db.getConnection();
    await connection.beginTransaction();
    transactionStarted = true;

    const [adminRows] = await connection.query(
      `SELECT id, email, password_hash
       FROM users
       WHERE id = ? AND email = ? AND role = 'admin' AND is_active = TRUE
       LIMIT 1
       FOR UPDATE`,
      [adminUserId, firstAdminEmail],
    );
    const admin = adminRows[0];
    if (
      !admin ||
      admin.email.trim().toLowerCase() !== firstAdminEmail ||
      !(await bcrypt.compare(currentPassword, admin.password_hash))
    ) {
      await connection.rollback();
      transactionStarted = false;
      return { outcome: 'unauthorized' };
    }

    if (await accountExists(connection)) {
      await connection.rollback();
      transactionStarted = false;
      return { outcome: 'account_exists' };
    }

    const state = await lockProvisioningState(connection);
    if (!state) {
      throw createError(
        'The Admin provisioning migration has not been applied.',
        'ADMIN_PROVISIONING_STATE_UNAVAILABLE',
      );
    }
    if (state.status === 'consumed' || state.account_user_id) {
      await connection.rollback();
      transactionStarted = false;
      return { outcome: 'account_exists' };
    }
    if (state.status === 'authorized' && Number(state.is_expired) !== 1) {
      await connection.rollback();
      transactionStarted = false;
      return { outcome: 'already_authorized' };
    }
    if (state.status === 'authorized' && Number(state.is_expired) === 1) {
      await recordAudit(connection, 'expired', state.authorized_by_user_id);
      await connection.query(
        `UPDATE admin_provisioning_state
         SET status = 'expired'
         WHERE target_email = ? AND status = 'authorized'`,
        [adminApplicationApproverEmail],
      );
    }

    const [authorizationResult] = await connection.query(
      `UPDATE admin_provisioning_state
       SET status = 'authorized',
           authorized_by_user_id = ?,
           authorized_at = CURRENT_TIMESTAMP,
           expires_at = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ${AUTHORIZATION_TTL_MINUTES} MINUTE),
           consumed_at = NULL,
           account_user_id = NULL
       WHERE target_email = ?
         AND status IN ('not_authorized', 'expired')`,
      [admin.id, adminApplicationApproverEmail],
    );
    if (authorizationResult.affectedRows !== 1) {
      throw createError(
        'The Admin provisioning authorization could not be recorded.',
        'ADMIN_PROVISIONING_AUTHORIZATION_FAILED',
      );
    }
    await recordAudit(connection, 'authorized', admin.id);
    await connection.commit();
    transactionStarted = false;
    return { outcome: 'authorized', expiresInMinutes: AUTHORIZATION_TTL_MINUTES };
  } catch (error) {
    if (transactionStarted) {
      try {
        await connection.rollback();
      } catch (rollbackError) {
        console.error(`Admin provisioning authorization rollback failed: ${rollbackError.code || rollbackError.name}`);
      }
    }
    throw error;
  } finally {
    if (connection) {
      connection.release();
    }
  }
}

async function getProvisioningStatus() {
  const [rows] = await db.query(
    `SELECT status,
            (expires_at IS NOT NULL AND expires_at <= CURRENT_TIMESTAMP) AS is_expired
     FROM admin_provisioning_state
     WHERE target_email = ?
     LIMIT 1`,
    [adminApplicationApproverEmail],
  );
  const state = rows[0];
  return {
    available: Boolean(
      state &&
      state.status === 'authorized' &&
      Number(state.is_expired) !== 1,
    ),
  };
}

async function completeProvisioning({ fullName, password }) {
  const normalizedName = typeof fullName === 'string' ? fullName.trim() : '';
  if (!normalizedName || normalizedName.length > 100) {
    throw createError('A valid full name is required.', 'ADMIN_PROVISIONING_INVALID_NAME');
  }
  validatePassword(password);

  const passwordHash = await bcrypt.hash(password, 10);
  let connection;
  let transactionStarted = false;
  try {
    connection = await db.getConnection();
    await connection.beginTransaction();
    transactionStarted = true;

    const state = await lockProvisioningState(connection);
    if (!state || state.status !== 'authorized' || Number(state.is_expired) === 1) {
      await connection.rollback();
      transactionStarted = false;
      return { outcome: 'unavailable' };
    }
    if (await accountExists(connection)) {
      await connection.rollback();
      transactionStarted = false;
      return { outcome: 'account_exists' };
    }

    const [insertResult] = await connection.query(
      `INSERT INTO users
         (full_name, email, phone, password_hash, role, is_active)
       VALUES (?, ?, NULL, ?, 'admin', TRUE)`,
      [normalizedName, adminApplicationApproverEmail, passwordHash],
    );
    const accountUserId = insertResult.insertId;
    if (!Number.isSafeInteger(Number(accountUserId)) || Number(accountUserId) < 1) {
      throw createError(
        'The Admin account could not be recorded.',
        'ADMIN_PROVISIONING_ACCOUNT_INSERT_FAILED',
      );
    }

    const [consumeResult] = await connection.query(
      `UPDATE admin_provisioning_state
       SET status = 'consumed',
           consumed_at = CURRENT_TIMESTAMP,
           account_user_id = ?
       WHERE target_email = ?
         AND status = 'authorized'
         AND expires_at > CURRENT_TIMESTAMP`,
      [accountUserId, adminApplicationApproverEmail],
    );
    if (consumeResult.affectedRows !== 1) {
      throw createError(
        'The Admin provisioning authorization could not be consumed.',
        'ADMIN_PROVISIONING_CONSUMPTION_FAILED',
      );
    }

    await recordAudit(connection, 'completed', accountUserId, accountUserId);
    await connection.commit();
    transactionStarted = false;
    return { outcome: 'created' };
  } catch (error) {
    if (transactionStarted) {
      try {
        await connection.rollback();
      } catch (rollbackError) {
        console.error(`Admin provisioning completion rollback failed: ${rollbackError.code || rollbackError.name}`);
      }
    }
    if (error.code === 'ER_DUP_ENTRY') {
      return { outcome: 'account_exists' };
    }
    throw error;
  } finally {
    if (connection) {
      connection.release();
    }
  }
}

module.exports = {
  authorizeProvisioning,
  getProvisioningStatus,
  completeProvisioning,
  AUTHORIZATION_TTL_MINUTES,
};
