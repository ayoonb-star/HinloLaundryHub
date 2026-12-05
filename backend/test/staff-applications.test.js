const { after, before, beforeEach, test } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const http = require('node:http');
const nodemailer = require('nodemailer');

process.env.JWT_SECRET = crypto.randomBytes(32).toString('hex');
process.env.ADMIN_APPLICATION_APPROVER_EMAIL = 'labadahub7@gmail.com';
process.env.GOOGLE_OAUTH_CLIENT_ID = 'staff-application-test-client.apps.example';
process.env.GOOGLE_OAUTH_CLIENT_SECRET = 'staff-application-test-client-secret';
process.env.ADMIN_APPLICATION_SECURITY_SECRET = crypto.randomBytes(32).toString('hex');
process.env.PUBLIC_API_BASE_URL = 'https://api.example.test';
process.env.APPROVAL_DASHBOARD_OAUTH_REDIRECT_URI =
  'https://api.example.test/approval/oauth/callback';
process.env.GOOGLE_OAUTH_REDIRECT_URI =
  'https://api.example.test/api/v1/auth/admin-applications/oauth/callback';
process.env.SMTP_HOST = 'smtp.example.test';
process.env.SMTP_USER = 'smtp-user-placeholder';
process.env.SMTP_PASS = 'smtp-password-placeholder';
process.env.SMTP_FROM = 'LabadaHub <smtp-user-placeholder@example.test>';

const app = require('../src/app');
const db = require('../src/config/db');
const originalQuery = db.query;
const originalCreateTransport = nodemailer.createTransport;
const applications = [];
let nextId = 1;
let sentMessages = [];
let sendFailure;
let server;
let baseUrl;

async function withCapturedConsole(method, action) {
  const original = console[method];
  const entries = [];
  console[method] = (...args) => entries.push(args);
  try {
    await action();
  } finally {
    console[method] = original;
  }
  return entries;
}

before(async () => {
  db.query = async (sql, values) => {
    const statement = sql.replace(/\s+/g, ' ').trim().toLowerCase();
    if (statement.startsWith('insert into staff_applications')) {
      const email = values[1];
      const existingApplication = applications.find((application) =>
        application.email === email &&
        ['pending_approval', 'approved'].includes(application.status),
      );
      if (existingApplication) {
        const error = new Error('Duplicate staff application.');
        error.code = 'ER_DUP_ENTRY';
        throw error;
      }
      const application = {
        id: nextId++,
        fullName: values[0],
        email,
        requestedRole: 'staff',
        status: 'pending_approval',
        approverNotificationStatus: 'pending',
      };
      applications.push(application);
      return [{ insertId: application.id, affectedRows: 1 }, []];
    }

    if (statement.startsWith('select approver_notification_status')) {
      const application = applications.find((item) =>
        item.email === values[0] &&
        ['pending_approval', 'approved'].includes(item.status),
      );
      return [application ? [{
        approver_notification_status: application.approverNotificationStatus,
      }] : [], []];
    }

    if (statement.startsWith('update staff_applications')) {
      const application = applications.find((item) => item.id === Number(values[0]));
      if (!application || application.status !== 'pending_approval') {
        return [{ affectedRows: 0 }, []];
      }
      application.approverNotificationStatus = statement.includes("= 'sent'")
        ? 'sent'
        : 'failed';
      return [{ affectedRows: 1 }, []];
    }

    throw new Error(`Unexpected database query: ${statement}`);
  };
  server = http.createServer(app);
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  baseUrl = `http://127.0.0.1:${server.address().port}`;
});

beforeEach(() => {
  applications.length = 0;
  nextId = 1;
  sentMessages = [];
  sendFailure = null;
  nodemailer.createTransport = () => ({
    async sendMail(message) {
      sentMessages.push(message);
      if (sendFailure) {
        throw sendFailure;
      }
      return {
        messageId: '<staff-application-test@example.test>',
        accepted: [message.to],
        rejected: [],
      };
    },
  });
});

after(async () => {
  db.query = originalQuery;
  nodemailer.createTransport = originalCreateTransport;
  if (server && server.listening) {
    await new Promise((resolve, reject) => {
      server.close((error) => error ? reject(error) : resolve());
    });
  }
});

async function submit(body) {
  const response = await fetch(`${baseUrl}/api/v1/staff-applications`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });
  return { response, body: await response.json() };
}

test('renders a same-origin Staff application form without changing mobile routes', async () => {
  const response = await fetch(`${baseUrl}/staff/apply`);
  const html = await response.text();

  assert.equal(response.status, 200);
  assert.match(html, /Staff application/);
  assert.match(html, /name="full_name"/);
  assert.match(html, /name="email"/);
  assert.match(html, /fetch\('\/api\/v1\/staff-applications'/);
  assert.equal(response.headers.get('x-frame-options'), 'DENY');
  assert.match(response.headers.get('content-security-policy'), /frame-ancestors 'none'/);
});

test('stores a pending Staff application and notifies only the authorized approver', async () => {
  const { response, body } = await submit({
    full_name: 'Staff Applicant',
    email: 'STAFF.APPLICANT@example.com',
  });

  assert.equal(response.status, 202);
  assert.match(body.message, /received for review/);
  assert.deepEqual(applications, [{
    id: 1,
    fullName: 'Staff Applicant',
    email: 'staff.applicant@example.com',
    requestedRole: 'staff',
    status: 'pending_approval',
    approverNotificationStatus: 'sent',
  }]);
  assert.equal(sentMessages.length, 1);
  assert.equal(sentMessages[0].to, 'labadahub7@gmail.com');
  assert.match(sentMessages[0].text, /Requested role: staff/);
  assert.match(sentMessages[0].text, /Status: pending approval/);
  assert.match(sentMessages[0].html, /href="https:\/\/api\.example\.test\/approval"/);
  assert.doesNotMatch(sentMessages[0].html, /APPROVE|DECLINE|decision\/|token=/);
  assert.doesNotMatch(JSON.stringify(applications[0]), /password|hash|token|code/i);
});

test('rejects invalid or extra application fields without storing an application', async () => {
  const invalidEmail = await submit({
    full_name: 'Staff Applicant',
    email: 'not-an-email',
  });
  const extraCredential = await submit({
    full_name: 'Staff Applicant',
    email: 'staff@example.com',
    password: 'must-not-be-accepted',
  });

  assert.equal(invalidEmail.response.status, 400);
  assert.equal(extraCredential.response.status, 400);
  assert.equal(applications.length, 0);
  assert.equal(sentMessages.length, 0);
});

test('does not create duplicate active applications or send duplicate notifications', async () => {
  const first = await submit({
    full_name: 'Staff Applicant',
    email: 'staff@example.com',
  });
  const second = await submit({
    full_name: 'Staff Applicant',
    email: 'staff@example.com',
  });

  assert.equal(first.response.status, 202);
  assert.equal(second.response.status, 202);
  assert.equal(applications.length, 1);
  assert.equal(sentMessages.length, 1);
});

test('records approver notification failure without exposing SMTP details', async () => {
  const privateValues = [
    process.env.SMTP_PASS,
    'ApprovalTokenSecret',
    'ApplicantPasswordSecret',
  ];
  sendFailure = Object.assign(new Error(privateValues.join(' ')), {
    code: 'EAUTH',
    command: 'AUTH PLAIN',
    responseCode: 535,
    response: privateValues.join(' '),
  });

  let result;
  const errorLogs = await withCapturedConsole('error', async () => {
    result = await submit({
      full_name: 'Staff Applicant',
      email: 'staff@example.com',
    });
  });
  const logText = JSON.stringify(errorLogs);

  assert.equal(result.response.status, 503);
  assert.match(result.body.message, /application was recorded/i);
  assert.equal(applications.length, 1);
  assert.equal(applications[0].approverNotificationStatus, 'failed');
  const retry = await submit({
    full_name: 'Staff Applicant',
    email: 'staff@example.com',
  });
  assert.equal(retry.response.status, 503);
  assert.match(retry.body.message, /authorized approver could not be notified/i);
  assert.equal(sentMessages.length, 1);
  for (const value of privateValues) {
    assert.equal(result.body.message.includes(value), false);
    assert.equal(retry.body.message.includes(value), false);
    assert.equal(logText.includes(value), false);
  }
});
