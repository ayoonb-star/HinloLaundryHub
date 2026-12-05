const { OAuth2Client } = require('google-auth-library');
const {
  adminApplicationApprovalConfigured,
  approvalDashboardConfigured,
  approvalDashboardOAuthRedirectUri,
  googleOAuthClientId,
  googleOAuthClientSecret,
  googleOAuthRedirectUri,
} = require('../config/env');

const clients = new Map();

function isConfigured(redirectUri = googleOAuthRedirectUri) {
  if (redirectUri === googleOAuthRedirectUri) {
    return adminApplicationApprovalConfigured;
  }
  return redirectUri === approvalDashboardOAuthRedirectUri &&
    approvalDashboardConfigured;
}

function getClient(redirectUri = googleOAuthRedirectUri) {
  if (!isConfigured(redirectUri)) {
    throw new Error('Admin application Google OAuth is not configured.');
  }
  if (
    redirectUri !== googleOAuthRedirectUri &&
    redirectUri !== approvalDashboardOAuthRedirectUri
  ) {
    throw new Error('Google OAuth redirect URI is not configured.');
  }
  if (!clients.has(redirectUri)) {
    clients.set(redirectUri, new OAuth2Client(
      googleOAuthClientId,
      googleOAuthClientSecret,
      redirectUri,
    ));
  }
  return clients.get(redirectUri);
}

function createAuthorizationUrl({
  state,
  nonce,
  codeChallenge,
  redirectUri = googleOAuthRedirectUri,
}) {
  return getClient(redirectUri).generateAuthUrl({
    access_type: 'online',
    prompt: 'select_account',
    response_type: 'code',
    scope: ['openid', 'email'],
    state,
    nonce,
    code_challenge: codeChallenge,
    code_challenge_method: 'S256',
  });
}

async function exchangeAuthorizationCode(
  code,
  codeVerifier,
  redirectUri = googleOAuthRedirectUri,
) {
  const { tokens } = await getClient(redirectUri).getToken({
    code,
    codeVerifier,
    redirect_uri: redirectUri,
  });
  if (!tokens.id_token) {
    const error = new Error('Google did not return an ID token.');
    error.code = 'GOOGLE_ID_TOKEN_MISSING';
    throw error;
  }
  return tokens.id_token;
}

async function verifyIdentity(idToken, redirectUri = googleOAuthRedirectUri) {
  const ticket = await getClient(redirectUri).verifyIdToken({
    idToken,
    audience: googleOAuthClientId,
  });
  const payload = ticket.getPayload();
  return {
    email: typeof payload.email === 'string' ? payload.email.trim().toLowerCase() : '',
    emailVerified: payload.email_verified === true,
    nonce: typeof payload.nonce === 'string' ? payload.nonce : '',
  };
}

module.exports = {
  isConfigured,
  createAuthorizationUrl,
  exchangeAuthorizationCode,
  verifyIdentity,
};
