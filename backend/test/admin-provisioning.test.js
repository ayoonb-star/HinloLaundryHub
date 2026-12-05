const { after, before, beforeEach, test } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const http = require('node:http');
const bcrypt = require('bcrypt');
const jwt = require('jsonwebtoken');

process.env.JWT_SECRET = crypto.randomBytes(32).toString('hex');
process.env.FIRST_ADMIN_EMAIL = 'first-admin@example.com';
process.env.ADMIN_APPLICATION_APPROVER_EMAIL = 'labadahub7@gmail.com';
process.env.ADMIN_APPLICATION_EMAIL_MODE = 'option1';
process.env.PUBLIC_API_BASE_URL = 'https://api.example.test/api/v1';
process.env.GOOGLE_OAUTH_CLIENT_ID = 'provisioning-test-client.apps.googleusercontent.com';
process.env.GOOGLE_OAUTH_CLIENT_SECRET = 'provisioning-test-client-secret';
process.env.GOOGLE_OAUTH_REDIRECT_URI =
  'https://api.example.test/api/v1/auth/admin-applications/oauth/callback';
process.env.APPROVAL_DASHBOARD_OAUTH_REDIRECT_URI =
  'https://api.example.test/approval/oauth/callback';
process.env.ADMIN_APPLICATION_SECURITY_SECRET = crypto.randomBytes(32).toString('hex');
process.env.CORS_ORIGINS = 'https://api.example.test';

const app = require('../src/app');
const db = require('../src/config/db');
const googleOAuth = require('../src/services/google-approval-oauth');

const APPROVER_EMAIL = 'labadahub7@gmail.com';
const ORIGIN = 'https://api.example.test';
const originalDbQuery = db.query;
const originalGetConnection = db.getConnection;
const originalCreateAuthorizationUrl = googleOAuth.createAuthorizationUrl;
const originalExchangeAuthorizationCode = googleOAuth.exchangeAuthorizationCode;
const originalVerifyIdentity = googleOAuth.verifyIdentity;

let users;
let provisioningState;
let audit;
let nextUserId;
let transactionQueue;
let failAuditAction;
let failNextCommit;
let failNextConnectionAcquisition;
let rollbackCount;
let bootstrapQueries;
let nextProvisioningIp = 1;
let server;
let baseUrl;
let oauthIdentity;
let oauthNonce;
let nextAuthorizationIp = 1;

function normalizeSql(sql) {
  return sql.replace(/\s+/g, ' ').trim().toLowerCase();
}

function clone(value) {
  return JSON.parse(JSON.stringify(value));
}

function createConnection() {
  let releaseTransaction;
  let transactionSnapshot;
  return {
    async beginTransaction() {
      const previousTransaction = transactionQueue;
      transactionQueue = new Promise((resolve) => {
        releaseTransaction = resolve;
      });
      await previousTransaction;
      transactionSnapshot = {
        users: clone(users),
        provisioningState: clone(provisioningState),
        audit: clone(audit),
        nextUserId,
      };
    },
    async commit() {
      if (failNextCommit) {
        failNextCommit = false;
        const error = new Error('Simulated transaction commit failure.');
        error.code = 'ECONNRESET';
        throw error;
      }
      transactionSnapshot = null;
      if (releaseTransaction) {
        releaseTransaction();
        releaseTransaction = null;
      }
    },
    async rollback() {
      rollbackCount += 1;
      if (transactionSnapshot) {
        users = transactionSnapshot.users;
        provisioningState = transactionSnapshot.provisioningState;
        audit = transactionSnapshot.audit;
        nextUserId = transactionSnapshot.nextUserId;
        transactionSnapshot = null;
      }
      if (releaseTransaction) {
        releaseTransaction();
        releaseTransaction = null;
      }
    },
    release() {},
    async query(sql, values = []) {
      const statement = normalizeSql(sql);
      if (statement.includes('first_admin_bootstrap_state')) {
        bootstrapQueries += 1;
        throw new Error('Provisioning must not access First Admin bootstrap state.');
      }
      if (statement.startsWith('select id, email, password_hash from users')) {
        const user = users.find((item) =>
          item.id === Number(values[0]) &&
          item.email.toLowerCase() === values[1].toLowerCase() &&
          item.role === 'admin' &&
          item.is_active,
        );
        return [user ? [{
          id: user.id,
          email: user.email,
          password_hash: user.password_hash,
        }] : [], []];
      }
      if (statement.startsWith('select id from users where email = ?')) {
        return [
          users.filter((item) => item.email.toLowerCase() === values[0].toLowerCase())
            .map(({ id }) => ({ id })),
          [],
        ];
      }
      if (statement.includes('from admin_provisioning_state')) {
        const state = provisioningState.target_email === values[0]
          ? provisioningState
          : null;
        return [state ? [{
          ...clone(state),
          is_expired: state.expires_at !== null && state.expires_at <= Date.now() ? 1 : 0,
        }] : [], []];
      }
      if (statement.startsWith('update admin_provisioning_state')) {
        if (statement.includes("set status = 'expired'")) {
          provisioningState.status = 'expired';
          return [{ affectedRows: 1 }, []];
        }
        if (statement.includes("set status = 'authorized'")) {
          const [authorizedBy, email] = values;
          if (provisioningState.target_email !== email) {
            return [{ affectedRows: 0 }, []];
          }
          provisioningState.status = 'authorized';
          provisioningState.authorized_by_user_id = authorizedBy;
          provisioningState.authorized_at = Date.now();
          provisioningState.expires_at = Date.now() + 15 * 60 * 1000;
          provisioningState.consumed_at = null;
          provisioningState.account_user_id = null;
          return [{ affectedRows: 1 }, []];
        }
        if (statement.includes("set status = 'consumed'")) {
          const [accountUserId, email] = values;
          if (
            provisioningState.target_email !== email ||
            provisioningState.status !== 'authorized' ||
            provisioningState.expires_at <= Date.now()
          ) {
            return [{ affectedRows: 0 }, []];
          }
          provisioningState.status = 'consumed';
          provisioningState.consumed_at = Date.now();
          provisioningState.account_user_id = accountUserId;
          return [{ affectedRows: 1 }, []];
        }
      }
      if (statement.startsWith('insert into admin_provisioning_audit')) {
        const [targetEmail, action, actorUserId, accountUserId] = values;
        if (action === failAuditAction) {
          throw new Error('Simulated audit persistence failure.');
        }
        audit.push({ targetEmail, action, actorUserId, accountUserId });
        return [{ insertId: audit.length, affectedRows: 1 }, []];
      }
      if (statement.startsWith('insert into users')) {
        const [fullName, email, passwordHash] = values;
        if (users.some((item) => item.email.toLowerCase() === email.toLowerCase())) {
          const error = new Error('Duplicate email');
          error.code = 'ER_DUP_ENTRY';
          throw error;
        }
        const user = {
          id: nextUserId++,
          full_name: fullName,
          email,
          phone: null,
          password_hash: passwordHash,
          role: 'admin',
          is_active: true,
        };
        users.push(user);
        return [{ insertId: user.id, affectedRows: 1 }, []];
      }
      throw new Error(`Unexpected transactional SQL: ${statement}`);
    },
  };
}

function cookieLines(headers) {
  return typeof headers.getSetCookie === 'function'
    ? headers.getSetCookie()
    : [headers.get('set-cookie') || ''];
}

function cookiePair(headers, name) {
  const line = cookieLines(headers).find((value) => value.startsWith(`${name}=`));
  assert.ok(line, `Expected ${name} cookie.`);
  return line.split(';')[0];
}

function csrfFromPage(pageText) {
  const match = pageText.match(/const csrfToken = "([A-Za-z0-9_-]+)";/);
  assert.ok(match, 'Expected a CSRF token in the protected page.');
  return match[1];
}

function adminToken(userId = 1) {
  return jwt.sign(
    { id: userId, role: 'admin' },
    process.env.JWT_SECRET,
    { algorithm: 'HS256', subject: String(userId), expiresIn: '8h' },
  );
}

async function request(path, { method = 'GET', body, headers = {}, redirect = 'manual' } = {}) {
  const requestHeaders = { ...headers };
  if (path === '/approval/provision-admin' && method === 'POST') {
    requestHeaders['X-Forwarded-For'] = `203.0.113.${nextProvisioningIp++}`;
  }
  let requestBody;
  if (body !== undefined) {
    requestHeaders['Content-Type'] = 'application/json';
    requestBody = JSON.stringify(body);
  }
  const response = await fetch(`${baseUrl}${path}`, {
    method,
    headers: requestHeaders,
    body: requestBody,
    redirect,
  });
  const text = await response.text();
  return {
    status: response.status,
    body: response.headers.get('content-type')?.includes('application/json')
      ? JSON.parse(text)
      : text,
    headers: response.headers,
  };
}

async function authorizeProvisioning({
  userId = 1,
  targetEmail = APPROVER_EMAIL,
  currentPassword = 'owner-password-123',
} = {}) {
  return request('/api/v1/auth/admin-provisioning/authorize', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${adminToken(userId)}`,
      'X-Forwarded-For': `198.51.100.${nextAuthorizationIp++}`,
    },
    body: { targetEmail, currentPassword },
  });
}

async function loginToDashboard() {
  const page = await request('/approval');
  const preAuthCookie = cookiePair(page.headers, 'lh_approval_dashboard_pre_auth');
  const csrfToken = csrfFromPage(page.body);
  const start = await request('/approval/oauth/start', {
    method: 'POST',
    headers: { Origin: ORIGIN, Cookie: preAuthCookie },
    body: { csrfToken },
  });
  assert.equal(start.status, 200);
  const oauthCookie = cookiePair(start.headers, 'lh_approval_dashboard_oauth');
  const authorizationUrl = new URL(start.body.authorizationUrl);
  const callback = await request(
    `/approval/oauth/callback?code=provisioning-test-code&state=${encodeURIComponent(
      authorizationUrl.searchParams.get('state'),
    )}`,
    { headers: { Cookie: oauthCookie } },
  );
  const sessionLine = cookieLines(callback.headers)
    .find((value) => value.startsWith('lh_approval_dashboard_session='));
  return {
    callback,
    sessionCookie: sessionLine ? sessionLine.split(';')[0] : '',
  };
}

before(async () => {
  app.set('trust proxy', 'loopback');
  db.query = async (sql, values = []) => {
    const statement = normalizeSql(sql);
    if (statement.includes('first_admin_bootstrap_state')) {
      bootstrapQueries += 1;
      throw new Error('Provisioning must not access First Admin bootstrap state.');
    }
    if (statement.startsWith('select id, full_name, email, phone, role from users where id = ?')) {
      const user = users.find((item) =>
        item.id === Number(values[0]) && item.is_active,
      );
      return [user ? [{
        id: user.id,
        full_name: user.full_name,
        email: user.email,
        phone: user.phone,
        role: user.role,
      }] : [], []];
    }
    if (statement.startsWith('select id, full_name, email, phone, password_hash, role from users')) {
      const user = users.find((item) =>
        item.email.toLowerCase() === values[0].toLowerCase() && item.is_active,
      );
      return [user ? [{
        id: user.id,
        full_name: user.full_name,
        email: user.email,
        phone: user.phone,
        password_hash: user.password_hash,
        role: user.role,
      }] : [], []];
    }
    if (statement.startsWith('select status,') && statement.includes('from admin_provisioning_state')) {
      const state = provisioningState.target_email === values[0]
        ? provisioningState
        : null;
      return [state ? [{
        status: state.status,
        is_expired: state.expires_at !== null && state.expires_at <= Date.now() ? 1 : 0,
      }] : [], []];
    }
    if (statement.includes('from staff_applications')) {
      return [[], []];
    }
    if (statement.includes('from admin_applications')) {
      return [[], []];
    }
    throw new Error(`Unexpected database SQL: ${statement}`);
  };
  db.getConnection = async () => {
    if (failNextConnectionAcquisition) {
      failNextConnectionAcquisition = false;
      const error = new Error('Simulated database connection failure.');
      error.code = 'ECONNREFUSED';
      throw error;
    }
    return createConnection();
  };
  googleOAuth.createAuthorizationUrl = async ({ state, nonce }) => {
    oauthNonce = nonce;
    return `https://accounts.google.com/o/oauth2/v2/auth?state=${state}&nonce=${nonce}`;
  };
  googleOAuth.exchangeAuthorizationCode = async () => 'verified-id-token';
  googleOAuth.verifyIdentity = async () => ({ ...oauthIdentity, nonce: oauthNonce });

  server = http.createServer(app);
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  baseUrl = `http://127.0.0.1:${server.address().port}`;
});

beforeEach(async () => {
  const ownerHash = await bcrypt.hash('owner-password-123', 10);
  users = [{
    id: 1,
    full_name: 'Existing First Admin',
    email: 'first-admin@example.com',
    password_hash: ownerHash,
    role: 'admin',
    is_active: true,
  }, {
    id: 2,
    full_name: 'Active Staff',
    email: 'staff@example.com',
    password_hash: await bcrypt.hash('staff-password-123', 10),
    role: 'staff',
    is_active: true,
  }];
  provisioningState = {
    target_email: APPROVER_EMAIL,
    status: 'not_authorized',
    authorized_by_user_id: null,
    authorized_at: null,
    expires_at: null,
    consumed_at: null,
    account_user_id: null,
  };
  audit = [];
  nextUserId = 3;
  transactionQueue = Promise.resolve();
  failAuditAction = null;
  failNextCommit = false;
  failNextConnectionAcquisition = false;
  rollbackCount = 0;
  bootstrapQueries = 0;
  oauthIdentity = { email: APPROVER_EMAIL, emailVerified: true };
  oauthNonce = null;
});

after(async () => {
  await new Promise((resolve) => server.close(resolve));
  db.query = originalDbQuery;
  db.getConnection = originalGetConnection;
  googleOAuth.createAuthorizationUrl = originalCreateAuthorizationUrl;
  googleOAuth.exchangeAuthorizationCode = originalExchangeAuthorizationCode;
  googleOAuth.verifyIdentity = originalVerifyIdentity;
});

test('provisioning authorization requires an active Admin, password reauthentication, and exact target', async () => {
  const unauthenticated = await request('/api/v1/auth/admin-provisioning/authorize', {
    method: 'POST',
    body: { targetEmail: APPROVER_EMAIL, currentPassword: 'owner-password-123' },
  });
  assert.equal(unauthenticated.status, 401);

  const staff = await authorizeProvisioning({ userId: 2 });
  assert.equal(staff.status, 403);

  const otherAdminHash = await bcrypt.hash('other-admin-password-123', 10);
  users.push({
    id: 3,
    full_name: 'Other Active Admin',
    email: 'other-admin@example.com',
    password_hash: otherAdminHash,
    role: 'admin',
    is_active: true,
  });
  const otherAdmin = await authorizeProvisioning({
    userId: 3,
    currentPassword: 'other-admin-password-123',
  });
  assert.equal(otherAdmin.status, 403);

  const wrongPassword = await authorizeProvisioning({ currentPassword: 'incorrect-password' });
  assert.equal(wrongPassword.status, 403);
  assert.equal(provisioningState.status, 'not_authorized');

  const alias = await authorizeProvisioning({ targetEmail: 'labadahub7+alias@gmail.com' });
  assert.equal(alias.status, 400);
  assert.equal(provisioningState.status, 'not_authorized');

  const authorized = await authorizeProvisioning();
  assert.equal(authorized.status, 201);
  assert.equal(provisioningState.status, 'authorized');
  assert.equal(provisioningState.authorized_by_user_id, 1);
  assert.deepEqual(audit.map(({ action }) => action), ['authorized']);

  const replayAuthorization = await authorizeProvisioning();
  assert.equal(replayAuthorization.status, 409);
  assert.equal(audit.length, 1);
});

test('unverified or wrong Google identity cannot reach password setup', async () => {
  await authorizeProvisioning();
  oauthIdentity = { email: APPROVER_EMAIL, emailVerified: false };
  const login = await loginToDashboard();
  assert.equal(login.callback.status, 403);
  assert.equal(login.callback.headers.get('set-cookie')?.includes('lh_approval_dashboard_session='), false);
});

test('password setup requires same-origin, CSRF, and an active provisioning authorization', async () => {
  const login = await loginToDashboard();
  const noGrant = await request('/approval/provision-admin', {
    headers: { Cookie: login.sessionCookie },
  });
  assert.equal(noGrant.status, 409);

  await authorizeProvisioning();
  const page = await request('/approval/provision-admin', {
    headers: { Cookie: login.sessionCookie },
  });
  assert.equal(page.status, 200);
  const csrfToken = csrfFromPage(page.body);

  const nullOrigin = await request('/approval/provision-admin', {
    method: 'POST',
    headers: {
      Origin: 'null',
      Cookie: login.sessionCookie,
      'X-CSRF-Token': csrfToken,
    },
    body: { full_name: 'Authorized Approver', password: 'secure-password-123' },
  });
  assert.equal(nullOrigin.status, 403);
  assert.equal(users.length, 2);

  const missingCsrf = await request('/approval/provision-admin', {
    method: 'POST',
    headers: { Origin: ORIGIN, Cookie: login.sessionCookie },
    body: { full_name: 'Authorized Approver', password: 'secure-password-123' },
  });
  assert.equal(missingCsrf.status, 403);
  assert.equal(users.length, 2);

  const wrongOrigin = await request('/approval/provision-admin', {
    method: 'POST',
    headers: {
      Origin: 'https://attacker.example',
      Cookie: login.sessionCookie,
      'X-CSRF-Token': csrfToken,
    },
    body: { full_name: 'Authorized Approver', password: 'secure-password-123' },
  });
  assert.equal(wrongOrigin.status, 403);
  assert.equal(users.length, 2);

  const invalidPassword = await request('/approval/provision-admin', {
    method: 'POST',
    headers: {
      Origin: ORIGIN,
      Cookie: login.sessionCookie,
      'X-CSRF-Token': csrfToken,
    },
    body: { full_name: 'Authorized Approver', password: 'short' },
  });
  assert.equal(invalidPassword.status, 400);
  const tooFewCharacters = await request('/approval/provision-admin', {
    method: 'POST',
    headers: {
      Origin: ORIGIN,
      Cookie: login.sessionCookie,
      'X-CSRF-Token': csrfToken,
    },
    body: { full_name: 'Authorized Approver', password: 'é'.repeat(7) },
  });
  assert.equal(tooFewCharacters.status, 400);
  const oversizedPassword = await request('/approval/provision-admin', {
    method: 'POST',
    headers: {
      Origin: ORIGIN,
      Cookie: login.sessionCookie,
      'X-CSRF-Token': csrfToken,
    },
    body: { full_name: 'Authorized Approver', password: 'é'.repeat(37) },
  });
  assert.equal(oversizedPassword.status, 400);
  assert.equal(provisioningState.status, 'authorized');
  assert.equal(users.length, 2);
});

test('verified account holder creates one active Admin and consumes the grant transactionally', async () => {
  await authorizeProvisioning();
  const login = await loginToDashboard();
  assert.equal(login.callback.status, 303);
  const page = await request('/approval/provision-admin', {
    headers: { Cookie: login.sessionCookie },
  });
  assert.equal(page.status, 200);
  const csrfToken = csrfFromPage(page.body);
  const body = {
    full_name: 'Authorized Approver',
    password: 'holder-password-123',
  };

  const [first, replay] = await Promise.all([
    request('/approval/provision-admin', {
      method: 'POST',
      headers: { Origin: ORIGIN, Cookie: login.sessionCookie, 'X-CSRF-Token': csrfToken },
      body,
    }),
    request('/approval/provision-admin', {
      method: 'POST',
      headers: { Origin: ORIGIN, Cookie: login.sessionCookie, 'X-CSRF-Token': csrfToken },
      body,
    }),
  ]);
  assert.deepEqual([first.status, replay.status].sort(), [201, 409]);

  const provisionedAccounts = users.filter((user) => user.email === APPROVER_EMAIL);
  assert.equal(provisionedAccounts.length, 1);
  const account = provisionedAccounts[0];
  const existingFirstAdmin = users.find((user) => user.id === 1);
  assert.equal(account.role, 'admin');
  assert.equal(account.is_active, true);
  assert.equal(account.full_name, 'Authorized Approver');
  assert.notEqual(account.password_hash, body.password);
  assert.equal(await bcrypt.compare(body.password, account.password_hash), true);
  assert.equal(existingFirstAdmin.email, 'first-admin@example.com');
  assert.equal(existingFirstAdmin.is_active, true);
  assert.equal(provisioningState.status, 'consumed');
  assert.equal(provisioningState.account_user_id, account.id);
  assert.deepEqual(audit.map(({ action }) => action), ['authorized', 'completed']);
  assert.equal(JSON.stringify(first.body).includes(body.password), false);
  assert.equal(
    users.filter((user) =>
      user.email === APPROVER_EMAIL &&
      user.role === 'admin' &&
      user.is_active,
    ).length,
    1,
  );
  assert.equal(bootstrapQueries, 0);

  const loginResult = await request('/api/v1/auth/login', {
    method: 'POST',
    body: { email: APPROVER_EMAIL, password: body.password, role: 'admin' },
  });
  assert.equal(loginResult.status, 200);
  assert.equal(loginResult.body.user.email, APPROVER_EMAIL);
  assert.equal(loginResult.body.user.role, 'admin');
  assert.equal(Object.prototype.hasOwnProperty.call(loginResult.body.user, 'password_hash'), false);

  const secondCompletion = await request('/approval/provision-admin', {
    method: 'POST',
    headers: { Origin: ORIGIN, Cookie: login.sessionCookie, 'X-CSRF-Token': csrfToken },
    body,
  });
  assert.equal(secondCompletion.status, 409);
  assert.equal(users.filter((user) => user.email === APPROVER_EMAIL).length, 1);
});

test('existing target account is never modified or duplicated', async () => {
  const existingHash = await bcrypt.hash('existing-password-123', 10);
  users.push({
    id: nextUserId++,
    full_name: 'Existing Target',
    email: APPROVER_EMAIL,
    password_hash: existingHash,
    role: 'admin',
    is_active: false,
  });
  const before = clone(users);
  const result = await authorizeProvisioning();
  assert.equal(result.status, 409);
  assert.deepEqual(users, before);
  assert.equal(provisioningState.status, 'not_authorized');
  assert.equal(audit.length, 0);
});

test('expired grants and target identity mismatches cannot create accounts', async () => {
  await authorizeProvisioning();
  provisioningState.expires_at = Date.now() - 1;
  const login = await loginToDashboard();
  const page = await request('/approval/provision-admin', {
    headers: { Cookie: login.sessionCookie },
  });
  assert.equal(page.status, 409);
  const dashboardPage = await request('/approval', {
    headers: { Cookie: login.sessionCookie },
  });
  const csrfToken = csrfFromPage(dashboardPage.body);
  const expiredCompletion = await request('/approval/provision-admin', {
    method: 'POST',
    headers: {
      Origin: ORIGIN,
      Cookie: login.sessionCookie,
      'X-CSRF-Token': csrfToken,
    },
    body: { full_name: 'Authorized Approver', password: 'secure-password-123' },
  });
  assert.equal(expiredCompletion.status, 409);
  assert.equal(users.length, 2);

  const wrongIdentity = { email: 'someone-else@example.com', emailVerified: true };
  oauthIdentity = wrongIdentity;
  const wrongLogin = await loginToDashboard();
  assert.equal(wrongLogin.callback.status, 403);
  assert.equal(users.length, 2);
});

test('transaction failure rolls back the account and leaves the First Admin untouched', async () => {
  await authorizeProvisioning();
  const login = await loginToDashboard();
  const dashboardPage = await request('/approval', {
    headers: { Cookie: login.sessionCookie },
  });
  const csrfToken = csrfFromPage(dashboardPage.body);
  const firstAdminBefore = clone(users[0]);
  failAuditAction = 'completed';

  const response = await request('/approval/provision-admin', {
    method: 'POST',
    headers: {
      Origin: ORIGIN,
      Cookie: login.sessionCookie,
      'X-CSRF-Token': csrfToken,
    },
    body: { full_name: 'Authorized Approver', password: 'secure-password-123' },
  });
  assert.equal(response.status, 503);
  assert.equal(users.length, 2);
  assert.equal(provisioningState.status, 'authorized');
  assert.deepEqual(users[0], firstAdminBefore);
  assert.deepEqual(audit.map(({ action }) => action), ['authorized']);
  assert.equal(bootstrapQueries, 0);
});

test('commit failure rolls back provisioning state and preserves the First Admin', async () => {
  await authorizeProvisioning();
  const login = await loginToDashboard();
  const dashboardPage = await request('/approval', {
    headers: { Cookie: login.sessionCookie },
  });
  const csrfToken = csrfFromPage(dashboardPage.body);
  const firstAdminBefore = clone(users[0]);
  failNextCommit = true;

  const response = await request('/approval/provision-admin', {
    method: 'POST',
    headers: {
      Origin: ORIGIN,
      Cookie: login.sessionCookie,
      'X-CSRF-Token': csrfToken,
    },
    body: { full_name: 'Authorized Approver', password: 'secure-password-123' },
  });

  assert.equal(response.status, 503);
  assert.equal(failNextCommit, false);
  assert.equal(rollbackCount, 1);
  assert.equal(users.length, 2);
  assert.equal(provisioningState.status, 'authorized');
  assert.deepEqual(users[0], firstAdminBefore);
  assert.deepEqual(audit.map(({ action }) => action), ['authorized']);
});

test('connection acquisition failure leaves provisioning state and accounts unchanged', async () => {
  await authorizeProvisioning();
  const login = await loginToDashboard();
  const dashboardPage = await request('/approval', {
    headers: { Cookie: login.sessionCookie },
  });
  const csrfToken = csrfFromPage(dashboardPage.body);
  const usersBefore = clone(users);
  const stateBefore = clone(provisioningState);
  const auditBefore = clone(audit);
  failNextConnectionAcquisition = true;

  const response = await request('/approval/provision-admin', {
    method: 'POST',
    headers: {
      Origin: ORIGIN,
      Cookie: login.sessionCookie,
      'X-CSRF-Token': csrfToken,
    },
    body: { full_name: 'Authorized Approver', password: 'secure-password-123' },
  });

  assert.equal(response.status, 503);
  assert.equal(failNextConnectionAcquisition, false);
  assert.equal(rollbackCount, 0);
  assert.deepEqual(users, usersBefore);
  assert.deepEqual(provisioningState, stateBefore);
  assert.deepEqual(audit, auditBefore);
});
