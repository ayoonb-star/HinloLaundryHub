const { after, before, beforeEach, test } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const http = require('node:http');

process.env.JWT_SECRET = crypto.randomBytes(32).toString('hex');
process.env.FIRST_ADMIN_EMAIL = 'first-admin@example.test';
process.env.ADMIN_APPLICATION_APPROVER_EMAIL = 'labadahub7@gmail.com';
process.env.ADMIN_APPLICATION_EMAIL_MODE = 'option1';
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
const googleOAuth = require('../src/services/google-approval-oauth');
const staffApplicationReviewService = require('../src/services/staff-application-review-service');
const adminApplicationDecisionService = require('../src/services/admin-application-decision-service');
const { signCookie } = require('../src/services/admin-application-approval-security');

const ORIGIN = 'https://api.example.test';
const originalDbQuery = db.query;
const originalCreateAuthorizationUrl = googleOAuth.createAuthorizationUrl;
const originalExchangeAuthorizationCode = googleOAuth.exchangeAuthorizationCode;
const originalVerifyIdentity = googleOAuth.verifyIdentity;
const originalStaffDecision = staffApplicationReviewService.decideStaffApplicationById;
const originalAdminDecision = adminApplicationDecisionService.decideAdminApplicationById;

let server;
let baseUrl;
let oauthFlow;
let oauthIdentity;
let oauthNonceOverride;
let exchangedCode;
let staffDecisions;
let adminDecisions;
let dashboardQueries;
let staffApplications;
let adminApplications;
let provisioningState;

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
  assert.ok(match, 'Expected a dashboard CSRF token.');
  return match[1];
}

async function request(path, {
  method = 'GET',
  body,
  headers = {},
  redirect = 'manual',
} = {}) {
  const requestHeaders = { ...headers };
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

async function beginOAuthLogin() {
  const page = await request('/approval');
  const preAuthCookie = cookiePair(page.headers, 'lh_approval_dashboard_pre_auth');
  const csrfToken = csrfFromPage(page.body);
  const start = await request('/approval/oauth/start', {
    method: 'POST',
    headers: {
      Origin: ORIGIN,
      Cookie: preAuthCookie,
    },
    body: { csrfToken },
  });
  assert.equal(start.status, 200);
  return {
    authorizationUrl: new URL(start.body.authorizationUrl),
    oauthCookie: cookiePair(start.headers, 'lh_approval_dashboard_oauth'),
  };
}

async function finishOAuthLogin(flow, identity = oauthIdentity) {
  oauthIdentity = identity;
  const state = flow.authorizationUrl.searchParams.get('state');
  const callback = await request(
    `/approval/oauth/callback?code=dashboard-code-1234567890&state=${encodeURIComponent(state)}`,
    { headers: { Cookie: flow.oauthCookie } },
  );
  return callback;
}

before(async () => {
  server = http.createServer(app);
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  baseUrl = `http://127.0.0.1:${server.address().port}`;
});

beforeEach(() => {
  oauthFlow = null;
  oauthIdentity = {
    email: 'labadahub7@gmail.com',
    emailVerified: true,
  };
  oauthNonceOverride = null;
  exchangedCode = null;
  staffDecisions = [];
  adminDecisions = [];
  dashboardQueries = [];
  staffApplications = [
    {
      id: 1,
      full_name: '<img src=x onerror=alert(1)> Staff',
      email: 'staff@example.com',
      requested_role: 'staff',
      status: 'approved',
      invitation_delivery_status: 'unknown',
      rejection_notification_status: 'not_sent',
    },
    {
      id: 2,
      full_name: 'Pending Staff',
      email: 'pending-staff@example.com',
      requested_role: 'staff',
      status: 'pending_approval',
      invitation_delivery_status: 'not_sent',
      rejection_notification_status: 'not_sent',
    },
  ];
  adminApplications = [
    {
      id: 3,
      full_name: 'Pending Verification Admin',
      email: 'admin@example.com',
      status: 'pending_verification',
      verification_delivery_status: 'pending',
      rejection_notification_status: 'not_sent',
    },
    {
      id: 4,
      full_name: 'Pending Admin',
      email: 'pending-admin@example.com',
      status: 'pending_approval',
      verification_delivery_status: 'not_sent',
      rejection_notification_status: 'not_sent',
    },
    {
      id: 5,
      full_name: 'Declined Admin',
      email: 'declined-admin@example.com',
      status: 'rejected',
      verification_delivery_status: 'not_sent',
      rejection_notification_status: 'unknown',
    },
  ];
  provisioningState = { status: 'authorized', is_expired: 0 };

  googleOAuth.createAuthorizationUrl = async ({ state, nonce, codeChallenge, redirectUri }) => {
    oauthFlow = { state, nonce, codeChallenge, redirectUri };
    const url = new URL('https://accounts.google.com/o/oauth2/v2/auth');
    url.searchParams.set('state', state);
    url.searchParams.set('nonce', nonce);
    url.searchParams.set('code_challenge', codeChallenge);
    url.searchParams.set('code_challenge_method', 'S256');
    url.searchParams.set('redirect_uri', redirectUri);
    return url.href;
  };
  googleOAuth.exchangeAuthorizationCode = async (code, codeVerifier, redirectUri) => {
    exchangedCode = { code, codeVerifier, redirectUri };
    return 'mock-dashboard-id-token';
  };
  googleOAuth.verifyIdentity = async () => ({
    ...oauthIdentity,
    nonce: oauthNonceOverride || oauthFlow.nonce,
  });
  staffApplicationReviewService.decideStaffApplicationById = async (id, decision) => {
    staffDecisions.push({ id, decision });
    return { outcome: 'recorded', notificationStatus: 'unknown' };
  };
  adminApplicationDecisionService.decideAdminApplicationById = async (id, decision) => {
    adminDecisions.push({ id, decision });
    return { outcome: 'recorded', notificationSent: false };
  };
  db.query = async (sql) => {
    dashboardQueries.push(sql);
    if (sql.includes('FROM admin_provisioning_state')) {
      return [[provisioningState], []];
    }
    if (sql.includes('FROM staff_applications')) {
      return [staffApplications, []];
    }
    if (sql.includes('FROM admin_applications')) {
      return [adminApplications, []];
    }
    throw new Error('Unexpected dashboard query.');
  };
});

after(async () => {
  db.query = originalDbQuery;
  googleOAuth.createAuthorizationUrl = originalCreateAuthorizationUrl;
  googleOAuth.exchangeAuthorizationCode = originalExchangeAuthorizationCode;
  googleOAuth.verifyIdentity = originalVerifyIdentity;
  staffApplicationReviewService.decideStaffApplicationById = originalStaffDecision;
  adminApplicationDecisionService.decideAdminApplicationById = originalAdminDecision;
  if (server && server.listening) {
    await new Promise((resolve, reject) => {
      server.close((error) => error ? reject(error) : resolve());
    });
  }
});

test('OAuth uses state, nonce, PKCE, exact callback, and a short-lived secure session', async () => {
  const flow = await beginOAuthLogin();
  assert.match(flow.authorizationUrl.searchParams.get('state'), /^[A-Za-z0-9_-]{40,}$/);
  assert.match(flow.authorizationUrl.searchParams.get('nonce'), /^[A-Za-z0-9_-]{40,}$/);
  assert.match(flow.authorizationUrl.searchParams.get('code_challenge'), /^[A-Za-z0-9_-]{40,}$/);
  assert.equal(flow.authorizationUrl.searchParams.get('code_challenge_method'), 'S256');
  assert.equal(flow.authorizationUrl.searchParams.get('redirect_uri'), process.env.APPROVAL_DASHBOARD_OAUTH_REDIRECT_URI);
  assert.equal(oauthFlow.redirectUri, process.env.APPROVAL_DASHBOARD_OAUTH_REDIRECT_URI);

  const callback = await finishOAuthLogin(flow);
  assert.equal(callback.status, 303);
  assert.equal(callback.headers.get('location'), '/approval');
  assert.equal(exchangedCode.code, 'dashboard-code-1234567890');
  assert.match(exchangedCode.codeVerifier, /^[A-Za-z0-9_-]{40,}$/);
  assert.equal(exchangedCode.redirectUri, process.env.APPROVAL_DASHBOARD_OAUTH_REDIRECT_URI);

  const sessionCookie = cookieLines(callback.headers)
    .find((value) => value.startsWith('lh_approval_dashboard_session='));
  assert.ok(sessionCookie);
  assert.match(sessionCookie, /HttpOnly/);
  assert.match(sessionCookie, /Secure/);
  assert.match(sessionCookie, /SameSite=Lax/);
  assert.match(sessionCookie, /Max-Age=1800/);
  assert.match(sessionCookie, /Path=\/approval/);
});

test('dashboard renders separate safe application sections and delivery states', async () => {
  const flow = await beginOAuthLogin();
  const callback = await finishOAuthLogin(flow);
  const sessionCookie = cookiePair(callback.headers, 'lh_approval_dashboard_session');
  const response = await request('/approval', { headers: { Cookie: sessionCookie } });

  assert.equal(response.status, 200);
  assert.match(response.body, /Staff Applications/);
  assert.match(response.body, /Admin Applications/);
  assert.match(response.body, /href="\/approval\/provision-admin"/);
  assert.match(response.body, /Requested role/);
  assert.match(response.body, /<td>Staff<\/td>/);
  assert.match(response.body, /<td>Admin<\/td>/);
  assert.match(response.body, /Pending approval/);
  assert.match(response.body, /Approved — awaiting applicant verification/);
  assert.match(response.body, /Declined/);
  assert.match(response.body, /Unknown delivery — do not resend automatically/);
  assert.match(response.body, /Pending delivery — do not resend automatically/);
  assert.match(response.body, /&lt;img src=x onerror=alert\(1\)&gt; Staff/);
  assert.doesNotMatch(response.body, /<img src=x onerror=alert\(1\)>/);
  assert.doesNotMatch(response.body, /password_hash|verification_code_hash|approval_token_hash/);
  assert.equal(dashboardQueries.length, 3);
  assert.equal(staffDecisions.length, 0);
  assert.equal(adminDecisions.length, 0);
  assert.ok(dashboardQueries.every((sql) =>
    !/password_hash|verification_code_hash|approval_token_hash/i.test(sql),
  ));
});

test('dashboard explains that First Admin authorization is required when no grant is active', async () => {
  provisioningState = { status: 'not_authorized', is_expired: 0 };
  const flow = await beginOAuthLogin();
  const callback = await finishOAuthLogin(flow);
  const sessionCookie = cookiePair(callback.headers, 'lh_approval_dashboard_session');
  const response = await request('/approval', { headers: { Cookie: sessionCookie } });

  assert.equal(response.status, 200);
  assert.match(response.body, /First Admin authorization is required before Admin setup is available/);
  assert.doesNotMatch(response.body, /href="\/approval\/provision-admin"/);
});

test('OAuth start rejects opaque origins and missing CSRF tokens', async () => {
  const page = await request('/approval');
  const preAuthCookie = cookiePair(page.headers, 'lh_approval_dashboard_pre_auth');
  const csrfToken = csrfFromPage(page.body);

  const opaqueOrigin = await request('/approval/oauth/start', {
    method: 'POST',
    headers: { Origin: 'null', Cookie: preAuthCookie },
    body: { csrfToken },
  });
  const missingCsrf = await request('/approval/oauth/start', {
    method: 'POST',
    headers: { Origin: ORIGIN, Cookie: preAuthCookie },
    body: {},
  });

  assert.equal(opaqueOrigin.status, 403);
  assert.equal(opaqueOrigin.body.error.code, 'CORS_ORIGIN_DENIED');
  assert.equal(missingCsrf.status, 403);
  assert.equal(oauthFlow, null);
});

test('unverified or unauthorized Google identities cannot establish a dashboard session', async () => {
  const unverifiedFlow = await beginOAuthLogin();
  const unverified = await finishOAuthLogin(unverifiedFlow, {
    email: 'labadahub7@gmail.com',
    emailVerified: false,
  });
  assert.equal(unverified.status, 403);
  assert.equal(cookieLines(unverified.headers)
    .some((value) => value.startsWith('lh_approval_dashboard_session=')), false);

  const unauthorizedFlow = await beginOAuthLogin();
  const unauthorized = await finishOAuthLogin(unauthorizedFlow, {
    email: 'attacker@example.com',
    emailVerified: true,
  });
  assert.equal(unauthorized.status, 403);
  assert.equal(cookieLines(unauthorized.headers)
    .some((value) => value.startsWith('lh_approval_dashboard_session=')), false);
});

test('First Admin identity cannot approve or decline Staff or Admin applications', async () => {
  const firstAdminEmail = process.env.FIRST_ADMIN_EMAIL;
  assert.notEqual(firstAdminEmail, 'labadahub7@gmail.com');

  oauthFlow = { nonce: 'first-admin-regression-nonce' };
  oauthIdentity = {
    email: firstAdminEmail,
    emailVerified: true,
  };
  const state = 'first-admin-regression-state';
  const oauthCookie = signCookie('lh_approval_dashboard_oauth', {
    state,
    nonce: oauthFlow.nonce,
    codeVerifier: 'A'.repeat(43),
    expiresAt: Date.now() + 10 * 60 * 1000,
  });
  const callback = await request(
    `/approval/oauth/callback?code=dashboard-code-1234567890&state=${state}`,
    { headers: { Cookie: `lh_approval_dashboard_oauth=${oauthCookie}` } },
  );
  assert.equal(callback.status, 403);
  assert.equal(cookieLines(callback.headers)
    .some((value) => value.startsWith('lh_approval_dashboard_session=')), false);

  for (const path of [
    '/approval/staff-applications/2/decision',
    '/approval/admin-applications/4/decision',
  ]) {
    for (const decision of ['approve', 'decline']) {
      const response = await request(path, {
        method: 'POST',
        headers: {
          Origin: ORIGIN,
          'X-CSRF-Token': 'A'.repeat(43),
        },
        body: { decision },
      });

      assert.equal(response.status, 403);
    }
  }

  assert.deepEqual(staffDecisions, []);
  assert.deepEqual(adminDecisions, []);
});

test('OAuth callback rejects state and nonce mismatches', async () => {
  const badStateFlow = await beginOAuthLogin();
  const wrongState = await request(
    `/approval/oauth/callback?code=dashboard-code-1234567890&state=incorrect-state`,
    { headers: { Cookie: badStateFlow.oauthCookie } },
  );
  assert.equal(wrongState.status, 403);
  assert.equal(exchangedCode, null);

  const badNonceFlow = await beginOAuthLogin();
  oauthNonceOverride = 'incorrect-nonce';
  const wrongNonce = await finishOAuthLogin(badNonceFlow);
  assert.equal(wrongNonce.status, 403);
  assert.equal(cookieLines(wrongNonce.headers)
    .some((value) => value.startsWith('lh_approval_dashboard_session=')), false);
});

test('dashboard mutations require exact origin and CSRF and call isolated decision services', async () => {
  const flow = await beginOAuthLogin();
  const callback = await finishOAuthLogin(flow);
  const sessionCookie = cookiePair(callback.headers, 'lh_approval_dashboard_session');
  const dashboard = await request('/approval', { headers: { Cookie: sessionCookie } });
  const csrfToken = csrfFromPage(dashboard.body);

  const missingCsrf = await request('/approval/staff-applications/2/decision', {
    method: 'POST',
    headers: { Origin: ORIGIN, Cookie: sessionCookie },
    body: { decision: 'approve' },
  });
  const opaqueOrigin = await request('/approval/staff-applications/2/decision', {
    method: 'POST',
    headers: { Origin: 'null', Cookie: sessionCookie, 'X-CSRF-Token': csrfToken },
    body: { decision: 'approve' },
  });
  const staffDecision = await request('/approval/staff-applications/2/decision', {
    method: 'POST',
    headers: { Origin: ORIGIN, Cookie: sessionCookie, 'X-CSRF-Token': csrfToken },
    body: { decision: 'approve' },
  });
  const adminDecision = await request('/approval/admin-applications/4/decision', {
    method: 'POST',
    headers: { Origin: ORIGIN, Cookie: sessionCookie, 'X-CSRF-Token': csrfToken },
    body: { decision: 'decline' },
  });

  assert.equal(missingCsrf.status, 403);
  assert.equal(opaqueOrigin.status, 403);
  assert.equal(opaqueOrigin.body.error.code, 'CORS_ORIGIN_DENIED');
  assert.equal(staffDecision.status, 200);
  assert.match(staffDecision.body.message, /automatic resend is disabled/i);
  assert.equal(adminDecision.status, 200);
  assert.match(adminDecision.body.message, /automatic resend is disabled/i);
  assert.deepEqual(staffDecisions, [{ id: '2', decision: 'approve' }]);
  assert.deepEqual(adminDecisions, [{ id: '4', decision: 'reject' }]);
});

test('logout is a same-origin CSRF-protected POST', async () => {
  const flow = await beginOAuthLogin();
  const callback = await finishOAuthLogin(flow);
  const sessionCookie = cookiePair(callback.headers, 'lh_approval_dashboard_session');
  const dashboard = await request('/approval', { headers: { Cookie: sessionCookie } });
  const csrfToken = csrfFromPage(dashboard.body);

  const rejected = await request('/approval/logout', {
    method: 'POST',
    headers: { Origin: ORIGIN, Cookie: sessionCookie },
    body: {},
  });
  const accepted = await request('/approval/logout', {
    method: 'POST',
    headers: { Origin: ORIGIN, Cookie: sessionCookie, 'X-CSRF-Token': csrfToken },
    body: {},
  });

  assert.equal(rejected.status, 403);
  assert.equal(accepted.status, 204);
  assert.ok(cookieLines(accepted.headers)
    .some((value) => value.startsWith('lh_approval_dashboard_session=') && /Max-Age=0/.test(value)));
});
