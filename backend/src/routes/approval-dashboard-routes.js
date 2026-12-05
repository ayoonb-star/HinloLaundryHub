const express = require('express');
const { rateLimit } = require('express-rate-limit');
const approvalDashboardController = require('../controllers/approval-dashboard-controller');
const firstAdminProvisioningPageController = require('../controllers/first-admin-provisioning-page-controller');
const { authenticate, authorize } = require('../middleware/auth');

const router = express.Router();
const oauthStartLimiter = rateLimit({
  windowMs: 15 * 60 * 1000,
  limit: 10,
  standardHeaders: 'draft-8',
  legacyHeaders: false,
  message: { message: 'Too many sign-in attempts. Please try again later.' },
});
const decisionLimiter = rateLimit({
  windowMs: 15 * 60 * 1000,
  limit: 30,
  standardHeaders: 'draft-8',
  legacyHeaders: false,
  message: { message: 'Too many dashboard actions. Please try again later.' },
});
const provisioningLimiter = rateLimit({
  windowMs: 15 * 60 * 1000,
  limit: 5,
  standardHeaders: 'draft-8',
  legacyHeaders: false,
  message: { message: 'Too many provisioning attempts. Please try again later.' },
});

router.get('/approval', approvalDashboardController.renderDashboard);
router.get('/approval/provision-admin', approvalDashboardController.renderAdminProvisioningPage);
router.get('/first-admin/provisioning/login', firstAdminProvisioningPageController.renderLoginPage);
router.post(
  '/first-admin/provisioning/session',
  firstAdminProvisioningPageController.setSessionResponseHeaders,
  firstAdminProvisioningPageController.requireConfiguredBrowserOrigin,
  authenticate,
  authorize('admin'),
  firstAdminProvisioningPageController.requireConfiguredFirstAdmin,
  firstAdminProvisioningPageController.createSession,
);
router.post(
  '/first-admin/provisioning/logout',
  firstAdminProvisioningPageController.setSessionResponseHeaders,
  firstAdminProvisioningPageController.requireConfiguredBrowserOrigin,
  firstAdminProvisioningPageController.logoutSession,
);
router.get(
  '/first-admin/provisioning',
  firstAdminProvisioningPageController.requireFirstAdminProvisioningSession,
  firstAdminProvisioningPageController.renderPage,
);
router.post(
  '/approval/provision-admin',
  provisioningLimiter,
  approvalDashboardController.completeAdminProvisioning,
);
router.post('/approval/oauth/start', oauthStartLimiter, approvalDashboardController.startOAuth);
router.get('/approval/oauth/callback', approvalDashboardController.handleOAuthCallback);
router.post('/approval/logout', decisionLimiter, approvalDashboardController.logout);
router.post(
  '/approval/staff-applications/:applicationId/decision',
  decisionLimiter,
  (req, _res, next) => {
    req.params.role = 'staff';
    next();
  },
  approvalDashboardController.submitDecision,
);
router.post(
  '/approval/admin-applications/:applicationId/decision',
  decisionLimiter,
  (req, _res, next) => {
    req.params.role = 'admin';
    next();
  },
  approvalDashboardController.submitDecision,
);

module.exports = router;
