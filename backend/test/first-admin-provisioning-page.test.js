const { after, before, beforeEach, test } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const http = require('node:http');
const jwt = require('jsonwebtoken');
const vm = require('node:vm');

process.env.JWT_SECRET = crypto.randomBytes(32).toString('hex');
process.env.FIRST_ADMIN_EMAIL = 'first-admin@example.test';
process.env.ADMIN_APPLICATION_APPROVER_EMAIL = 'labadahub7@gmail.com';
process.env.ADMIN_APPLICATION_EMAIL_MODE = 'option1';
process.env.PUBLIC_API_BASE_URL = 'https://api.example.test/api/v1';
process.env.GOOGLE_OAUTH_CLIENT_ID = 'provisioning-page-test-client.apps.googleusercontent.com';
process.env.GOOGLE_OAUTH_CLIENT_SECRET = 'provisioning-page-test-client-secret';
process.env.GOOGLE_OAUTH_REDIRECT_URI =
  'https://api.example.test/api/v1/auth/admin-applications/oauth/callback';
process.env.APPROVAL_DASHBOARD_OAUTH_REDIRECT_URI =
  'https://api.example.test/approval/oauth/callback';
process.env.ADMIN_APPLICATION_SECURITY_SECRET = crypto.randomBytes(32).toString('hex');
process.env.CORS_ORIGINS =
  'https://api.example.test,https://trusted-other.example.test,not-an-origin,https://api.example.test/path';

const app = require('../src/app');
const db = require('../src/config/db');
const { signCookie } = require('../src/services/admin-application-approval-security');
const originalDbQuery = db.query;

let server;
let baseUrl;
let testUsers;
let dbQueryCount;

function makeSessionCookie(userId = '1', expiresAt = Date.now() + 60_000) {
  const value = signCookie('lh_first_admin_provisioning_session', { userId, expiresAt });
  return `lh_first_admin_provisioning_session=${value}`;
}

function makeBearerToken(userId, expiresIn = 60) {
  return jwt.sign(
    { id: userId, role: 'admin' },
    process.env.JWT_SECRET,
    { algorithm: 'HS256', expiresIn },
  );
}

async function getPage(cookie = makeSessionCookie()) {
  const response = await fetch(`${baseUrl}/first-admin/provisioning`, {
    headers: cookie ? { Cookie: cookie } : {},
    redirect: 'manual',
  });
  return {
    status: response.status,
    body: await response.text(),
    headers: response.headers,
  };
}

async function getLoginPage() {
  const response = await fetch(`${baseUrl}/first-admin/provisioning/login`);
  return {
    status: response.status,
    body: await response.text(),
    headers: response.headers,
  };
}

function createPageRuntime(page, fetchImpl) {
  const scriptMatch = page.body.match(/<script nonce="[^"]+">([\s\S]*?)<\/script>/);
  assert.ok(scriptMatch, 'Expected the page script protected by a CSP nonce.');

  let submitHandler;
  const passwordInput = { value: 'first-admin-current-password' };
  const submitButton = { disabled: false };
  const logoutButton = { disabled: false, addEventListener() {} };
  const status = { textContent: '' };
  const form = {
    addEventListener(eventName, handler) {
      assert.equal(eventName, 'submit');
      submitHandler = handler;
    },
    reset() {
      passwordInput.value = '';
    },
  };
  const elements = {
    'first-admin-provisioning-form': form,
    'first-admin-password': passwordInput,
    'authorize-provisioning': submitButton,
    'first-admin-provisioning-logout': logoutButton,
    'provisioning-status': status,
  };
  const storageCalls = [];
  const logCalls = [];
  const document = {
    getElementById(id) {
      assert.ok(elements[id], `Unexpected element lookup: ${id}`);
      return elements[id];
    },
  };
  const storage = {
    getItem(...args) { storageCalls.push(args); },
    setItem(...args) { storageCalls.push(args); },
    removeItem(...args) { storageCalls.push(args); },
  };
  const console = {
    log(...args) { logCalls.push(args); },
    info(...args) { logCalls.push(args); },
    warn(...args) { logCalls.push(args); },
    error(...args) { logCalls.push(args); },
  };
  const context = {
    document,
    fetch: fetchImpl,
    localStorage: storage,
    sessionStorage: storage,
    console,
  };

  vm.runInNewContext(scriptMatch[1], context);

  return {
    passwordInput,
    submitButton,
    status,
    storageCalls,
    logCalls,
    async submit() {
      assert.equal(typeof submitHandler, 'function');
      await submitHandler({ preventDefault() {} });
    },
  };
}

function createLoginPageRuntime(page, fetchImpl) {
  const scriptMatch = page.body.match(/<script nonce="[^"]+">([\s\S]*?)<\/script>/);
  assert.ok(scriptMatch, 'Expected the login page script protected by a CSP nonce.');

  let submitHandler;
  const passwordInput = { value: 'first-admin-current-password' };
  const submitButton = { disabled: false };
  const status = { textContent: '' };
  const form = {
    addEventListener(eventName, handler) {
      assert.equal(eventName, 'submit');
      submitHandler = handler;
    },
  };
  const elements = {
    'first-admin-provisioning-login-form': form,
    'first-admin-login-password': passwordInput,
    'first-admin-login-submit': submitButton,
    'provisioning-login-status': status,
  };
  const storageCalls = [];
  const logCalls = [];
  const storage = {
    getItem(...args) { storageCalls.push(args); },
    setItem(...args) { storageCalls.push(args); },
    removeItem(...args) { storageCalls.push(args); },
  };
  const console = {
    log(...args) { logCalls.push(args); },
    info(...args) { logCalls.push(args); },
    warn(...args) { logCalls.push(args); },
    error(...args) { logCalls.push(args); },
  };
  const context = {
    document: {
      getElementById(id) {
        assert.ok(elements[id], `Unexpected element lookup: ${id}`);
        return elements[id];
      },
    },
    fetch: fetchImpl,
    localStorage: storage,
    sessionStorage: storage,
    console,
    window: { location: { replace(path) { context.redirectPath = path; } } },
  };

  vm.runInNewContext(scriptMatch[1], context);

  return {
    context,
    passwordInput,
    submitButton,
    status,
    storageCalls,
    logCalls,
    async submit() {
      assert.equal(typeof submitHandler, 'function');
      await submitHandler({ preventDefault() {} });
    },
  };
}

function jsonResponse(status, body) {
  return {
    status,
    ok: status >= 200 && status < 300,
    async json() {
      return body;
    },
  };
}

function successfulLoginResponse(email = 'first-admin@example.test', role = 'admin') {
  return jsonResponse(200, {
    token: 'test-bearer-token',
    user: { email, role },
  });
}

before(async () => {
  server = http.createServer(app);
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  baseUrl = `http://127.0.0.1:${server.address().port}`;
});

beforeEach(() => {
  dbQueryCount = 0;
  testUsers = {
    1: {
      id: 1,
      full_name: 'First Admin',
      email: 'first-admin@example.test',
      role: 'admin',
      is_active: true,
    },
    2: {
      id: 2,
      full_name: 'Unrelated Admin',
      email: 'unrelated-admin@example.test',
      role: 'admin',
      is_active: true,
    },
  };
  db.query = async (_sql, values = []) => {
    dbQueryCount += 1;
    const user = testUsers[Number(values[0])];
    if (!user || !user.is_active) {
      return [[], []];
    }
    return [[user], []];
  };
});

after(async () => {
  db.query = originalDbQuery;
  if (server && server.listening) {
    await new Promise((resolve, reject) => {
      server.close((error) => error ? reject(error) : resolve());
    });
  }
});

test('redirects unauthenticated visitors to the login page and keeps both pages private', async () => {
  const unauthenticated = await getPage(null);
  const loginPage = await getLoginPage();
  const page = await getPage();

  assert.equal(unauthenticated.status, 303);
  assert.equal(unauthenticated.headers.get('location'), '/first-admin/provisioning/login');
  assert.match(unauthenticated.headers.get('set-cookie'), /Max-Age=0/);
  assert.equal(loginPage.status, 200);
  assert.match(loginPage.headers.get('cache-control'), /no-store/);
  assert.match(loginPage.headers.get('content-security-policy'), /default-src 'none'/);
  assert.equal(page.status, 200);
  assert.match(page.headers.get('cache-control'), /no-store/);
  assert.equal(page.headers.get('pragma'), 'no-cache');
  assert.match(page.headers.get('content-security-policy'), /default-src 'none'/);
  assert.match(page.headers.get('content-security-policy'), /script-src 'nonce-/);
  assert.match(page.headers.get('content-security-policy'), /connect-src 'self'/);
  assert.equal(page.headers.get('x-frame-options'), 'DENY');
  assert.equal(page.headers.get('x-content-type-options'), 'nosniff');
  assert.match(page.body, /First Admin authorization/);
  assert.match(page.body, /first-admin@example\.test/);
  assert.match(page.body, /labadahub7@gmail\.com/);
  assert.doesNotMatch(page.body, /name="targetEmail"|name="role"/);
  assert.doesNotMatch(loginPage.body, /localStorage|sessionStorage|document\.cookie/);
});

test('valid configured First Admin credentials create a short-lived HttpOnly page session', async () => {
  const response = await fetch(`${baseUrl}/first-admin/provisioning/session`, {
    method: 'POST',
    headers: {
      Origin: 'https://api.example.test',
      Authorization: `Bearer ${makeBearerToken(1)}`,
      'Content-Type': 'application/json',
    },
    body: '{}',
  });
  const cookie = response.headers.get('set-cookie');

  assert.equal(response.status, 204);
  assert.match(cookie, /^lh_first_admin_provisioning_session=/);
  assert.match(cookie, /Path=\/first-admin\/provisioning/);
  assert.match(cookie, /Max-Age=600/);
  assert.match(cookie, /HttpOnly/);
  assert.match(cookie, /Secure/);
  assert.match(cookie, /SameSite=Lax/);

  const page = await getPage(cookie.split(';')[0]);
  assert.equal(page.status, 200);
  assert.match(page.body, /First Admin authorization/);
  assert.match(page.headers.get('cache-control'), /no-store/);
});

test('login page exchanges an in-memory First Admin token for the protected page session', async () => {
  const page = await getLoginPage();
  const calls = [];
  const runtime = createLoginPageRuntime(page, async (url, options) => {
    calls.push({ url, options, body: JSON.parse(options.body) });
    return url === '/api/v1/auth/login'
      ? successfulLoginResponse()
      : { status: 204, ok: true };
  });

  await runtime.submit();

  assert.deepEqual(calls.map(({ url }) => url), [
    '/api/v1/auth/login',
    '/first-admin/provisioning/session',
  ]);
  assert.deepEqual(calls[0].body, {
    email: 'first-admin@example.test',
    password: 'first-admin-current-password',
    role: 'admin',
  });
  assert.equal(calls[1].options.headers.Authorization, 'Bearer test-bearer-token');
  assert.deepEqual(calls[1].body, {});
  assert.equal(calls[1].options.credentials, 'same-origin');
  assert.equal(runtime.context.redirectPath, '/first-admin/provisioning');
  assert.equal(runtime.passwordInput.value, '');
  assert.deepEqual(runtime.storageCalls, []);
  assert.deepEqual(runtime.logCalls, []);
  assert.doesNotMatch(page.body, /localStorage|sessionStorage|document\.cookie|console\.(log|info|warn|error)/);
});

test('login page does not create a session for invalid credentials', async () => {
  const page = await getLoginPage();
  const calls = [];
  const runtime = createLoginPageRuntime(page, async (url, options) => {
    calls.push(url);
    return jsonResponse(401, { message: 'Invalid credentials' });
  });

  await runtime.submit();

  assert.deepEqual(calls, ['/api/v1/auth/login']);
  assert.match(runtime.status.textContent, /sign-in could not be verified/i);
  assert.equal(runtime.passwordInput.value, '');
});

test('rejects an unrelated Admin when creating the page session', async () => {
  const response = await fetch(`${baseUrl}/first-admin/provisioning/session`, {
    method: 'POST',
    headers: {
      Origin: 'https://api.example.test',
      Authorization: `Bearer ${makeBearerToken(2)}`,
      'Content-Type': 'application/json',
    },
    body: '{}',
  });

  assert.equal(response.status, 403);
  assert.equal(response.headers.get('set-cookie'), null);
});

test('rejects expired and invalid bearer credentials', async () => {
  for (const token of [makeBearerToken(1, -1), 'invalid-bearer-token']) {
    const response = await fetch(`${baseUrl}/first-admin/provisioning/session`, {
      method: 'POST',
      headers: {
        Origin: 'https://api.example.test',
        Authorization: `Bearer ${token}`,
        'Content-Type': 'application/json',
      },
      body: '{}',
    });
    assert.equal(response.status, 401);
    assert.equal(response.headers.get('set-cookie'), null);
  }
});

test('requires the exact configured Origin before exchanging a session', async () => {
  for (const origin of [
    undefined,
    'null',
    'not-an-origin',
    'https://api.example.test/path',
    'https://trusted-other.example.test',
  ]) {
    const headers = {
      Authorization: `Bearer ${makeBearerToken(1)}`,
      'Content-Type': 'application/json',
    };
    if (origin !== undefined) {
      headers.Origin = origin;
    }

    const response = await fetch(`${baseUrl}/first-admin/provisioning/session`, {
      method: 'POST',
      headers,
      body: '{}',
    });

    assert.equal(response.status, 403);
    assert.equal(response.headers.get('set-cookie'), null);
  }
  assert.equal(dbQueryCount, 0);
});

test('clears only the First Admin session cookie on successful logout', async () => {
  const response = await fetch(`${baseUrl}/first-admin/provisioning/logout`, {
    method: 'POST',
    headers: {
      Origin: 'https://api.example.test',
      Cookie: [
        makeSessionCookie(),
        'lh_approval_dashboard_session=unrelated-dashboard-cookie',
      ].join('; '),
    },
  });
  const clearedCookie = response.headers.get('set-cookie');

  assert.equal(response.status, 204);
  assert.match(clearedCookie, /^lh_first_admin_provisioning_session=/);
  assert.match(clearedCookie, /Path=\/first-admin\/provisioning/);
  assert.match(clearedCookie, /Max-Age=0/);
  assert.match(clearedCookie, /HttpOnly/);
  assert.match(clearedCookie, /Secure/);
  assert.match(clearedCookie, /SameSite=Lax/);
  assert.doesNotMatch(clearedCookie, /lh_approval_dashboard_session/);
  assert.equal(dbQueryCount, 0);
});

test('rejects expired, tampered, or unrelated page sessions', async () => {
  const expired = await getPage(makeSessionCookie('1', Date.now() - 1));
  const unrelatedAdmin = await getPage(makeSessionCookie('2'));
  const validCookie = makeSessionCookie('1');
  const [cookieName, signedValue] = validCookie.split('=');
  const [encodedPayload, signature] = signedValue.split('.');
  const finalCharacter = signature[signature.length - 1];
  const alteredSignature = `${signature.slice(0, -1)}${finalCharacter === 'A' ? 'B' : 'A'}`;
  const tampered = await getPage(`${cookieName}=${encodedPayload}.${alteredSignature}`);

  assert.equal(expired.status, 303);
  assert.match(expired.headers.get('set-cookie'), /Max-Age=0/);
  assert.equal(unrelatedAdmin.status, 303);
  assert.match(unrelatedAdmin.headers.get('set-cookie'), /Max-Age=0/);
  assert.equal(tampered.status, 303);
  assert.match(tampered.headers.get('set-cookie'), /Max-Age=0/);
});

test('invalidates a session when the First Admin becomes inactive', async () => {
  testUsers[1].is_active = false;
  const page = await getPage(makeSessionCookie('1'));

  assert.equal(page.status, 303);
  assert.match(page.headers.get('set-cookie'), /Max-Age=0/);
});

test('invalidates a session when the First Admin role or email changes', async () => {
  testUsers[1].role = 'staff';
  const changedRole = await getPage(makeSessionCookie('1'));
  testUsers[1].role = 'admin';
  testUsers[1].email = 'changed-email@example.test';
  const changedEmail = await getPage(makeSessionCookie('1'));

  assert.equal(changedRole.status, 303);
  assert.match(changedRole.headers.get('set-cookie'), /Max-Age=0/);
  assert.equal(changedEmail.status, 303);
  assert.match(changedEmail.headers.get('set-cookie'), /Max-Age=0/);
});

test('login page has no target or role input', async () => {
  const page = await getLoginPage();

  assert.equal(page.status, 200);
  assert.match(page.body, /first-admin@example\.test/);
  assert.doesNotMatch(page.body, /name="targetEmail"|name="role"/);
});

test('protected page does not create an account or expose browser storage', async () => {
  const page = await getPage();

  assert.match(page.body, /First Admin authorization/);
  assert.doesNotMatch(page.body, /\/provisioning\/session|\/api\/v1\/auth\/register|localStorage|sessionStorage|document\.cookie/);
});

test('only the configured First Admin login identity is sent to authorization', async () => {
  const page = await getPage();
  const calls = [];
  const runtime = createPageRuntime(page, async (url, options) => {
    calls.push({ url, options, body: JSON.parse(options.body) });
    if (url === '/api/v1/auth/login') {
      return successfulLoginResponse();
    }
    return jsonResponse(201, { expires_in_minutes: 15 });
  });

  await runtime.submit();

  assert.deepEqual(calls.map(({ url }) => url), [
    '/api/v1/auth/login',
    '/api/v1/auth/admin-provisioning/authorize',
  ]);
  assert.deepEqual(calls[0].body, {
    email: 'first-admin@example.test',
    password: 'first-admin-current-password',
    role: 'admin',
  });
  assert.deepEqual(calls[1].body, {
    targetEmail: 'labadahub7@gmail.com',
    currentPassword: 'first-admin-current-password',
  });
  assert.equal(calls[1].options.headers.Authorization, 'Bearer test-bearer-token');
  assert.match(runtime.status.textContent, /active for 15 minutes/);
  assert.match(runtime.status.textContent, /No Admin account has been created/);
  assert.equal(runtime.passwordInput.value, '');
  assert.equal(runtime.submitButton.disabled, true);
});

test('does not send authorization for a non-First Admin login response', async () => {
  const page = await getPage();
  const calls = [];
  const runtime = createPageRuntime(page, async (url, options) => {
    calls.push({ url, body: JSON.parse(options.body) });
    return successfulLoginResponse('unrelated-admin@example.test');
  });

  await runtime.submit();

  assert.deepEqual(calls.map(({ url }) => url), ['/api/v1/auth/login']);
  assert.match(runtime.status.textContent, /Only the configured First Admin/);
  assert.equal(runtime.passwordInput.value, '');
  assert.equal(runtime.submitButton.disabled, false);
});

test('reports authorization rejection without retrying and never persists or logs the token', async () => {
  const page = await getPage();
  const calls = [];
  const runtime = createPageRuntime(page, async (url, options) => {
    calls.push({ url, options });
    return url === '/api/v1/auth/login'
      ? successfulLoginResponse()
      : jsonResponse(403, { message: 'Rejected.' });
  });

  await runtime.submit();

  assert.equal(calls.length, 2);
  assert.match(runtime.status.textContent, /Authorization was rejected/);
  assert.equal(runtime.passwordInput.value, '');
  assert.equal(runtime.submitButton.disabled, false);
  assert.deepEqual(runtime.storageCalls, []);
  assert.deepEqual(runtime.logCalls, []);
  assert.doesNotMatch(page.body, /localStorage|sessionStorage|document\.cookie|console\.(log|info|warn|error)/);
});

test('does not retry after an ambiguous authorization network failure', async () => {
  const page = await getPage();
  const calls = [];
  const runtime = createPageRuntime(page, async (url, options) => {
    calls.push({ url, options });
    if (url === '/api/v1/auth/login') {
      return successfulLoginResponse();
    }
    throw new Error('simulated network failure');
  });

  await runtime.submit();

  assert.equal(calls.length, 2);
  assert.match(runtime.status.textContent, /may have completed/);
  assert.match(runtime.status.textContent, /Do not retry/);
  assert.equal(runtime.passwordInput.value, '');
  assert.equal(runtime.submitButton.disabled, true);
  assert.deepEqual(runtime.storageCalls, []);
  assert.deepEqual(runtime.logCalls, []);
});
