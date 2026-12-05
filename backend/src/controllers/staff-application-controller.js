const crypto = require('node:crypto');
const staffApplicationService = require('../services/staff-application-service');

function setPublicPageHeaders(res, nonce) {
  res.set({
    'Cache-Control': 'no-store',
    'Content-Security-Policy': [
      "default-src 'none'",
      `script-src 'nonce-${nonce}'`,
      "connect-src 'self'",
      "style-src 'unsafe-inline'",
      "form-action 'self'",
      "base-uri 'none'",
      "frame-ancestors 'none'",
    ].join('; '),
    'Referrer-Policy': 'no-referrer',
    'X-Content-Type-Options': 'nosniff',
    'X-Frame-Options': 'DENY',
  });
}

function renderStaffApplicationForm(_req, res) {
  const nonce = crypto.randomBytes(18).toString('base64');
  setPublicPageHeaders(res, nonce);
  return res.type('html').send(`<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Apply to join LabadaHub Staff</title>
    <style>
      body{font-family:Arial,sans-serif;max-width:34rem;margin:10vh auto;padding:0 1.25rem;color:#202124}
      label{display:block;margin:1rem 0 .35rem}
      input{box-sizing:border-box;width:100%;padding:.7rem;font-size:1rem}
      button{margin-top:1.25rem;border:0;border-radius:4px;background:#188038;color:#fff;font-size:1rem;font-weight:bold;padding:.8rem 1.2rem}
      #application-status{min-height:1.5rem}
    </style>
  </head>
  <body>
    <main>
      <h1>Staff application</h1>
      <p>Submit your details for Staff application review. Applying does not create an account.</p>
      <form id="staff-application-form">
        <label for="full-name">Full name</label>
        <input id="full-name" name="full_name" autocomplete="name" maxlength="100" required>
        <label for="email">Email address</label>
        <input id="email" name="email" type="email" autocomplete="email" maxlength="100" required>
        <button type="submit">Submit Staff application</button>
      </form>
      <p id="application-status" role="status" aria-live="polite"></p>
    </main>
    <script nonce="${nonce}">
      const form = document.getElementById('staff-application-form');
      const status = document.getElementById('application-status');
      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        status.textContent = 'Submitting application...';
        const values = Object.fromEntries(new FormData(form));
        try {
          const response = await fetch('/api/v1/staff-applications', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(values)
          });
          const result = await response.json();
          status.textContent = result.message || 'The application could not be submitted.';
          if (response.ok) form.hidden = true;
        } catch {
          status.textContent = 'The application could not be submitted. Please try again later.';
        }
      });
    </script>
  </body>
</html>`);
}

async function submitStaffApplication(req, res, next) {
  try {
    const result = await staffApplicationService.submitStaffApplication({
      fullName: req.body.full_name,
      email: req.body.email,
    });
    if (result.outcome === 'notification_failed') {
      return res.status(503).json({
        message: 'Your application was recorded, but the authorized approver could not be notified. Please contact support.',
      });
    }
    return res.status(202).json({
      message: 'Your Staff application has been received for review.',
    });
  } catch (error) {
    return next(error);
  }
}

module.exports = {
  renderStaffApplicationForm,
  submitStaffApplication,
};
