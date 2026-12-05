const crypto = require('node:crypto');
const db = require('../config/db');
const {
  adminApplicationApproverEmail,
  approvalDashboardConfigured,
  approvalDashboardOAuthRedirectUri,
  publicApiBaseUrl,
} = require('../config/env');
const googleOAuth = require('../services/google-approval-oauth');
const adminApplicationDecisionService = require('../services/admin-application-decision-service');
const adminProvisioningService = require('../services/admin-provisioning-service');
const staffApplicationReviewService = require('../services/staff-application-review-service');
const {
  signCookie,
  verifyCookie,
  readCookie,
  writeCookie,
  clearCookie,
} = require('../services/admin-application-approval-security');

const PRE_AUTH_COOKIE = 'lh_approval_dashboard_pre_auth';
const OAUTH_COOKIE = 'lh_approval_dashboard_oauth';
const SESSION_COOKIE = 'lh_approval_dashboard_session';
const OAUTH_COOKIE_MAX_AGE_SECONDS = 10 * 60;
const SESSION_MAX_AGE_SECONDS = 30 * 60;
const PRE_AUTH_COOKIE_PATH = '/approval';
const OAUTH_COOKIE_PATH = '/approval/oauth/callback';
const SESSION_COOKIE_PATH = '/approval';
const APPROVAL_DASHBOARD_ORIGIN = publicApiBaseUrl
  ? new URL(publicApiBaseUrl).origin
  : '';

function setPrivateHeaders(res, nonce) {
  res.set({
    'Cache-Control': 'no-store, no-cache, must-revalidate',
    Pragma: 'no-cache',
    'Referrer-Policy': 'same-origin',
    'X-Content-Type-Options': 'nosniff',
    'X-Frame-Options': 'DENY',
    'Content-Security-Policy': [
      "default-src 'none'",
      nonce ? `script-src 'nonce-${nonce}'` : '',
      "connect-src 'self'",
      "style-src 'unsafe-inline'",
      "form-action 'self'",
      "base-uri 'none'",
      "frame-ancestors 'none'",
    ].filter(Boolean).join('; '),
  });
}

function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;',
  })[character]);
}

function htmlPage(title, content) {
  return `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>${title}</title><style>
    body{font-family:Arial,sans-serif;max-width:76rem;margin:5vh auto;padding:0 1.25rem;color:#202124}
    button{border:0;border-radius:4px;padding:.65rem .9rem;font-weight:bold;cursor:pointer}
    button:disabled{opacity:.6;cursor:wait}.approve{background:#188038;color:white}.decline{background:#b3261e;color:white}
    table{width:100%;border-collapse:collapse;margin:1rem 0 2.5rem}th,td{text-align:left;padding:.65rem;border-bottom:1px solid #dadce0;vertical-align:top}
    th{background:#f8f9fa}.actions{display:flex;gap:.5rem}.muted{color:#5f6368}.status{font-weight:bold}
    #dashboard-status{min-height:1.5rem}
  </style></head><body><main><h1>${title}</h1>${content}</main></body></html>`;
}

function genericPage(res, status, message) {
  setPrivateHeaders(res);
  return res.status(status).type('html').send(htmlPage('LabadaHub Approval Dashboard', `<p>${message}</p>`));
}

function safeErrorCode(error) {
  if (typeof (error && error.code) === 'string' &&
      /^[A-Za-z0-9_-]{1,40}$/.test(error.code)) {
    return error.code;
  }
  if (typeof (error && error.name) === 'string' &&
      /^[A-Za-z0-9_-]{1,40}$/.test(error.name)) {
    return error.name;
  }
  return 'UNKNOWN';
}

function sameOrigin(req) {
  return Boolean(APPROVAL_DASHBOARD_ORIGIN) &&
    req.get('Origin') === APPROVAL_DASHBOARD_ORIGIN;
}

function equalSecret(left, right) {
  if (typeof left !== 'string' || typeof right !== 'string') {
    return false;
  }
  const leftBuffer = Buffer.from(left, 'utf8');
  const rightBuffer = Buffer.from(right, 'utf8');
  return leftBuffer.length === rightBuffer.length &&
    crypto.timingSafeEqual(leftBuffer, rightBuffer);
}

function isValidCsrfToken(value) {
  return typeof value === 'string' && /^[A-Za-z0-9_-]{40,}$/.test(value);
}

function getDashboardSession(req) {
  const session = verifyCookie(SESSION_COOKIE, readCookie(req, SESSION_COOKIE));
  if (
    !session ||
    session.email !== adminApplicationApproverEmail ||
    session.emailVerified !== true ||
    !isValidCsrfToken(session.csrfToken)
  ) {
    return null;
  }
  return session;
}

function createLoginPage(res) {
  const csrfToken = crypto.randomBytes(32).toString('base64url');
  const payload = {
    csrfToken,
    expiresAt: Date.now() + OAUTH_COOKIE_MAX_AGE_SECONDS * 1000,
  };
  writeCookie(
    res,
    PRE_AUTH_COOKIE,
    signCookie(PRE_AUTH_COOKIE, payload),
    PRE_AUTH_COOKIE_PATH,
    OAUTH_COOKIE_MAX_AGE_SECONDS,
  );
  const nonce = crypto.randomBytes(18).toString('base64');
  setPrivateHeaders(res, nonce);
  return res.type('html').send(htmlPage(
    'LabadaHub Approval Dashboard',
    `<p>Sign in with the verified Google account authorized to review LabadaHub applications.</p>
     <p id="dashboard-status" role="status" aria-live="polite"></p>
     <button id="google-sign-in" type="button">Sign in with Google</button>
     <script nonce="${nonce}">
       const csrfToken = ${JSON.stringify(csrfToken)};
       const button = document.getElementById('google-sign-in');
       const status = document.getElementById('dashboard-status');
       button.addEventListener('click', async () => {
         button.disabled = true;
         status.textContent = 'Starting secure sign-in...';
         try {
           const response = await fetch('/approval/oauth/start', {
             method: 'POST',
             credentials: 'same-origin',
             headers: {'Content-Type': 'application/json'},
             body: JSON.stringify({csrfToken})
           });
           const result = await response.json();
           if (!response.ok || typeof result.authorizationUrl !== 'string') {
             throw new Error('Sign-in could not be started.');
           }
           const authorizationUrl = new URL(result.authorizationUrl);
           if (authorizationUrl.origin !== 'https://accounts.google.com') {
             throw new Error('Sign-in could not be started.');
           }
           window.location.replace(authorizationUrl.href);
         } catch {
           status.textContent = 'Secure sign-in could not be started. Please try again.';
           button.disabled = false;
         }
       });
     </script>`,
  ));
}

function displayStatus(role, application) {
  if (role === 'staff') {
    const applicationStatus = {
      pending_approval: 'Pending approval',
      approved: 'Approved',
      rejected: 'Declined',
      expired: 'Expired',
      completed: 'Completed',
    }[application.status] || 'Unavailable';
    const notificationStatus = application.status === 'approved'
      ? application.invitation_delivery_status
      : application.status === 'rejected'
        ? application.rejection_notification_status
        : '';
    return {
      applicationStatus,
      deliveryStatus: formatDeliveryStatus(notificationStatus),
    };
  }

  const applicationStatus = {
    pending_approval: 'Pending approval',
    pending_verification: 'Approved — awaiting applicant verification',
    rejected: 'Declined',
    expired: 'Expired',
    email_failed: 'Notification failed',
    completed: 'Completed',
  }[application.status] || 'Unavailable';
  const notificationStatus = application.status === 'pending_verification'
    ? application.verification_delivery_status
    : application.status === 'rejected'
      ? application.rejection_notification_status
      : '';
  return {
    applicationStatus,
    deliveryStatus: formatDeliveryStatus(notificationStatus),
  };
}

function formatDeliveryStatus(value) {
  const statuses = {
    not_sent: 'Not sent',
    pending: 'Pending delivery — do not resend automatically',
    sent: 'Accepted by email provider; delivery unconfirmed',
    unknown: 'Unknown delivery — do not resend automatically',
  };
  return statuses[value] || '';
}

function renderRows(role, applications) {
  if (applications.length === 0) {
    return '<tr><td colspan="6" class="muted">No applications.</td></tr>';
  }
  return applications.map((application) => {
    const id = Number(application.id);
    const { applicationStatus, deliveryStatus } = displayStatus(role, application);
    const requestedRole = role === 'staff'
      ? (application.requested_role === 'staff' ? 'Staff' : 'Unavailable')
      : 'Admin';
    const canDecide = application.status === 'pending_approval' &&
      Number.isSafeInteger(id) && id > 0;
    const actions = canDecide
      ? `<div class="actions">
           <button class="approve" data-decision="approve" data-id="${id}" data-role="${role}">APPROVE</button>
           <button class="decline" data-decision="decline" data-id="${id}" data-role="${role}">DECLINE</button>
         </div>`
      : '<span class="muted">—</span>';
    return `<tr>
      <td>${escapeHtml(application.full_name)}</td>
      <td>${escapeHtml(application.email)}</td>
      <td>${escapeHtml(requestedRole)}</td>
      <td><span class="status">${escapeHtml(applicationStatus)}</span></td>
      <td>${escapeHtml(deliveryStatus)}</td>
      <td>${actions}</td>
    </tr>`;
  }).join('');
}

function dashboardScript(nonce, csrfToken) {
  return `<script nonce="${nonce}">
    const csrfToken = ${JSON.stringify(csrfToken)};
    const status = document.getElementById('dashboard-status');
    document.querySelectorAll('[data-decision]').forEach((button) => {
      button.addEventListener('click', async () => {
        const action = button.dataset.decision;
        const role = button.dataset.role;
        const applicationId = button.dataset.id;
        if (!window.confirm(action === 'approve' ? 'Approve this application?' : 'Decline this application?')) return;
        document.querySelectorAll('[data-decision]').forEach((item) => { item.disabled = true; });
        status.textContent = 'Recording decision...';
        try {
          const response = await fetch('/approval/' + role + '-applications/' + applicationId + '/decision', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken},
            body: JSON.stringify({decision: action})
          });
          const result = await response.json();
          status.textContent = result.message || 'The decision could not be recorded.';
          if (response.ok) window.location.reload();
          else document.querySelectorAll('[data-decision]').forEach((item) => { item.disabled = false; });
        } catch {
          status.textContent = 'The decision could not be recorded. Please reload and check the application status.';
          document.querySelectorAll('[data-decision]').forEach((item) => { item.disabled = false; });
        }
      });
    });
    document.getElementById('sign-out').addEventListener('click', async () => {
      try {
        const response = await fetch('/approval/logout', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken},
          body: '{}'
        });
        if (response.ok) window.location.replace('/approval');
        else status.textContent = 'Sign out could not be completed.';
      } catch {
        status.textContent = 'Sign out could not be completed.';
      }
    });
  </script>`;
}

async function loadApplications() {
  const [staffResult, adminResult] = await Promise.all([
    db.query(
      `SELECT id, full_name, email, requested_role, status,
              invitation_delivery_status, rejection_notification_status
       FROM staff_applications
       ORDER BY created_at DESC, id DESC
       LIMIT 100`,
    ),
    db.query(
      `SELECT id, full_name, email, status,
              verification_delivery_status, rejection_notification_status
       FROM admin_applications
       ORDER BY created_at DESC, id DESC
       LIMIT 100`,
    ),
  ]);
  return {
    staffApplications: staffResult[0],
    adminApplications: adminResult[0],
  };
}

async function renderDashboard(req, res) {
  const session = getDashboardSession(req);
  if (!session) {
    clearCookie(res, SESSION_COOKIE, SESSION_COOKIE_PATH);
    return createLoginPage(res);
  }
  if (!approvalDashboardConfigured || !googleOAuth.isConfigured(approvalDashboardOAuthRedirectUri)) {
    return genericPage(res, 503, 'Dashboard Google sign-in is not configured.');
  }

  try {
    const { staffApplications, adminApplications } = await loadApplications();
    let provisioningStatus = null;
    try {
      provisioningStatus = await adminProvisioningService.getProvisioningStatus();
    } catch (error) {
      console.error('Admin provisioning status could not be loaded.', {
        code: safeErrorCode(error),
      });
    }

    const provisioningNotice = provisioningStatus === null
      ? '<p>Admin setup availability could not be checked. Please try again later.</p>'
      : provisioningStatus.available
        ? '<p><a href="/approval/provision-admin">Continue authorized Admin setup</a></p>'
        : '<p>First Admin authorization is required before Admin setup is available.</p>';
    const nonce = crypto.randomBytes(18).toString('base64');
    setPrivateHeaders(res, nonce);
    return res.type('html').send(htmlPage(
      'LabadaHub Approval Dashboard',
      `<p>Signed in as ${escapeHtml(session.email)}.</p>
       ${provisioningNotice}
       <button id="sign-out" type="button">Sign out</button>
       <p id="dashboard-status" role="status" aria-live="polite"></p>
       <section aria-labelledby="staff-applications-heading">
         <h2 id="staff-applications-heading">Staff Applications</h2>
         <table><thead><tr><th>Applicant</th><th>Email</th><th>Requested role</th><th>Status</th><th>Notification delivery</th><th>Decision</th></tr></thead>
         <tbody>${renderRows('staff', staffApplications)}</tbody></table>
       </section>
       <section aria-labelledby="admin-applications-heading">
         <h2 id="admin-applications-heading">Admin Applications</h2>
         <table><thead><tr><th>Applicant</th><th>Email</th><th>Requested role</th><th>Status</th><th>Applicant notification</th><th>Decision</th></tr></thead>
         <tbody>${renderRows('admin', adminApplications)}</tbody></table>
       </section>
       ${dashboardScript(nonce, session.csrfToken)}`,
    ));
  } catch (error) {
    console.error('Approval dashboard data could not be loaded.', {
      code: safeErrorCode(error),
    });
    return genericPage(res, 503, 'Application data could not be loaded. Please try again later.');
  }
}

function validRequestCsrf(req, expectedToken) {
  const supplied = req.get('X-CSRF-Token') || (req.body && req.body.csrfToken);
  return isValidCsrfToken(expectedToken) && equalSecret(supplied, expectedToken);
}

function requireJson(req, res) {
  if (!req.is('application/json')) {
    res.status(415).json({ message: 'A JSON request is required.' });
    return false;
  }
  if (!req.body || typeof req.body !== 'object' || Array.isArray(req.body)) {
    res.status(400).json({ message: 'A valid request body is required.' });
    return false;
  }
  return true;
}

async function startOAuth(req, res) {
  if (!approvalDashboardConfigured || !googleOAuth.isConfigured(approvalDashboardOAuthRedirectUri)) {
    return res.status(503).json({ message: 'Dashboard Google sign-in is not configured.' });
  }
  if (!sameOrigin(req)) {
    return res.status(403).json({ message: 'This request is not authorized.' });
  }
  if (!requireJson(req, res)) {
    return undefined;
  }
  const preAuth = verifyCookie(PRE_AUTH_COOKIE, readCookie(req, PRE_AUTH_COOKIE));
  if (!preAuth || !validRequestCsrf(req, preAuth.csrfToken)) {
    return res.status(403).json({ message: 'This sign-in request is invalid or expired.' });
  }

  try {
    const state = crypto.randomBytes(32).toString('base64url');
    const nonce = crypto.randomBytes(32).toString('base64url');
    const codeVerifier = crypto.randomBytes(32).toString('base64url');
    const codeChallenge = crypto.createHash('sha256')
      .update(codeVerifier, 'utf8')
      .digest('base64url');
    const authorizationUrl = await googleOAuth.createAuthorizationUrl({
      state,
      nonce,
      codeChallenge,
      redirectUri: approvalDashboardOAuthRedirectUri,
    });
    writeCookie(
      res,
      OAUTH_COOKIE,
      signCookie(OAUTH_COOKIE, {
        state,
        nonce,
        codeVerifier,
        expiresAt: Date.now() + OAUTH_COOKIE_MAX_AGE_SECONDS * 1000,
      }),
      OAUTH_COOKIE_PATH,
      OAUTH_COOKIE_MAX_AGE_SECONDS,
    );
    clearCookie(res, PRE_AUTH_COOKIE, PRE_AUTH_COOKIE_PATH);
    return res.json({ authorizationUrl });
  } catch (error) {
    console.error('Approval dashboard OAuth initiation failed.', {
      code: safeErrorCode(error),
    });
    return res.status(503).json({ message: 'Secure sign-in could not be started.' });
  }
}

async function handleOAuthCallback(req, res) {
  const flow = verifyCookie(OAUTH_COOKIE, readCookie(req, OAUTH_COOKIE));
  clearCookie(res, OAUTH_COOKIE, OAUTH_COOKIE_PATH);
  if (
    !approvalDashboardConfigured ||
    !googleOAuth.isConfigured(approvalDashboardOAuthRedirectUri) ||
    !flow ||
    typeof req.query.state !== 'string' ||
    !equalSecret(req.query.state, flow.state) ||
    typeof req.query.code !== 'string' ||
    req.query.code.length < 1 ||
    req.query.code.length > 4096 ||
    /[\u0000-\u001F\u007F]/.test(req.query.code) ||
    !/^[A-Za-z0-9_-]{40,}$/.test(flow.codeVerifier)
  ) {
    return genericPage(res, 403, 'Google sign-in could not be verified. Please try again.');
  }

  try {
    const idToken = await googleOAuth.exchangeAuthorizationCode(
      req.query.code,
      flow.codeVerifier,
      approvalDashboardOAuthRedirectUri,
    );
    const identity = await googleOAuth.verifyIdentity(
      idToken,
      approvalDashboardOAuthRedirectUri,
    );
    if (
      identity.email !== adminApplicationApproverEmail ||
      identity.emailVerified !== true ||
      !equalSecret(identity.nonce, flow.nonce)
    ) {
      return genericPage(res, 403, 'Sign in with the configured, verified approver account.');
    }

    const session = {
      email: identity.email,
      emailVerified: true,
      csrfToken: crypto.randomBytes(32).toString('base64url'),
      expiresAt: Date.now() + SESSION_MAX_AGE_SECONDS * 1000,
    };
    writeCookie(
      res,
      SESSION_COOKIE,
      signCookie(SESSION_COOKIE, session),
      SESSION_COOKIE_PATH,
      SESSION_MAX_AGE_SECONDS,
    );
    setPrivateHeaders(res);
    return res.redirect(303, '/approval');
  } catch (error) {
    console.error('Approval dashboard OAuth callback failed.', {
      code: safeErrorCode(error),
    });
    return genericPage(res, 403, 'Google sign-in could not be verified. Please try again.');
  }
}

async function submitDecision(req, res) {
  if (!requireJson(req, res)) {
    return undefined;
  }
  if (!sameOrigin(req)) {
    return res.status(403).json({ message: 'This decision request is not authorized.' });
  }
  const session = getDashboardSession(req);
  if (!session || !validRequestCsrf(req, session.csrfToken)) {
    return res.status(403).json({ message: 'This decision request is invalid or expired.' });
  }

  const applicationId = String(req.params.applicationId);
  const decision = req.body.decision;
  if (!/^[1-9]\d*$/.test(applicationId) ||
      !Number.isSafeInteger(Number(applicationId)) ||
      !['approve', 'decline'].includes(decision)) {
    return res.status(400).json({ message: 'The application decision is invalid.' });
  }

  try {
    if (req.params.role === 'staff') {
      const result = await staffApplicationReviewService.decideStaffApplicationById(
        applicationId,
        decision,
      );
      if (result.outcome === 'unavailable') {
        return res.status(409).json({ message: 'This Staff application is no longer pending.' });
      }
      const delivery = result.notificationStatus === 'unknown'
        ? 'Invitation delivery is unknown; automatic resend is disabled.'
        : 'Invitation email was accepted by the email provider; delivery is unconfirmed.';
      return res.json({ message: `Staff application decision recorded. ${delivery}` });
    }

    const result = await adminApplicationDecisionService.decideAdminApplicationById(
      applicationId,
      decision === 'approve' ? 'approve' : 'reject',
    );
    if (result.outcome === 'unavailable') {
      return res.status(409).json({ message: 'This Admin application is no longer pending.' });
    }
    const delivery = result.notificationSent
      ? 'Applicant email was accepted by the email provider; delivery is unconfirmed.'
      : 'Applicant email delivery is unknown; automatic resend is disabled.';
    return res.json({ message: `Admin application decision recorded. ${delivery}` });
  } catch (error) {
    console.error('Approval dashboard decision failed.', {
      role: req.params.role,
      code: safeErrorCode(error),
    });
    return res.status(503).json({ message: 'The decision could not be completed. Check the application status before retrying.' });
  }
}

async function renderAdminProvisioningPage(req, res) {
  const session = getDashboardSession(req);
  if (!session) {
    clearCookie(res, SESSION_COOKIE, SESSION_COOKIE_PATH);
    return createLoginPage(res);
  }
  if (!approvalDashboardConfigured || !googleOAuth.isConfigured(approvalDashboardOAuthRedirectUri)) {
    return genericPage(res, 503, 'Dashboard Google sign-in is not configured.');
  }

  try {
    const provisioningStatus = await adminProvisioningService.getProvisioningStatus();
    if (!provisioningStatus.available) {
      return genericPage(res, 409, 'No active, authorized Admin provisioning is available.');
    }

    const nonce = crypto.randomBytes(18).toString('base64');
    setPrivateHeaders(res, nonce);
    return res.type('html').send(htmlPage(
      'Set Up LabadaHub Admin Account',
      `<p>Set a password for the verified LabadaHub approver account.</p>
       <form id="provisioning-form">
         <label for="full-name">Full name</label>
         <input id="full-name" name="full_name" type="text" maxlength="100" autocomplete="name" required>
         <label for="password">Password</label>
         <input id="password" name="password" type="password" minlength="8" autocomplete="new-password" required>
         <button id="submit-provisioning" type="submit">Create Admin account</button>
       </form>
       <p id="provisioning-status" role="status" aria-live="polite"></p>
       <script nonce="${nonce}">
         const csrfToken = ${JSON.stringify(session.csrfToken)};
         const form = document.getElementById('provisioning-form');
         const status = document.getElementById('provisioning-status');
         const submit = document.getElementById('submit-provisioning');
         form.addEventListener('submit', async (event) => {
           event.preventDefault();
           submit.disabled = true;
           status.textContent = 'Creating the Admin account...';
           const data = new FormData(form);
           try {
             const response = await fetch('/approval/provision-admin', {
               method: 'POST',
               credentials: 'same-origin',
               headers: {
                 'Content-Type': 'application/json',
                 'X-CSRF-Token': csrfToken
               },
               body: JSON.stringify({
                 full_name: data.get('full_name'),
                 password: data.get('password')
               })
             });
             const result = await response.json();
             status.textContent = result.message || 'The Admin account could not be created.';
             if (response.ok) {
               form.reset();
               window.location.replace('/approval');
             } else {
               submit.disabled = false;
             }
           } catch {
             status.textContent = 'The Admin account could not be created. Please check the status before retrying.';
             submit.disabled = false;
           }
         });
       </script>`,
    ));
  } catch (error) {
    console.error('Admin provisioning page could not be loaded.', {
      code: safeErrorCode(error),
    });
    return genericPage(res, 503, 'Admin provisioning is not available.');
  }
}

async function completeAdminProvisioning(req, res) {
  if (!requireJson(req, res)) {
    return undefined;
  }
  if (!sameOrigin(req)) {
    return res.status(403).json({ message: 'This request is not authorized.' });
  }
  const session = getDashboardSession(req);
  if (!session || !validRequestCsrf(req, session.csrfToken)) {
    return res.status(403).json({ message: 'This provisioning request is invalid or expired.' });
  }

  try {
    const result = await adminProvisioningService.completeProvisioning({
      fullName: req.body.full_name,
      password: req.body.password,
    });
    if (result.outcome === 'account_exists') {
      return res.status(409).json({ message: 'An account already exists for the authorized mailbox.' });
    }
    if (result.outcome === 'unavailable') {
      return res.status(409).json({ message: 'Admin provisioning is no longer available.' });
    }
    return res.status(201).json({
      message: 'The Admin account was created. You can now sign in with your password.',
    });
  } catch (error) {
    if (
      error.code === 'ADMIN_PROVISIONING_INVALID_NAME' ||
      error.code === 'ADMIN_PROVISIONING_INVALID_PASSWORD'
    ) {
      return res.status(400).json({ message: 'The account details do not meet the requirements.' });
    }
    console.error('Admin provisioning completion failed.', {
      code: safeErrorCode(error),
    });
    return res.status(503).json({
      message: 'The Admin account could not be created. Check the provisioning status before retrying.',
    });
  }
}

function logout(req, res) {
  if (!requireJson(req, res)) {
    return undefined;
  }
  if (!sameOrigin(req)) {
    return res.status(403).json({ message: 'This request is not authorized.' });
  }
  const session = getDashboardSession(req);
  if (!session || !validRequestCsrf(req, session.csrfToken)) {
    return res.status(403).json({ message: 'This sign-out request is invalid or expired.' });
  }
  clearCookie(res, SESSION_COOKIE, SESSION_COOKIE_PATH);
  return res.status(204).end();
}

module.exports = {
  renderDashboard,
  startOAuth,
  handleOAuthCallback,
  submitDecision,
  renderAdminProvisioningPage,
  completeAdminProvisioning,
  logout,
};
