import assert from 'node:assert/strict'
import test from 'node:test'
import { tariffUnitPrice, purchaseTotal } from '../../resources/js/utils/purchase-amount.js'
import { readPrice } from '../../resources/js/utils/price-input.js'

const groups = [
  { id: 7, group_type: 'time', traffic: { price_per_gb: 5000 }, plans: [
    { key: '1m', final_price: 170000 }, { key: '3m', final_price: 450000 }, { key: 'test', final_price: 0 },
  ] },
  { id: 9, group_type: 'time', traffic: { price_per_gb: 8000 }, plans: [{ key: '1m', final_price: 210000 }] },
  { id: 33, group_type: 'volume', traffic: { price_per_gb: 4000 } },
]
const quote = (groupId, planKey, quantity = 1) =>
  purchaseTotal(tariffUnitPrice(groups, { groupId, planKey }), quantity)

test('selects the exact group, handles first-use accounts and preserves free trials', () => {
  assert.equal(quote(7, 'test'), 0)
  assert.equal(quote('7', '1m_noexp', 4), 680000)
  assert.equal(quote(9, '1m'), 210000)
  assert.equal(quote(7, '3m', 4), 1800000)
})

test('keeps extra traffic, volume and store quantities separate', () => {
  assert.equal(quote(7, 'gig', 20), 100000)
  assert.equal(quote(9, 'gig', 20), 160000)
  assert.equal(quote(33, 'volume_gig', 20 * 4), 320000)
  assert.equal(purchaseTotal('350000', 2), 700000)
})

test('missing tariffs, mixed traffic types and invalid numbers never produce a misleading amount', () => {
  assert.equal(quote(0, '1m'), null)
  assert.equal(quote(7, '12m'), null)
  assert.equal(quote(33, 'gig'), null)
  assert.equal(quote(7, 'volume_gig'), null)
  for (const price of [undefined, '', null, ' ', -1, NaN, Infinity, Number.MAX_SAFE_INTEGER]) {
    assert.equal(purchaseTotal(price, 2), null)
  }
  for (const count of [0, -1, 2.5, NaN]) assert.equal(quote(7, '3m', count), null)
})

test('money fields normalize Persian, Arabic and Latin digits and distinguish empty values from zero', () => {
  for (const value of ['۱٬۲۵۰٬۰۰۰', '١٢٥٠٠٠٠', '1,250,000']) {
    const target = { value }
    assert.equal(readPrice({ target }), 1250000)
    assert.equal(target.value, '1,250,000')
  }
  assert.equal(readPrice({ target: { value: '۰' } }), 0)
  assert.equal(readPrice({ target: { value: '' } }), null)
  assert.equal(readPrice({ target: { value: '' } }, ''), '')
})
