const crypto = require('node:crypto');

const STAFF_INVITATION_TTL_DAYS = 7;

function generateStaffInvitationCode() {
  return `STAFF-${crypto.randomBytes(6).toString('hex').toUpperCase()}`;
}

function staffInvitationDigest(code) {
  if (typeof code !== 'string') {
    throw new TypeError('Staff invitation code must be a string.');
  }
  return crypto.createHash('sha256')
    .update(code.trim().toUpperCase(), 'utf8')
    .digest('hex');
}

module.exports = {
  STAFF_INVITATION_TTL_DAYS,
  generateStaffInvitationCode,
  staffInvitationDigest,
};
