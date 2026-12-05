const crypto = require('node:crypto');
const db = require('../config/db');
const {
  adminApplicationApproverEmail,
  firstAdminEmail,
  publicApiBaseUrl,
} = require('../config/env');
const {
  signCookie,
  verifyCookie,
  readCookie,
  writeCookie,
  clearCookie,
} = require('../services/admin-application-approval-security');

const SESSION_COOKIE = 'lh_first_admin_provisioning_session';
const SESSION_COOKIE_PATH = '/first-admin/provisioning';
const SESSION_MAX_AGE_SECONDS = 10 * 60;
const CONFIGURED_BROWSER_ORIGIN = publicApiBaseUrl
  ? new URL(publicApiBaseUrl).origin
  : '';

function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;',
  })[character]);
}

function safeJson(value) {
  return JSON.stringify(value).replace(/[<>&\u2028\u2029]/g, (character) => ({
    '<': '\\u003c',
    '>': '\\u003e',
    '&': '\\u0026',
    '\u2028': '\\u2028',
    '\u2029': '\\u2029',
  })[character]);
}

function setPrivateHeaders(res, nonce) {
  res.set({
    'Cache-Control': 'no-store, no-cache, must-revalidate, private',
    Pragma: 'no-cache',
    Expires: '0',
    'Referrer-Policy': 'no-referrer',
    'X-Content-Type-Options': 'nosniff',
    'X-Frame-Options': 'DENY',
    'Permissions-Policy': 'camera=(), microphone=(), geolocation=()',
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

function clearSessionAndRedirect(res) {
  clearCookie(res, SESSION_COOKIE, SESSION_COOKIE_PATH);
  return res.redirect(303, '/first-admin/provisioning/login');
}

function setSessionResponseHeaders(_req, res, next) {
  setPrivateHeaders(res);
  return next();
}

function requireConfiguredBrowserOrigin(req, res, next) {
  const origin = req.get('Origin');
  if (!CONFIGURED_BROWSER_ORIGIN || typeof origin !== 'string' || origin !== CONFIGURED_BROWSER_ORIGIN) {
    return res.status(403).json({ message: 'A valid same-origin request is required.' });
  }
  return next();
}

function requireConfiguredFirstAdmin(req, res, next) {
  if (!firstAdminEmail) {
    return res.status(503).json({ message: 'First Admin provisioning is not configured.' });
  }
  if (
    !req.user ||
    req.user.role !== 'admin' ||
    typeof req.user.email !== 'string' ||
    req.user.email.trim().toLowerCase() !== firstAdminEmail
  ) {
    return res.status(403).json({ message: 'Only the configured First Admin can open this page.' });
  }
  return next();
}

async function requireFirstAdminProvisioningSession(req, res, next) {
  setPrivateHeaders(res);
  if (!firstAdminEmail) {
    return res.status(503).type('html').send(
      '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Admin provisioning unavailable</title></head><body><main><h1>Admin provisioning unavailable</h1><p>First Admin provisioning is not configured.</p></main></body></html>',
    );
  }

  const session = verifyCookie(
    SESSION_COOKIE,
    readCookie(req, SESSION_COOKIE),
  );
  if (!session || !/^[1-9]\d*$/.test(String(session.userId || ''))) {
    return clearSessionAndRedirect(res);
  }

  try {
    const [rows] = await db.query(
      `SELECT id, email, role
       FROM users
       WHERE id = ? AND is_active = TRUE
       LIMIT 1`,
      [String(session.userId)],
    );
    const user = rows[0];
    if (
      !user ||
      String(user.id) !== String(session.userId) ||
      user.role !== 'admin' ||
      typeof user.email !== 'string' ||
      user.email.trim().toLowerCase() !== firstAdminEmail
    ) {
      return clearSessionAndRedirect(res);
    }
    return next();
  } catch (error) {
    return next(error);
  }
}

function createSession(req, res) {
  if (!firstAdminEmail || !adminApplicationApproverEmail) {
    return res.status(503).json({ message: 'First Admin provisioning is not configured.' });
  }
  const expiresAt = Date.now() + SESSION_MAX_AGE_SECONDS * 1000;
  writeCookie(
    res,
    SESSION_COOKIE,
    signCookie(SESSION_COOKIE, { userId: String(req.user.id), expiresAt }),
    SESSION_COOKIE_PATH,
    SESSION_MAX_AGE_SECONDS,
  );
  return res.status(204).end();
}

function logoutSession(_req, res) {
  clearCookie(res, SESSION_COOKIE, SESSION_COOKIE_PATH);
  return res.status(204).end();
}

function renderLoginPage(_req, res) {
  const nonce = crypto.randomBytes(18).toString('base64');
  setPrivateHeaders(res, nonce);
  if (!firstAdminEmail || !adminApplicationApproverEmail) {
    return res.status(503).type('html').send(
      '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Admin provisioning unavailable</title></head><body><main><h1>Admin provisioning unavailable</h1><p>First Admin provisioning is not configured.</p></main></body></html>',
    );
  }

  const firstAdminEmailJson = safeJson(firstAdminEmail);
  const firstAdminEmailHtml = escapeHtml(firstAdminEmail);
  const nonceAttribute = escapeHtml(nonce);
  const page = `<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>First Admin sign-in | LabadaHub</title>
  <style>
    body{font-family:Arial,sans-serif;max-width:42rem;margin:6vh auto;padding:0 1.25rem;color:#202124}
    main{border:1px solid #dadce0;border-radius:8px;padding:1.5rem}
    label{display:block;margin:1.2rem 0 .4rem;font-weight:bold}
    input,button{box-sizing:border-box;width:100%;padding:.75rem;font:inherit}
    button{margin-top:1rem;border:0;border-radius:4px;background:#07577c;color:#fff;font-weight:bold;cursor:pointer}
    button:disabled{opacity:.6;cursor:wait}
    #provisioning-login-status{min-height:3rem;margin-top:1rem}
  </style>
</head>
<body>
  <main>
    <h1>First Admin sign-in</h1>
    <p>Sign in with the configured First Admin account to access the provisioning authorization page.</p>
    <form id="first-admin-provisioning-login-form">
      <label for="first-admin-login-email">Configured First Admin account</label>
      <input id="first-admin-login-email" type="email" value="${firstAdminEmailHtml}" readonly>
      <label for="first-admin-login-password">Current password</label>
      <input id="first-admin-login-password" type="password" autocomplete="current-password" required>
      <button id="first-admin-login-submit" type="submit">Continue</button>
    </form>
    <p id="provisioning-login-status" role="status" aria-live="polite"></p>
  </main>
  <script nonce="${nonceAttribute}">
    (() => {
      const firstAdminEmail = ${firstAdminEmailJson};
      const form = document.getElementById('first-admin-provisioning-login-form');
      const passwordInput = document.getElementById('first-admin-login-password');
      const submitButton = document.getElementById('first-admin-login-submit');
      const status = document.getElementById('provisioning-login-status');

      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (submitButton.disabled) {
          return;
        }

        submitButton.disabled = true;
        status.textContent = 'Verifying the configured First Admin...';
        let currentPassword = passwordInput.value;
        let loginPayload = null;
        let bearerToken = '';

        try {
          const loginResponse = await fetch('/api/v1/auth/login', {
            method: 'POST',
            credentials: 'omit',
            cache: 'no-store',
            redirect: 'error',
            headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
            body: JSON.stringify({
              email: firstAdminEmail,
              password: currentPassword,
              role: 'admin'
            })
          });
          try {
            loginPayload = await loginResponse.json();
          } catch {
            loginPayload = null;
          }

          if (!loginResponse.ok || !loginPayload || typeof loginPayload.token !== 'string') {
            status.textContent = 'First Admin sign-in could not be verified. Check the configured account and current password.';
            submitButton.disabled = false;
            return;
          }

          const user = loginPayload.user;
          if (
            !user ||
            typeof user.email !== 'string' ||
            user.email.trim().toLowerCase() !== firstAdminEmail ||
            user.role !== 'admin'
          ) {
            status.textContent = 'Only the configured First Admin can open this page.';
            submitButton.disabled = false;
            return;
          }

          bearerToken = loginPayload.token;
          loginPayload = null;
          const sessionResponse = await fetch('/first-admin/provisioning/session', {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'error',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'Authorization': 'Bearer ' + bearerToken
            },
            body: '{}'
          });

          if (sessionResponse.status !== 204) {
            status.textContent = sessionResponse.status === 401 || sessionResponse.status === 403
              ? 'This account is not authorized to access the First Admin page.'
              : 'A secure First Admin session could not be started. Please try again.';
            submitButton.disabled = false;
            return;
          }

          window.location.replace('/first-admin/provisioning');
        } catch {
          status.textContent = 'Sign-in could not be completed. No authorization request was sent.';
          submitButton.disabled = false;
        } finally {
          currentPassword = '';
          loginPayload = null;
          bearerToken = '';
          passwordInput.value = '';
        }
      });
    })();
  </script>
</body>
</html>`;
  return res.status(200).type('html').send(page);
}

function renderPage(req, res) {
  const nonce = crypto.randomBytes(18).toString('base64');
  setPrivateHeaders(res, nonce);

  if (!firstAdminEmail || !adminApplicationApproverEmail) {
    return res.status(503).type('html').send(
      '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Admin provisioning unavailable</title></head><body><main><h1>Admin provisioning unavailable</h1><p>First Admin provisioning is not configured.</p></main></body></html>',
    );
  }

  const firstAdminEmailJson = safeJson(firstAdminEmail);
  const targetEmailJson = safeJson(adminApplicationApproverEmail);
  const nonceAttribute = escapeHtml(nonce);
  const page = `<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Authorize Admin setup | LabadaHub</title>
  <style>
    body{font-family:Arial,sans-serif;max-width:42rem;margin:6vh auto;padding:0 1.25rem;color:#202124}
    main{border:1px solid #dadce0;border-radius:8px;padding:1.5rem}
    label{display:block;margin:1.2rem 0 .4rem;font-weight:bold}
    input,button{box-sizing:border-box;width:100%;padding:.75rem;font:inherit}
    button{margin-top:1rem;border:0;border-radius:4px;background:#07577c;color:#fff;font-weight:bold;cursor:pointer}
    button:disabled{opacity:.6;cursor:wait}
    #provisioning-status{min-height:3rem;margin-top:1rem}
  </style>
</head>
<body>
  <main>
    <button id="first-admin-provisioning-logout" type="button">Sign out</button>
    <h1>Authorize one-time Admin setup</h1>
    <p><strong>Step 1 — First Admin authorization.</strong> Sign in as the configured First Admin and re-enter that account's current password.</p>
    <p>Fixed target mailbox: <strong>${escapeHtml(adminApplicationApproverEmail)}</strong></p>
    <p>This grants a 15-minute setup window only. It does not create an Admin account. The target mailbox must separately sign in with its verified Google account and finish setup.</p>
    <form id="first-admin-provisioning-form">
      <label for="first-admin-email">Configured First Admin account</label>
      <input id="first-admin-email" type="email" value="${escapeHtml(firstAdminEmail)}" readonly>
      <label for="first-admin-password">Current First Admin password</label>
      <input id="first-admin-password" type="password" autocomplete="current-password" required>
      <button id="authorize-provisioning" type="submit">Authorize 15-minute setup</button>
    </form>
    <p id="provisioning-status" role="status" aria-live="polite"></p>
  </main>
  <script nonce="${nonceAttribute}">
    (() => {
      const firstAdminEmail = ${firstAdminEmailJson};
      const targetEmail = ${targetEmailJson};
      const form = document.getElementById('first-admin-provisioning-form');
      const passwordInput = document.getElementById('first-admin-password');
      const submitButton = document.getElementById('authorize-provisioning');
      const logoutButton = document.getElementById('first-admin-provisioning-logout');
      const status = document.getElementById('provisioning-status');

      logoutButton.addEventListener('click', async () => {
        logoutButton.disabled = true;
        status.textContent = 'Signing out...';
        try {
          const response = await fetch('/first-admin/provisioning/logout', {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'error',
            headers: {'Accept': 'application/json'}
          });
          if (response.status === 204) {
            window.location.replace('/first-admin/provisioning/login');
            return;
          }
          status.textContent = 'Sign-out could not be completed. Please try again.';
        } catch {
          status.textContent = 'Sign-out could not be completed. Please try again.';
        }
        logoutButton.disabled = false;
      });

      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (submitButton.disabled) {
          return;
        }

        submitButton.disabled = true;
        status.textContent = 'Verifying the configured First Admin...';
        let currentPassword = passwordInput.value;
        let loginPayload = null;
        let bearerToken = '';
        let authorizationRequestSent = false;

        try {
          let loginResponse;
          try {
            loginResponse = await fetch('/api/v1/auth/login', {
              method: 'POST',
              credentials: 'omit',
              cache: 'no-store',
              redirect: 'error',
              headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
              body: JSON.stringify({
                email: firstAdminEmail,
                password: currentPassword,
                role: 'admin'
              })
            });
          } catch {
            status.textContent = 'Could not reach sign-in. No provisioning authorization was sent. Check the connection and try again.';
            submitButton.disabled = false;
            return;
          }

          try {
            loginPayload = await loginResponse.json();
          } catch {
            loginPayload = null;
          }

          if (!loginResponse.ok || !loginPayload || typeof loginPayload.token !== 'string') {
            status.textContent = 'First Admin sign-in could not be verified. Check the configured account and current password.';
            submitButton.disabled = false;
            return;
          }

          const user = loginPayload.user;
          if (
            !user ||
            typeof user.email !== 'string' ||
            user.email.trim().toLowerCase() !== firstAdminEmail ||
            user.role !== 'admin'
          ) {
            status.textContent = 'Only the configured First Admin account can authorize provisioning.';
            submitButton.disabled = false;
            return;
          }

          bearerToken = loginPayload.token;
          loginPayload = null;
          status.textContent = 'Re-authenticated. Requesting the one-time authorization...';
          authorizationRequestSent = true;

          let authorizationResponse;
          try {
            authorizationResponse = await fetch('/api/v1/auth/admin-provisioning/authorize', {
              method: 'POST',
              credentials: 'omit',
              cache: 'no-store',
              redirect: 'error',
              headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'Authorization': 'Bearer ' + bearerToken
              },
              body: JSON.stringify({
                targetEmail,
                currentPassword
              })
            });
          } catch {
            status.textContent = 'The authorization request may have completed, but its response was not received. Do not retry; ask the system operator to verify the authorization state.';
            return;
          }

          if (authorizationResponse.status === 201) {
            status.textContent = 'Authorization is active for 15 minutes for ' + targetEmail + '. No Admin account has been created. The target must separately sign in with its verified Google account to finish setup.';
            form.reset();
            submitButton.disabled = true;
            return;
          }

          if (authorizationResponse.status >= 500) {
            status.textContent = 'The authorization result could not be confirmed. Do not retry; ask the system operator to verify the authorization state.';
            return;
          }

          if (authorizationResponse.status === 403) {
            status.textContent = 'Authorization was rejected. Only the configured First Admin with the current password can authorize this setup.';
          } else if (authorizationResponse.status === 409) {
            status.textContent = 'Authorization was not created because a grant or target account may already exist. Verify the current state before trying again.';
          } else if (authorizationResponse.status === 429) {
            status.textContent = 'Too many authorization attempts. Wait before trying again.';
          } else {
            status.textContent = 'Authorization failed with HTTP ' + authorizationResponse.status + '. No success was confirmed.';
          }
          submitButton.disabled = false;
        } catch {
          if (authorizationRequestSent) {
            status.textContent = 'The authorization result could not be confirmed. Do not retry; ask the system operator to verify the authorization state.';
          } else {
            status.textContent = 'First Admin sign-in could not be completed. No provisioning authorization was sent.';
            submitButton.disabled = false;
          }
        } finally {
          currentPassword = '';
          loginPayload = null;
          bearerToken = '';
          passwordInput.value = '';
        }
      });
    })();
  </script>
</body>
</html>`;

  return res.status(200).type('html').send(page);
}

module.exports = {
  setSessionResponseHeaders,
  requireConfiguredBrowserOrigin,
  requireConfiguredFirstAdmin,
  requireFirstAdminProvisioningSession,
  createSession,
  logoutSession,
  renderLoginPage,
  renderPage,
};
