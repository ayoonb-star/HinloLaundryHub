const { after, before, test } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const http = require('node:http');

process.env.JWT_SECRET = crypto.randomBytes(32).toString('hex');
process.env.ADMIN_APPLICATION_APPROVER_EMAIL = 'labadahub7@gmail.com';
process.env.ADMIN_APPLICATION_EMAIL_MODE = 'dashboard';
process.env.PUBLIC_API_BASE_URL = 'https://api.example.test/api/v1';
process.env.GOOGLE_OAUTH_CLIENT_ID = 'dashboard-test-client.apps.googleusercontent.com';
process.env.GOOGLE_OAUTH_CLIENT_SECRET = 'dashboard-test-client-secret';
process.env.GOOGLE_OAUTH_REDIRECT_URI =
  'https://api.example.test/api/v1/auth/admin-applications/oauth/callback';
process.env.APPROVAL_DASHBOARD_OAUTH_REDIRECT_URI =
  'https://api.example.test/approval/oauth/callback';
process.env.ADMIN_APPLICATION_SECURITY_SECRET = crypto.randomBytes(32).toString('hex');
process.env.CORS_ORIGINS = 'https://api.example.test';

const app = require('../src/app');
const db = require('../src/config/db');
const emailService = require('../src/services/email-service');

const originalGetConnection = db.getConnection;
const originalQuery = db.query;
const originalDashboardNotification = emailService.sendAdminApplicationDashboardNotification;
const originalOptionOneNotification = emailService.sendAdminApplicationApprovalRequest;
let server;
let baseUrl;
let insertStatement;
let insertValues;
let dashboardNotifications;
let optionOneNotifications;

function createConnection() {
  return {
    async beginTransaction() {},
    async commit() {},
    async rollback() {},
    release() {},
    async query(sql, values = []) {
      const statement = sql.replace(/\s+/g, ' ').trim().toLowerCase();
      if (statement.startsWith('select id from users where email = ?')) {
        return [[], []];
      }
      if (statement.includes('from admin_applications') && statement.includes('where active_email = ?')) {
        return [[], []];
      }
      if (
        statement.includes('from admin_applications') &&
        statement.includes('where email = ?') &&
        statement.includes('order by id desc')
      ) {
        return [[], []];
      }
      if (statement.startsWith('insert into admin_applications')) {
        insertStatement = statement;
        insertValues = values;
        return [{ insertId: 1, affectedRows: 1 }, []];
      }
      throw new Error(`Unexpected dashboard-mode query: ${statement}`);
    },
  };
}

before(async () => {
  db.getConnection = async () => createConnection();
  db.query = async () => {
    throw new Error('Unexpected non-transactional query.');
  };
  emailService.sendAdminApplicationDashboardNotification = async (application) => {
    dashboardNotifications.push(application);
  };
  emailService.sendAdminApplicationApprovalRequest = async (...args) => {
    optionOneNotifications.push(args);
    throw new Error('Option 1 email must not be used in dashboard mode.');
  };
  server = http.createServer(app);
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  baseUrl = `http://127.0.0.1:${server.address().port}`;
});

after(async () => {
  db.getConnection = originalGetConnection;
  db.query = originalQuery;
  emailService.sendAdminApplicationDashboardNotification = originalDashboardNotification;
  emailService.sendAdminApplicationApprovalRequest = originalOptionOneNotification;
  if (server && server.listening) {
    await new Promise((resolve, reject) => {
      server.close((error) => error ? reject(error) : resolve());
    });
  }
});

test('dashboard email mode sends a dashboard notice without creating an Option 1 action token', async () => {
  dashboardNotifications = [];
  optionOneNotifications = [];
  insertStatement = '';
  insertValues = [];

  const response = await fetch(`${baseUrl}/api/v1/auth/admin-applications`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      full_name: 'Applicant Example',
      email: 'applicant@example.com',
      password: 'ApplicantPass123',
    }),
  });
  const body = await response.json();

  assert.equal(response.status, 202);
  assert.equal(insertValues[3], null);
  assert.match(insertStatement, /approval_token_hash, approval_expires_at\) values/);
  assert.match(insertStatement, /,\s*null\)$/);
  assert.deepEqual(optionOneNotifications, []);
  assert.deepEqual(dashboardNotifications, [{
    id: 1,
    fullName: 'Applicant Example',
    email: 'applicant@example.com',
  }]);
  assert.doesNotMatch(JSON.stringify(body), /password|token|signature/i);
});
