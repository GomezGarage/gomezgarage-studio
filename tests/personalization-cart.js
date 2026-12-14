'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const savedCart = new Map();
const window = {};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../assets/js/shop.js'), 'utf8'), {
  window,
  localStorage: { getItem: (key) => savedCart.get(key), setItem: (key, value) => savedCart.set(key, value) },
  document: { addEventListener() {}, dispatchEvent() {} },
  CustomEvent: class {},
});
const cart = window.GGSCart;
const dock = { id: 22, slug: 'studio-dock-personalized-desk-organizer', price_eur: 54, personalization_max_length: 10 };
assert.equal(cart.addItem(dock, 1, ' '), false);
assert.equal(cart.addItem(dock, 1, '12345678901'), false);
assert.equal(cart.getItemCount(), 0);

cart.addItem(dock, 1, ' Ștefan ');
cart.addItem(dock, 2, 'Maria');
cart.addItem(dock, 1, 'ștefan');
cart.addItem(dock, 1, 'Ștefan');
cart.updateQty(dock.id, 3, 'Maria');
cart.removeItem(dock.id, 'ștefan');
assert.deepEqual(JSON.parse(savedCart.get('ggs_cart')).map(i => [i.personalization_name, i.qty]),
                 [['Ștefan', 2], ['Maria', 3]]);
assert.equal(cart.getSubtotalEur(), 270);

const other = {id: 5, slug: 'media-dock-organizer', price_eur: 39};
cart.addItem(other, 1);
cart.addItem(other, 1);
assert.equal(cart.readCart()[2].qty, 2);
assert.equal(cart.readCart()[2].personalization_name, undefined);
assert.equal(cart.needsPersonalization({product_id: dock.id, slug: dock.slug, qty: 1}), true);
assert.equal(cart.needsPersonalization(cart.readCart()[0]), false);
console.log('PASS: required names, separate cart lines, quantity, totals and existing carts.');
