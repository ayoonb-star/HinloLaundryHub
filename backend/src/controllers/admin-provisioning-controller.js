const adminProvisioningService = require('../services/admin-provisioning-service');

function safeErrorCode(error) {
  return typeof (error && error.code) === 'string' &&
    /^[A-Za-z0-9_-]{1,40}$/.test(error.code)
    ? error.code
    : 'UNKNOWN';
}

async function authorizeProvisioning(req, res, next) {
  try {
    const result = await adminProvisioningService.authorizeProvisioning({
      adminUserId: req.user.id,
      targetEmail: req.body.targetEmail.trim().toLowerCase(),
      currentPassword: req.body.currentPassword,
    });
    if (result.outcome === 'unauthorized') {
      return res.status(403).json({ message: 'Provisioning authorization could not be verified.' });
    }
    if (result.outcome === 'account_exists') {
      return res.status(409).json({ message: 'An account already exists for the authorized mailbox.' });
    }
    if (result.outcome === 'already_authorized') {
      return res.status(409).json({ message: 'A provisioning authorization is already active.' });
    }
    return res.status(201).json({
      message: 'One-time Admin provisioning was authorized.',
      expires_in_minutes: result.expiresInMinutes,
    });
  } catch (error) {
    if (error.code === 'ADMIN_PROVISIONING_INVALID_TARGET') {
      return res.status(400).json({ message: 'The provisioning target is invalid.' });
    }
    if (error.code === 'ADMIN_PROVISIONING_STATE_UNAVAILABLE') {
      return res.status(503).json({ message: 'Admin provisioning is not available.' });
    }
    if (error.code === 'ADMIN_PROVISIONING_AUTHORIZER_UNAVAILABLE') {
      return res.status(503).json({ message: 'Admin provisioning is not available.' });
    }
    console.error('Admin provisioning authorization failed.', {
      code: safeErrorCode(error),
    });
    return next(error);
  }
}

module.exports = {
  authorizeProvisioning,
};
