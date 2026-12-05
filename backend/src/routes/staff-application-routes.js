const express = require('express');
const { body, validationResult } = require('express-validator');
const { rateLimit } = require('express-rate-limit');
const staffApplicationController = require('../controllers/staff-application-controller');

const router = express.Router();
const applicationSubmissionLimiter = rateLimit({
  windowMs: 15 * 60 * 1000,
  limit: 10,
  standardHeaders: 'draft-8',
  legacyHeaders: false,
  message: { message: 'Too many requests. Please try again later.' },
});

function requireApplicationFields(req, res, next) {
  if (
    !req.body ||
    typeof req.body !== 'object' ||
    Array.isArray(req.body) ||
    Object.keys(req.body).some((key) => key !== 'full_name' && key !== 'email')
  ) {
    return res.status(400).json({ message: 'Submit only a full name and email address.' });
  }
  next();
}

function validateApplication(req, res, next) {
  const errors = validationResult(req);
  if (!errors.isEmpty()) {
    return res.status(400).json({ message: errors.array()[0].msg });
  }
  next();
}

router.get('/staff/apply', staffApplicationController.renderStaffApplicationForm);

router.post(
  '/api/v1/staff-applications',
  applicationSubmissionLimiter,
  requireApplicationFields,
  body('full_name')
    .isString().withMessage('A full name is required.')
    .bail()
    .trim()
    .notEmpty().withMessage('A full name is required.')
    .isLength({ max: 100 }).withMessage('Full name must be at most 100 characters.'),
  body('email')
    .isString().withMessage('A valid email address is required.')
    .bail()
    .trim()
    .customSanitizer((value) => value.toLowerCase())
    .isEmail().withMessage('A valid email address is required.')
    .isLength({ max: 100 }).withMessage('Email address must be at most 100 characters.'),
  validateApplication,
  staffApplicationController.submitStaffApplication,
);

module.exports = router;
