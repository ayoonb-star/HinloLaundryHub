const router = require('express').Router();
const QRCode = require('qrcode');
const crypto = require('crypto');
const db = require('../config/db');
const { authenticate, authorize } = require('../middleware/auth');

const STATUSES = ['Booked','Received','Washing','Drying',
  'Ironing and Folding','Ready for Claim','Completed','Cancelled'];
const ACTIVE_ORDER_STATUSES = STATUSES.filter((status) => status !== 'Cancelled');
const MAX_NOTES_LENGTH = 255;

// Allowed next statuses for each current status
const TRANSITIONS = {
  'Booked': ['Received', 'Cancelled'],
  'Received': ['Washing', 'Cancelled'],
  'Washing': ['Drying'],
  'Drying': ['Ironing and Folding'],
  'Ironing and Folding': ['Ready for Claim'],
  'Ready for Claim': ['Completed'],
  'Completed': [],
  'Cancelled': []
};

function parsePositiveId(value) {
  if (typeof value !== 'number' && typeof value !== 'string') return null;
  const text = String(value);
  if (!/^[1-9]\d*$/.test(text)) return null;
  if (typeof value === 'number' && !Number.isSafeInteger(value)) return null;
  const numeric = Number(text);
  return Number.isSafeInteger(numeric) ? numeric : text;
}

function parsePriceCents(value) {
  const text = typeof value === 'number' && Number.isFinite(value)
    ? value.toFixed(2)
    : typeof value === 'string'
      ? value
      : '';
  const match = /^(0|[1-9]\d*)(?:\.(\d{1,2}))?$/.exec(text);
  if (!match) return null;
  const cents = BigInt(match[1]) * 100n + BigInt((match[2] || '').padEnd(2, '0') || '0');
  return cents > 0n ? cents : null;
}

function isDbTrue(value) {
  return value === true || value === 1 || value === '1';
}

router.post('/', authenticate, authorize('customer'), async (req, res) => {
  const body = req.body && typeof req.body === 'object' && !Array.isArray(req.body)
    ? req.body
    : {};
  const serviceId = parsePositiveId(body.service_id);
  const slotId = parsePositiveId(body.slot_id);
  const quantity = body.est_weight;

  if (serviceId === null)
    return res.status(400).json({ message: 'Valid service_id is required' });
  if (slotId === null)
    return res.status(400).json({ message: 'Valid slot_id is required' });
  if (typeof quantity !== 'number' || !Number.isFinite(quantity) ||
      quantity <= 0 || quantity > 9999.99)
    return res.status(400).json({ message: 'Quantity must be greater than 0 and at most 9999.99' });
  if (Math.abs(quantity * 100 - Math.round(quantity * 100)) > 1e-6)
    return res.status(400).json({ message: 'Quantity can have at most 2 decimal places' });

  let notes = null;
  if (body.notes !== undefined && body.notes !== null) {
    if (typeof body.notes !== 'string')
      return res.status(400).json({ message: 'notes must be text' });
    notes = body.notes.trim();
    if (notes.length > MAX_NOTES_LENGTH)
      return res.status(400).json({ message: `notes must be at most ${MAX_NOTES_LENGTH} characters` });
    if (!notes) notes = null;
  }

  let conn;
  let transactionStarted = false;
  try {
    conn = await db.getConnection();
    const [[service]] = await conn.query(
      `SELECT id, pricing_type, price
       FROM services
       WHERE id = ? AND is_active = TRUE AND is_addon = FALSE`,
      [serviceId]);
    if (!service)
      return res.status(404).json({ message: 'Service not found' });

    if (!['per_kilo', 'per_item'].includes(service.pricing_type)) {
      console.error('Booking service has an unsupported pricing_type');
      return res.status(500).json({ message: 'Service pricing configuration is invalid' });
    }
    if (service.pricing_type === 'per_item' && !Number.isInteger(quantity))
      return res.status(400).json({ message: 'Number of items must be a whole number' });

    const priceCents = parsePriceCents(service.price);
    if (priceCents === null) {
      console.error('Booking service has an invalid price');
      return res.status(500).json({ message: 'Service pricing configuration is invalid' });
    }
    const quantityHundredths = BigInt(Math.round(quantity * 100));
    const estimateCents = (priceCents * quantityHundredths + 50n) / 100n;
    if (estimateCents > BigInt(Number.MAX_SAFE_INTEGER)) {
      console.error('Booking total exceeds the supported monetary range');
      return res.status(400).json({ message: 'Calculated total is too large' });
    }
    const estimate = Number(estimateCents) / 100;

    await conn.beginTransaction();
    transactionStarted = true;

    const [[slot]] = await conn.query(
      `SELECT max_bookings, is_open,
              TIMESTAMP(slot_date, start_time) > NOW() AS is_future
       FROM time_slots
       WHERE id = ?
       FOR UPDATE`,
      [slotId]);
    if (!slot) {
      await conn.rollback();
      transactionStarted = false;
      return res.status(404).json({ message: 'Time slot not found' });
    }
    if (!isDbTrue(slot.is_open)) {
      await conn.rollback();
      transactionStarted = false;
      return res.status(409).json({ message: 'Time slot is closed' });
    }
    if (!isDbTrue(slot.is_future)) {
      await conn.rollback();
      transactionStarted = false;
      return res.status(400).json({ message: 'Time slot has already started' });
    }

    const [[{ booked }]] = await conn.query(
      `SELECT COUNT(*) AS booked FROM orders
       WHERE slot_id = ? AND status IN (${ACTIVE_ORDER_STATUSES.map(() => '?').join(', ')})`,
      [slotId, ...ACTIVE_ORDER_STATUSES]);
    if (Number(booked) >= Number(slot.max_bookings)) {
      await conn.rollback();
      transactionStarted = false;
      return res.status(409).json({ message: 'Time slot is full' });
    }

    let orderNo, orderId;
    for (let attempt = 0; attempt < 5; attempt++) {
      orderNo = 'LDR-' + crypto.randomBytes(4).toString('hex').toUpperCase();
      try {
        const [result] = await conn.query(
          `INSERT INTO orders
             (order_no, customer_id, service_id, slot_id, est_weight, total_price, status, notes)
           VALUES (?,?,?,?,?,?,?,?)`,
          [orderNo, req.user.id, serviceId, slotId, quantity, estimate, 'Booked', notes]);
        orderId = result.insertId;
        break;
      } catch (err) {
        if (err.code !== 'ER_DUP_ENTRY' || attempt === 4) throw err;
      }
    }

    await conn.query(
      'INSERT INTO order_status_history (order_id, status, updated_by) VALUES (?,?,?)',
      [orderId, 'Booked', req.user.id]);
    await conn.commit();
    transactionStarted = false;

    let qr = null;
    try {
      qr = await QRCode.toDataURL(orderNo);
    } catch (qrErr) {
      console.error('QR generation failed for', orderNo, qrErr);
    }

    res.status(201).json({
      order_no: orderNo,
      service_id: service.id,
      slot_id: slotId,
      pricing_type: service.pricing_type,
      quantity,
      total_price: estimate,
      status: 'Booked',
      notes,
      qr
    });
  } catch (err) {
    if (transactionStarted && conn) {
      try {
        await conn.rollback();
      } catch (rollbackErr) {
        console.error(`Booking rollback failed: ${rollbackErr.code || rollbackErr.name}`);
      }
    }
    console.error(err);
    res.status(500).json({ message: 'Booking failed' });
  } finally {
    if (conn) conn.release();
  }
});

router.patch('/:orderNo/status', authenticate, authorize('staff', 'admin'),
  async (req, res) => {
    const { status } = req.body;

    // 1. Input validation (before touching the database)
    if (!STATUSES.includes(status))
      return res.status(400).json({ message: 'Invalid status' });

    let remarks = null;
    if (req.body.remarks !== undefined && req.body.remarks !== null && req.body.remarks !== '') {
      if (typeof req.body.remarks !== 'string' || req.body.remarks.trim().length > 255)
        return res.status(400).json({ message: 'Remarks must be text of at most 255 characters' });
      remarks = req.body.remarks.trim();
    }

    let actualWeight = null;
    if (status === 'Received') {
      actualWeight = Number(req.body.actual_weight);
      if (!Number.isFinite(actualWeight) || actualWeight <= 0 || actualWeight > 9999.99)
        return res.status(400).json({
          message: 'actual_weight is required for Received and must be greater than 0 and at most 9999.99'
        });
      if (Math.abs(actualWeight * 100 - Math.round(actualWeight * 100)) > 1e-6)
        return res.status(400).json({ message: 'actual_weight can have at most 2 decimal places' });
    }

    const conn = await db.getConnection();
    try {
      await conn.beginTransaction();

      // 2. Lock the order so two staff cannot update it at the same time
      const [[order]] = await conn.query(
        `SELECT o.id, o.status, s.pricing_type, s.price
         FROM orders o JOIN services s ON s.id = o.service_id
         WHERE o.order_no = ? FOR UPDATE`,
        [req.params.orderNo]);
      if (!order) {
        await conn.rollback();
        return res.status(404).json({ message: 'Order not found' });
      }

      // 3. Check the transition is allowed
      const allowed = TRANSITIONS[order.status] || [];
      if (!allowed.includes(status)) {
        await conn.rollback();
        return res.status(409).json({
          message: `Cannot change status from ${order.status} to ${status}`,
          allowed_next: allowed
        });
      }

      // 4. Update the order (and finalize the price on intake)
      let totalPrice;
      if (status === 'Received') {
        if (order.pricing_type === 'per_item' && !Number.isInteger(actualWeight)) {
          await conn.rollback();
          return res.status(400).json({ message: 'Number of items must be a whole number' });
        }
        totalPrice = Math.round(Number(order.price) * actualWeight * 100) / 100;
        await conn.query(
          'UPDATE orders SET status = ?, actual_weight = ?, total_price = ? WHERE id = ?',
          [status, actualWeight, totalPrice, order.id]);
      } else {
        await conn.query('UPDATE orders SET status = ? WHERE id = ?', [status, order.id]);
      }

      // 5. Record the change in the history
      await conn.query(
        'INSERT INTO order_status_history (order_id, status, updated_by, remarks) VALUES (?,?,?,?)',
        [order.id, status, req.user.id, remarks]);

      await conn.commit();

      const response = { message: 'Status updated', order_no: req.params.orderNo, status };
      if (totalPrice !== undefined) response.total_price = totalPrice;
      res.json(response);
    } catch (err) {
      try { await conn.rollback(); } catch (_) {}
      console.error(err);
      res.status(500).json({ message: 'Status update failed' });
    } finally {
      conn.release();
    }
  });

router.get('/mine', authenticate, authorize('customer'), async (req, res) => {
  try {
    const [rows] = await db.query(
      `SELECT o.order_no, o.service_id, s.name AS service_name,
              s.pricing_type, s.price AS service_price,
              o.slot_id,
              DATE_FORMAT(t.slot_date, '%Y-%m-%d') AS slot_date,
              TIME_FORMAT(t.start_time, '%H:%i:%s') AS start_time,
              TIME_FORMAT(t.end_time, '%H:%i:%s') AS end_time,
              o.est_weight, o.actual_weight, o.total_price,
              o.status, o.notes,
              DATE_FORMAT(o.created_at, '%Y-%m-%dT%H:%i:%s') AS created_at
       FROM orders o
       JOIN services s ON s.id = o.service_id
       JOIN time_slots t ON t.id = o.slot_id
       WHERE o.customer_id = ?
       ORDER BY o.created_at DESC, o.id DESC`,
      [req.user.id]);
    res.json({ orders: rows });
  } catch (err) {
    console.error(err);
    res.status(500).json({ message: 'Could not load orders' });
  }
});

module.exports = router;