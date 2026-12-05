const { after, before, beforeEach, test } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const nodemailer = require('nodemailer');

process.env.ADMIN_APPLICATION_APPROVER_EMAIL = 'labadahub7@gmail.com';
process.env.PUBLIC_API_BASE_URL = 'https://api.example.test';
process.env.APPROVAL_DASHBOARD_OAUTH_REDIRECT_URI =
  'https://api.example.test/approval/oauth/callback';
process.env.GOOGLE_OAUTH_REDIRECT_URI =
  'https://api.example.test/api/v1/auth/admin-applications/oauth/callback';
process.env.SMTP_HOST = 'smtp.example.test';
process.env.SMTP_USER = 'smtp-user-placeholder';
process.env.SMTP_PASS = 'smtp-password-placeholder';
process.env.SMTP_FROM = 'LabadaHub <smtp-user-placeholder@example.test>';

const db = require('../src/config/db');
const emailService = require('../src/services/email-service');
const {
  decideStaffApplicationById,
} = require('../src/services/staff-application-review-service');
const {
  STAFF_INVITATION_TTL_DAYS,
  staffInvitationDigest,
} = require('../src/services/staff-invitation-security');

const originalGetConnection = db.getConnection;
const originalQuery = db.query;
const originalCreateTransport = nodemailer.createTransport;
let applications;
let users;
let invitations;
let sentMessages;
let events;
let transactionQueue;
let sendFailure;
let failDeliveryStatusUpdate;

function normalizeSql(sql) {
  return sql.replace(/\s+/g, ' ').trim().toLowerCase();
}

function createConnection() {
  return {
    async beginTransaction() {
      const previousTransaction = transactionQueue;
      let releaseTransaction;
      transactionQueue = new Promise((resolve) => {
        releaseTransaction = resolve;
      });
      await previousTransaction;
      this.releaseTransaction = releaseTransaction;
    },
    async commit() {
      events.push('commit');
      if (this.releaseTransaction) {
        this.releaseTransaction();
        this.releaseTransaction = null;
      }
    },
    async rollback() {
      events.push('rollback');
      if (this.releaseTransaction) {
        this.releaseTransaction();
        this.releaseTransaction = null;
      }
    },
    release() {},
    async query(sql, values = []) {
      const statement = normalizeSql(sql);
      if (statement.includes('from staff_applications') && statement.includes('for update')) {
        const application = applications.find((item) =>
          item.id === Number(values[0]) && item.status === 'pending_approval',
        );
        return [application ? [{
          id: application.id,
          full_name: application.fullName,
          email: application.email,
        }] : [], []];
      }

      if (statement.startsWith('select id from users where email = ?')) {
        const approver = users.find((user) =>
          user.email === values[0] &&
          user.role === 'admin' &&
          user.is_active === true,
        );
        return [approver ? [{ id: approver.id }] : [], []];
      }

      if (statement.startsWith('insert into staff_invitations')) {
        const [codeHash, invitedEmail, createdBy] = values;
        const invitation = {
          id: invitations.length + 1,
          codeHash,
          invitedEmail,
          role: 'staff',
          createdBy,
          expiresAt: Date.now() + STAFF_INVITATION_TTL_DAYS * 24 * 60 * 60 * 1000,
        };
        invitations.push(invitation);
        events.push('insert invitation');
        return [{ insertId: invitation.id, affectedRows: 1 }, []];
      }

      if (statement.startsWith('update staff_applications')) {
        const applicationId = statement.includes("set status = 'approved'")
          ? values[2]
          : values[1];
        const application = applications.find((item) => item.id === Number(applicationId));
        if (!application || application.status !== 'pending_approval') {
          return [{ affectedRows: 0 }, []];
        }
        if (statement.includes("set status = 'approved'")) {
          application.status = 'approved';
          application.approvedByEmail = values[0];
          application.invitationDeliveryStatus = 'pending';
          application.staffInvitationId = values[1];
          events.push('approve application');
        } else if (statement.includes("set status = 'rejected'")) {
          application.status = 'rejected';
          application.rejectedByEmail = values[0];
          application.rejectionNotificationStatus = 'pending';
          events.push('decline application');
        }
        return [{ affectedRows: 1 }, []];
      }

      throw new Error(`Unexpected transaction query: ${statement}`);
    },
  };
}

before(() => {
  db.getConnection = async () => createConnection();
  db.query = async (sql, values = []) => {
    const statement = normalizeSql(sql);
    if (statement.startsWith('update staff_applications')) {
      if (failDeliveryStatusUpdate) {
        throw Object.assign(new Error('Delivery state update failed.'), {
          code: 'ER_LOCK_WAIT_TIMEOUT',
        });
      }
      const application = applications.find((item) => item.id === Number(values[0]));
      if (!application) {
        return [{ affectedRows: 0 }, []];
      }
      if (statement.includes("set invitation_delivery_status = 'sent'")) {
        if (
          application.status !== 'approved' ||
          application.staffInvitationId !== Number(values[1]) ||
          application.invitationDeliveryStatus !== 'pending'
        ) {
          return [{ affectedRows: 0 }, []];
        }
        application.invitationDeliveryStatus = 'sent';
      } else if (statement.includes("set invitation_delivery_status = 'unknown'")) {
        if (application.invitationDeliveryStatus !== 'pending') {
          return [{ affectedRows: 0 }, []];
        }
        application.invitationDeliveryStatus = 'unknown';
      } else if (statement.includes("set rejection_notification_status = 'sent'")) {
        if (application.rejectionNotificationStatus !== 'pending') {
          return [{ affectedRows: 0 }, []];
        }
        application.rejectionNotificationStatus = 'sent';
      } else if (statement.includes("set rejection_notification_status = 'unknown'")) {
        if (application.rejectionNotificationStatus !== 'pending') {
          return [{ affectedRows: 0 }, []];
        }
        application.rejectionNotificationStatus = 'unknown';
      }
      return [{ affectedRows: 1 }, []];
    }

    throw new Error(`Unexpected post-transaction query: ${statement}`);
  };
});

beforeEach(() => {
  applications = [{
    id: 1,
    fullName: 'Staff Applicant',
    email: 'staff@example.com',
    status: 'pending_approval',
    invitationDeliveryStatus: 'not_sent',
    rejectionNotificationStatus: 'not_sent',
  }];
  users = [{
    id: 42,
    email: 'labadahub7@gmail.com',
    role: 'admin',
    is_active: true,
  }];
  invitations = [];
  sentMessages = [];
  events = [];
  transactionQueue = Promise.resolve();
  sendFailure = null;
  failDeliveryStatusUpdate = false;
  nodemailer.createTransport = () => ({
    async sendMail(message) {
      sentMessages.push(message);
      events.push('send email');
      if (sendFailure) {
        throw sendFailure;
      }
      return {
        messageId: '<staff-review-test@example.test>',
        accepted: [message.to],
        rejected: [],
      };
    },
  });
});

after(() => {
  db.getConnection = originalGetConnection;
  db.query = originalQuery;
  nodemailer.createTransport = originalCreateTransport;
});

test('approval atomically binds a hashed seven-day Staff invitation to the active approver', async () => {
  const infoLogs = [];
  const originalConsoleInfo = console.info;
  console.info = (...args) => infoLogs.push(args);
  let result;
  try {
    result = await decideStaffApplicationById(1, 'approve');
  } finally {
    console.info = originalConsoleInfo;
  }
  const invitationMessage = sentMessages[0];
  const invitationCode = invitationMessage.text.match(/Staff invitation code: (STAFF-[A-F0-9]{12})/)[1];

  assert.deepEqual(result, { outcome: 'recorded', notificationStatus: 'sent' });
  assert.deepEqual(events, [
    'insert invitation',
    'approve application',
    'commit',
    'send email',
  ]);
  assert.equal(applications[0].status, 'approved');
  assert.equal(applications[0].approvedByEmail, 'labadahub7@gmail.com');
  assert.equal(applications[0].invitationDeliveryStatus, 'sent');
  assert.equal(invitations.length, 1);
  assert.equal(invitations[0].codeHash, staffInvitationDigest(invitationCode));
  assert.notEqual(invitations[0].codeHash, invitationCode);
  assert.equal(invitations[0].invitedEmail, applications[0].email);
  assert.equal(invitations[0].role, 'staff');
  assert.equal(invitations[0].createdBy, 42);
  assert.ok(
    Math.abs(
      invitations[0].expiresAt - Date.now() -
      STAFF_INVITATION_TTL_DAYS * 24 * 60 * 60 * 1000,
    ) < 1000,
  );
  assert.equal(users.length, 1);
  assert.equal(invitationMessage.to, applications[0].email);
  assert.match(invitationMessage.text, /can be used once/);
  assert.match(invitationMessage.text, /expires in 7 days/);
  assert.doesNotMatch(invitationMessage.html, /APPROVE|DECLINE/);
  assert.doesNotMatch(JSON.stringify(result), /STAFF-|codeHash|token/i);
  assert.doesNotMatch(JSON.stringify(infoLogs), new RegExp(invitationCode));
});

test('decline records the decision, sends no invitation, and creates no Staff user', async () => {
  const result = await decideStaffApplicationById(1, 'decline');

  assert.deepEqual(result, { outcome: 'recorded', notificationStatus: 'sent' });
  assert.equal(applications[0].status, 'rejected');
  assert.equal(applications[0].rejectionNotificationStatus, 'sent');
  assert.equal(invitations.length, 0);
  assert.equal(users.length, 1);
  assert.equal(sentMessages.length, 1);
  assert.equal(sentMessages[0].to, applications[0].email);
  assert.match(sentMessages[0].text, /was not approved/);
  assert.doesNotMatch(sentMessages[0].text, /invitation code|STAFF-/i);
});

test('fails closed without the configured active Admin approver record', async () => {
  users[0].is_active = false;

  await assert.rejects(
    decideStaffApplicationById(1, 'approve'),
    (error) => error.code === 'STAFF_APPROVER_ADMIN_UNAVAILABLE',
  );

  assert.equal(applications[0].status, 'pending_approval');
  assert.equal(invitations.length, 0);
  assert.equal(sentMessages.length, 0);
});

test('serializes competing approval and decline decisions', async () => {
  const results = await Promise.all([
    decideStaffApplicationById(1, 'approve'),
    decideStaffApplicationById(1, 'decline'),
  ]);

  assert.equal(results.filter((result) => result.outcome === 'recorded').length, 1);
  assert.equal(results.filter((result) => result.outcome === 'unavailable').length, 1);
  assert.equal(applications[0].status, 'approved');
  assert.equal(invitations.length, 1);
  assert.equal(sentMessages.length, 1);
});

test('marks uncertain invitation delivery and prevents replay from resending', async () => {
  sendFailure = Object.assign(new Error('SMTP result may be uncertain.'), {
    code: 'ETIMEDOUT',
    response: 'private SMTP response',
  });
  const errorLogs = [];
  const originalConsoleError = console.error;
  console.error = (...args) => errorLogs.push(args);
  let firstResult;
  try {
    firstResult = await decideStaffApplicationById(1, 'approve');
  } finally {
    console.error = originalConsoleError;
  }
  const retryResult = await decideStaffApplicationById(1, 'approve');

  assert.deepEqual(firstResult, { outcome: 'recorded', notificationStatus: 'unknown' });
  assert.deepEqual(retryResult, { outcome: 'unavailable' });
  assert.equal(applications[0].invitationDeliveryStatus, 'unknown');
  assert.equal(invitations.length, 1);
  assert.equal(sentMessages.length, 1);
  const privateCode = sentMessages[0].text.match(/Staff invitation code: (STAFF-[A-F0-9]{12})/)[1];
  assert.doesNotMatch(JSON.stringify(errorLogs), new RegExp(privateCode));
  assert.doesNotMatch(JSON.stringify(errorLogs), /private SMTP response/);
});

test('leaves delivery pending and blocks replay when SMTP acceptance cannot be recorded', async () => {
  failDeliveryStatusUpdate = true;

  await assert.rejects(
    decideStaffApplicationById(1, 'approve'),
    (error) => error.code === 'ER_LOCK_WAIT_TIMEOUT',
  );
  const retryResult = await decideStaffApplicationById(1, 'approve');

  assert.deepEqual(retryResult, { outcome: 'unavailable' });
  assert.equal(applications[0].status, 'approved');
  assert.equal(applications[0].invitationDeliveryStatus, 'pending');
  assert.equal(invitations.length, 1);
  assert.equal(sentMessages.length, 1);
});

test('marks uncertain decline notification without creating an invitation', async () => {
  sendFailure = Object.assign(new Error('SMTP result may be uncertain.'), {
    code: 'ETIMEDOUT',
  });
  const originalConsoleError = console.error;
  console.error = () => {};
  let result;
  try {
    result = await decideStaffApplicationById(1, 'decline');
  } finally {
    console.error = originalConsoleError;
  }

  assert.deepEqual(result, { outcome: 'recorded', notificationStatus: 'unknown' });
  assert.equal(applications[0].status, 'rejected');
  assert.equal(applications[0].rejectionNotificationStatus, 'unknown');
  assert.equal(invitations.length, 0);
  assert.equal(sentMessages.length, 1);
});

test('rejects invalid decision values and application IDs before acquiring a connection', async () => {
  let connectionRequests = 0;
  const currentGetConnection = db.getConnection;
  db.getConnection = async () => {
    connectionRequests += 1;
    return createConnection();
  };
  try {
    await assert.rejects(decideStaffApplicationById('0', 'approve'), TypeError);
    await assert.rejects(decideStaffApplicationById(1, 'reject'), TypeError);
  } finally {
    db.getConnection = currentGetConnection;
  }
  assert.equal(connectionRequests, 0);
});
