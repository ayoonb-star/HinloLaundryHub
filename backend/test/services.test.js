const { test } = require('node:test');
const assert = require('node:assert/strict');

const db = require('../src/config/db');
const servicesRouter = require('../src/routes/services');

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

async function invoke(method, path, req) {
  const res = createResponse();
  await findHandler(servicesRouter, method, path)(req, res);
  return res;
}

test('service listing returns only active non-add-on services', async (t) => {
  let query;
  t.mock.method(db, 'query', async (sql, params) => {
    query = { sql, params };
    return [[{
      id: 7,
      name: 'Wash, Dry & Fold',
      pricing_type: 'per_kilo',
      price: '35.00',
      description: 'Everyday laundry',
      is_addon: 0,
      is_active: 1,
    }]];
  });

  const res = await invoke('get', '/', { user: { role: 'customer' } });

  assert.equal(res.statusCode, 200);
  assert.match(query.sql, /is_active = TRUE AND is_addon = FALSE/);
  assert.deepEqual(query.params, undefined);
  assert.deepEqual(res.body, [{
    id: 7,
    name: 'Wash, Dry & Fold',
    pricing_type: 'per_kilo',
    price: '35.00',
    description: 'Everyday laundry',
    is_addon: false,
    is_active: true,
  }]);
});

test('slot listing filters future open capacity and serializes date/time consistently', async (t) => {
  let query;
  t.mock.method(db, 'query', async (sql, params) => {
    query = { sql, params };
    return [[{
      id: 9,
      slot_date: '2026-12-06',
      start_time: '09:00:00',
      end_time: '11:00:00',
      max_bookings: '3',
      is_open: 1,
      remaining: '2',
    }]];
  });

  const res = await invoke('get', '/slots', { user: { role: 'customer' } });

  assert.equal(res.statusCode, 200);
  assert.match(query.sql, /t\.is_open = TRUE/);
  assert.match(query.sql, /TIMESTAMP\(t\.slot_date, t\.start_time\) > NOW\(\)/);
  assert.match(query.sql, /HAVING COUNT\(o\.id\) < t\.max_bookings/);
  assert.match(query.sql, /DATE_FORMAT\(t\.slot_date, '%Y-%m-%d'\)/);
  assert.match(query.sql, /TIME_FORMAT\(t\.start_time, '%H:%i:%s'\)/);
  assert.deepEqual(query.params, [
    'Booked',
    'Received',
    'Washing',
    'Drying',
    'Ironing and Folding',
    'Ready for Claim',
    'Completed',
  ]);
  assert.deepEqual(res.body, [{
    id: 9,
    slot_date: '2026-12-06',
    start_time: '09:00:00',
    end_time: '11:00:00',
    max_bookings: 3,
    is_open: true,
    remaining: 2,
  }]);
});
