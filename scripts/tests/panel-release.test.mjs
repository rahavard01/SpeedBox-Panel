import { test } from 'node:test'
import assert from 'node:assert/strict'
import { compareReleases } from '../../resources/js/composables/usePanelRelease.js'

test('a stale panel cannot replace a newer release', () => {
  for (const [older, newer] of [['3.1:8', '4.0:1'], ['4.0:9', '4.0:10'], ['4.9:12', '4.10'], ['4.0', '4.0:1'], ['4.0:2', '4.0.1']]) {
    assert.ok(compareReleases(older, newer) < 0)
    assert.ok(compareReleases(newer, older) > 0)
  }
})

test('equivalent release identifiers compare equally', () => {
  assert.equal(compareReleases('4', '4.0:0'), 0)
  assert.equal(compareReleases('4.0:1', '4.0.0:1'), 0)
})

test('missing or malformed browser data cannot suppress a valid release', () => {
  for (const invalid of [null, '', 'undefined', '4:x', '4..1', '9007199254740992:1']) {
    assert.ok(compareReleases('4.0:1', invalid) > 0)
    assert.ok(compareReleases(invalid, '4.0:1') < 0)
  }
})
