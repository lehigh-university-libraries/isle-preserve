const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const Drupal = { behaviors: {} };
vm.runInNewContext(readFileSync(path.resolve(__dirname, '../../../../../themes/custom/lehigh/js/node.js'), 'utf8'), {
  Drupal, jQuery: {}, window: {},
});
const viewer = Drupal.behaviors.lehighNode;
test('legacy article coordinates retain their conversion', () => {
  const region = viewer.convertToCoordinates(4000, 6000, 'cdmzoom:25/160/800');
  assert.equal(region.box.left, 640);
  assert.equal(region.box.top, 3200);
  assert.equal(region.box.width, 1000);
  assert.equal(region.box.height, 1500);
});
test('invalid zooms and coordinates do not yield unsafe regions', () => {
  for (const value of ['0/1/2', '101/1/2', '25/-1/2', '25/1x/2', '25/1', 'NaN/1/2']) {
    assert.equal(viewer.parseCdmzoom(value), null);
  }
  const region = viewer.convertToCoordinates(4000, 6000, '25/99999/99999');
  assert.equal(region.box.width, 0);
  assert.equal(region.box.height, 0);
});
