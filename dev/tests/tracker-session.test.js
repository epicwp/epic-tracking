'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { parseUtm, decideSession, serializeState, parseState } = require('../../assets/js/tracker.js');

const now = 1_700_000_000_000;
const newId = () => 'new-id';
const EMPTY = { utm_source: '', utm_medium: '', utm_campaign: '', utm_term: '', utm_content: '' };
const YT_X = { utm_source: 'youtube', utm_medium: 'video', utm_campaign: 'c', utm_term: '', utm_content: 'video-x' };
const YT_Y = Object.assign({}, YT_X, { utm_content: 'video-y' });

test('no state -> new session', () => { const s = decideSession(null, EMPTY, now, newId); assert.equal(s.isNew, true); assert.equal(s.id, 'new-id'); });
test('29 min idle -> same session', () => { const s = decideSession({id:'a', t: now - 29*60e3, u: EMPTY}, EMPTY, now, newId); assert.equal(s.isNew, false); assert.equal(s.id, 'a'); assert.equal(s.t, now); });
test('exactly 30 min -> same session', () => { assert.equal(decideSession({id:'a', t: now - 30*60e3, u: EMPTY}, EMPTY, now, newId).isNew, false); });
test('31 min idle -> new session', () => { assert.equal(decideSession({id:'a', t: now - 31*60e3, u: EMPTY}, EMPTY, now, newId).isNew, true); });
test('reload same UTM link -> same session', () => { assert.equal(decideSession({id:'a', t: now - 60e3, u: YT_X}, YT_X, now, newId).isNew, false); });
test('later page without UTM keeps session UTMs', () => { const s = decideSession({id:'a', t: now - 60e3, u: YT_X}, EMPTY, now, newId); assert.equal(s.isNew, false); assert.deepEqual(s.u, YT_X); });
test('different UTM within 30 min -> new session', () => { const s = decideSession({id:'a', t: now - 60e3, u: YT_X}, YT_Y, now, newId); assert.equal(s.isNew, true); assert.deepEqual(s.u, YT_Y); });
test('UTM arriving on non-UTM session -> new session', () => { assert.equal(decideSession({id:'a', t: now - 60e3, u: EMPTY}, YT_X, now, newId).isNew, true); });
test('parseUtm decodes and trims', () => { assert.equal(parseUtm('?utm_source=youtube&utm_content=Video%20X+').utm_content, 'Video X'); assert.equal(parseUtm('?foo=1').utm_source, ''); });
test('state round-trips', () => { const st = {id:'a', t: now, u: YT_X}; assert.deepEqual(parseState(serializeState(st)), st); });
test('corrupt cookie -> null', () => { assert.equal(parseState('%7Bnot-json'), null); assert.equal(parseState(encodeURIComponent('{"t":1}')), null); });

test('parseUtm returns empty UTMs when URLSearchParams throws/missing', () => {
    const orig = global.URLSearchParams;
    global.URLSearchParams = undefined;
    try {
        assert.deepEqual(parseUtm('?utm_source=x'), EMPTY);
    } finally {
        global.URLSearchParams = orig;
    }
});

test('click with empty UTM never splits and respects expiry', () => {
    assert.equal(decideSession({id:'a', t: now - 60e3, u: YT_X}, parseUtm(''), now, newId).isNew, false);
    assert.equal(decideSession({id:'a', t: now - 31*60e3, u: YT_X}, parseUtm(''), now, newId).isNew, true);
});

test('parseUtm truncates values to 255 chars', () => { assert.equal(parseUtm('?utm_content=' + 'x'.repeat(400)).utm_content.length, 255); });
