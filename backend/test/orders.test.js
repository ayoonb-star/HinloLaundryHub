const { test } = require('node:test');
const assert = require('node:assert/strict');

const db = require('../src/config/db');
const ordersRouter = require('../src/routes/orders');
const { authorize } = require('../src/middleware/auth');

function findHandler(router, method, path) {
  const layer = router.stack.find((item) =>
    item.route && item.route.path === path && item.route.methods[method]);
  assert.ok(layer, `missing ${method.toUpperCase()} ${path} route`);
  return layer.route.stack[layer.route.stack.length - 1].handle;
}

function createResponse() {
  return {
    statusCode: 200,
    body: undefined,
    status(code) {
      this.statusCode = code;
      return this;
    },
    json(body) {
      this.body = body;
      return this;
    },
  };
}

async function invoke(router, method, path, req) {
  const res = createResponse();
  await findHandler(router, method, path)(req, res);
  return res;
}

function mockConnection(t, queryHandler) {
  const calls = [];
  const connection = {
    beginTransaction: async () => { calls.push({ type: 'begin' }); },
    query: async (sql, params) => {
      calls.push({ type: 'query', sql, params });
      return queryHandler(sql, params);
    },
    commit: async () => { calls.push({ type: 'commit' }); },
    rollback: async () => { calls.push({ type: 'rollback' }); },
    release: () => { calls.push({ type: 'release' }); },
  };
  t.mock.method(db, 'getConnection', async () => connection);
  return { connection, calls };
}

function serviceResult(pricingType = 'per_kilo', price = '35.00') {
  return [[{ id: 7, pricing_type: pricingType, price }]];
}

function slotResult(overrides = {}) {
  return [[{
    max_bookings: 2,
    is_open: 1,
    is_future: 1,
    ...overrides,
  }]];
}

test('rejects invalid booking identifiers and quantity before database access', async (t) => {
  t.mock.method(db, 'getConnection', async () => {
    throw new Error('database must not be accessed for invalid input');
  });

  const cases = [
    { service_id: '1 OR 1=1', slot_id: 2, est_weight: 1 },
    { service_id: 1, slot_id: 0, est_weight: 1 },
    { service_id: 1, slot_id: 2, est_weight: '1' },
    { service_id: 1, slot_id: 2, est_weight: 0 },
    { service_id: 1, slot_id: 2, est_weight: 1.234 },
  ];

  for (const body of cases) {
    const res = await invoke(ordersRouter, 'post', '/', {
      body,
      user: { id: 12, role: 'customer' },
    });
    assert.equal(res.statusCode, 400);
  }
});

test('requires a customer role for customer-only routes', () => {
  const middleware = authorize('customer');
  const denied = createResponse();
  let deniedNextCalled = false;

  middleware({ user: { id: 12, role: 'staff' } }, denied, () => {
    deniedNextCalled = true;
  });

  assert.equal(denied.statusCode, 403);
  assert.equal(deniedNextCalled, false);

  const allowed = createResponse();
  let allowedNextCalled = false;
  middleware({ user: { id: 12, role: 'customer' } }, allowed, () => {
    allowedNextCalled = true;
  });
  assert.equal(allowedNextCalled, true);
});

test('rejects fractional quantities for per-item services without opening a transaction', async (t) => {
  const { calls } = mockConnection(t, () => serviceResult('per_item'));

  const res = await invoke(ordersRouter, 'post', '/', {
    body: { service_id: 7, slot_id: 9, est_weight: 1.5 },
    user: { id: 12, role: 'customer' },
  });

  assert.equal(res.statusCode, 400);
  assert.match(res.body.message, /whole number/);
  assert.equal(calls.some((call) => call.type === 'begin'), false);
  assert.equal(calls.some((call) => call.type === 'release'), true);
});

test('creates a customer booking using the database price and writes its initial history transactionally', async (t) => {
  const { calls } = mockConnection(t, (sql) => {
    if (sql.includes('FROM services')) return serviceResult();
    if (sql.includes('FROM time_slots')) return slotResult();
    if (sql.includes('COUNT(*) AS booked')) return [[{ booked: 0 }]];
    if (sql.includes('INSERT INTO orders')) return [{ insertId: 44 }];
    if (sql.includes('INSERT INTO order_status_history')) return [{}];
    throw new Error(`Unexpected query: ${sql}`);
  });

  const res = await invoke(ordersRouter, 'post', '/', {
    body: {
      service_id: 7,
      slot_id: 9,
      est_weight: 1.5,
      notes: '  Separate whites  ',
      price: 0.01,
      total_price: 0.01,
    },
    user: { id: 12, role: 'customer' },
  });

  assert.equal(res.statusCode, 201);
  assert.equal(res.body.service_id, 7);
  assert.equal(res.body.slot_id, 9);
  assert.equal(res.body.total_price, 52.5);
  assert.equal(res.body.status, 'Booked');
  assert.equal(res.body.notes, 'Separate whites');
  assert.equal(typeof res.body.order_no, 'string');

  const orderInsert = calls.find((call) =>
    call.type === 'query' && call.sql.includes('INSERT INTO orders'));
  assert.match(orderInsert.sql, /est_weight, total_price, status, notes/);
  assert.equal(orderInsert.params[1], 12);
  assert.equal(orderInsert.params[5], 52.5);
  assert.equal(orderInsert.params[6], 'Booked');
  assert.equal(orderInsert.params[7], 'Separate whites');

  const historyInsert = calls.find((call) =>
    call.type === 'query' && call.sql.includes('INSERT INTO order_status_history'));
  assert.deepEqual(historyInsert.params, [44, 'Booked', 12]);
  assert.ok(calls.findIndex((call) => call.type === 'begin') <
    calls.findIndex((call) => call.type === 'commit'));
  assert.equal(calls.filter((call) => call.type === 'commit').length, 1);
  assert.equal(calls.filter((call) => call.type === 'rollback').length, 0);
});

test('rejects a full slot while holding the slot lock and does not insert an order', async (t) => {
  const { calls } = mockConnection(t, (sql) => {
    if (sql.includes('FROM services')) return serviceResult();
    if (sql.includes('FROM time_slots')) return slotResult();
    if (sql.includes('COUNT(*) AS booked')) return [[{ booked: 2 }]];
    throw new Error(`Unexpected query: ${sql}`);
  });

  const res = await invoke(ordersRouter, 'post', '/', {
    body: { service_id: 7, slot_id: 9, est_weight: 1 },
    user: { id: 12, role: 'customer' },
  });

  assert.equal(res.statusCode, 409);
  assert.match(res.body.message, /full/);
  const slotLockIndex = calls.findIndex((call) =>
    call.type === 'query' && call.sql.includes('FROM time_slots'));
  const capacityIndex = calls.findIndex((call) =>
    call.type === 'query' && call.sql.includes('COUNT(*) AS booked'));
  assert.ok(calls.findIndex((call) => call.type === 'begin') < slotLockIndex);
  assert.ok(slotLockIndex < capacityIndex);
  assert.match(calls[slotLockIndex].sql, /FOR UPDATE/);
  assert.equal(calls.some((call) =>
    call.type === 'query' && call.sql.includes('INSERT INTO orders')), false);
  assert.equal(calls.filter((call) => call.type === 'rollback').length, 1);
});

test('rolls back the order insert if the initial history insert fails', async (t) => {
  t.mock.method(console, 'error', () => {});
  const { calls } = mockConnection(t, (sql) => {
    if (sql.includes('FROM services')) return serviceResult();
    if (sql.includes('FROM time_slots')) return slotResult();
    if (sql.includes('COUNT(*) AS booked')) return [[{ booked: 0 }]];
    if (sql.includes('INSERT INTO orders')) return [{ insertId: 44 }];
    if (sql.includes('INSERT INTO order_status_history')) {
      throw new Error('synthetic history insert failure');
    }
    throw new Error(`Unexpected query: ${sql}`);
  });

  const res = await invoke(ordersRouter, 'post', '/', {
    body: { service_id: 7, slot_id: 9, est_weight: 1 },
    user: { id: 12, role: 'customer' },
  });

  assert.equal(res.statusCode, 500);
  assert.equal(calls.filter((call) => call.type === 'commit').length, 0);
  assert.equal(calls.filter((call) => call.type === 'rollback').length, 1);
});

test('returns only the authenticated customer order history using an explicit response shape', async (t) => {
  let query;
  t.mock.method(db, 'query', async (sql, params) => {
    query = { sql, params };
    return [[{
      order_no: 'LDR-ABCD1234',
      service_id: 7,
      service_name: 'Wash, Dry & Fold',
      slot_id: 9,
      slot_date: '2026-12-06',
      start_time: '09:00:00',
      end_time: '11:00:00',
      status: 'Booked',
    }]];
  });

  const res = await invoke(ordersRouter, 'get', '/mine', {
    user: { id: 12, role: 'customer' },
  });

  assert.equal(res.statusCode, 200);
  assert.equal(query.params[0], 12);
  assert.match(query.sql, /WHERE o\.customer_id = \?/);
  assert.doesNotMatch(query.sql, /SELECT \*/);
  assert.deepEqual(res.body, {
    orders: [{
      order_no: 'LDR-ABCD1234',
      service_id: 7,
      service_name: 'Wash, Dry & Fold',
      slot_id: 9,
      slot_date: '2026-12-06',
      start_time: '09:00:00',
      end_time: '11:00:00',
      status: 'Booked',
    }],
  });
});
