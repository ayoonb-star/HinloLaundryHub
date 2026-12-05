const { test } = require('node:test');
const assert = require('node:assert/strict');

if (!process.env.JWT_SECRET) {
  process.env.JWT_SECRET = 'isolated-test-only-dummy-secret';
}

const app = require('../src/app');

function mountedRouteCount(path, routePath, method) {
  return app.router.stack.filter((layer) =>
    layer.name === 'router' &&
    layer.match(path) &&
    layer.handle.stack.some((nestedLayer) =>
      nestedLayer.route &&
      nestedLayer.route.path === routePath &&
      nestedLayer.route.methods[method])).length;
}

test('mounts the service router exactly once under the API version prefix', () => {
  assert.equal(mountedRouteCount('/api/v1/services', '/', 'get'), 1);
  assert.equal(mountedRouteCount('/api/v1/services/slots', '/slots', 'get'), 1);
});

test('mounts the order router exactly once under the API version prefix', () => {
  assert.equal(mountedRouteCount('/api/v1/orders', '/', 'post'), 1);
  assert.equal(mountedRouteCount('/api/v1/orders/mine', '/mine', 'get'), 1);
});
