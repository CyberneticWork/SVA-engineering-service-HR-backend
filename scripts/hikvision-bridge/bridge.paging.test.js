const assert = require('node:assert/strict');
const { EventEmitter } = require('events');
const http = require('http');
const test = require('node:test');

process.env.DEVICE_IP = '127.0.0.1';
process.env.DEVICE_PORT = '80';
process.env.DEVICE_USER = 'admin';
process.env.DEVICE_PASSWORD = 'test-password';
process.env.CLOUD_PUNCHES_URL = 'http://127.0.0.1/api/hikvision/punches/test-token';
process.env.HIKVISION_DEVICE_BASE = 'http://127.0.0.1:80';

const positions = [];
const startTimes = [];
const searchIds = [];
let mode = 'more';

function pageBody(cond) {
  const position = Number(cond.searchResultPosition || 0);
  const major = Number(cond.major);
  const minor = Number(cond.minor);
  if (major !== 5 || minor !== 38) {
    return {
      status: 200,
      body: JSON.stringify({
        AcsEvent: { numOfMatches: 0, totalMatches: 0, responseStatusStrg: 'NO MATCH' },
      }),
    };
  }

  positions.push(position);
  startTimes.push(String(cond.startTime || ''));
  searchIds.push(String(cond.searchID || ''));

  if (mode === 'http-error' && position > 0) {
    return { status: 500, body: 'page failed' };
  }

  if (mode === 'capped') {
    return {
      status: 200,
      body: JSON.stringify({
        AcsEvent: {
          numOfMatches: 1,
          totalMatches: 0,
          responseStatusStrg: 'MORE',
          InfoList: [
            {
              serialNo: 100000 + position,
              time: '2026-03-01T08:00:00+05:30',
              employeeNoString: '1000',
              major: 5,
              minor: 38,
            },
          ],
        },
      }),
    };
  }

  const day = Math.floor(position / 30) + 1;
  if (day > 30) {
    return {
      status: 200,
      body: JSON.stringify({
        AcsEvent: {
          numOfMatches: 0,
          totalMatches: mode === 'total' ? 900 : 0,
          responseStatusStrg: 'OK',
          InfoList: [],
        },
      }),
    };
  }

  const date = `2026-03-${String(day).padStart(2, '0')}`;
  const rows = [];
  for (let i = 0; i < 30; i += 1) {
    rows.push({
      serialNo: day * 1000 + i,
      time: `${date}T08:${String(i).padStart(2, '0')}:00+05:30`,
      employeeNoString: String(1000 + (i % 10)),
      major: 5,
      minor: 38,
    });
  }

  let status = 'OK';
  if ((mode === 'more' || mode === 'http-error' || mode === 'zero-count') && day < 30) status = 'MORE';

  return {
    status: 200,
    body: JSON.stringify({
      AcsEvent: {
        numOfMatches: mode === 'zero-count' ? 0 : 30,
        totalMatches: mode === 'total' ? 900 : 0,
        responseStatusStrg: status,
        InfoList: rows,
      },
    }),
  };
}

http.request = function request(options, callback) {
  const req = new EventEmitter();
  const chunks = [];
  req.write = (chunk) => {
    chunks.push(Buffer.isBuffer(chunk) ? chunk : Buffer.from(String(chunk)));
    return true;
  };
  req.destroy = () => {};
  req.end = () => {
    const bodyText = Buffer.concat(chunks).toString('utf8');
    const headers = options.headers || {};
    const authed = Boolean(headers.Authorization || headers.authorization);
    let status = 401;
    let payload = '';
    let responseHeaders = {
      'www-authenticate': 'Digest realm="testrealm", nonce="abc123", qop="auth"',
    };
    if (authed) {
      const built = pageBody(JSON.parse(bodyText).AcsEventCond || {});
      status = built.status;
      payload = built.body;
      responseHeaders = { 'content-type': 'application/json' };
    }
    const res = new EventEmitter();
    res.statusCode = status;
    res.headers = responseHeaders;
    process.nextTick(() => {
      callback(res);
      if (payload) res.emit('data', Buffer.from(payload));
      res.emit('end');
    });
  };
  return req;
};

const { fetchDeviceEvents } = require('./bridge.js');

function assertMonth(events) {
  const days = new Set(events.map((ev) => String(ev.time).slice(0, 10)));
  for (let day = 1; day <= 30; day += 1) {
    const key = `2026-03-${String(day).padStart(2, '0')}`;
    assert.ok(days.has(key), `missing ${key}`);
  }
  assert.equal(events.length, 900);
  assert.ok(positions.includes(0));
  assert.ok(positions.includes(870));
  assert.equal(positions.length, 30);
  assert.ok(startTimes.length > 0);
  assert.ok(startTimes[0].startsWith('2026-03-01'), startTimes[0]);
}

test('AcsEvent paging', async (t) => {
  await t.test('fetches every day of a month when totalMatches is 0 and status is MORE', async () => {
    mode = 'more';
    positions.length = 0;
    startTimes.length = 0;
    searchIds.length = 0;
    const events = await fetchDeviceEvents(new Date(2026, 2, 1, 0, 0, 0), new Date(2026, 2, 30, 23, 59, 59));
    assertMonth(events);
    assert.equal(new Set(searchIds).size, 1);
  });

  await t.test('fetches every day of a month when totalMatches counts every page', async () => {
    mode = 'total';
    positions.length = 0;
    startTimes.length = 0;
    const events = await fetchDeviceEvents(new Date(2026, 2, 1, 0, 0, 0), new Date(2026, 2, 30, 23, 59, 59));
    assertMonth(events);
  });

  await t.test('a non-2xx later page fails instead of returning a partial month', async () => {
    mode = 'http-error';
    positions.length = 0;
    startTimes.length = 0;
    await assert.rejects(
      () => fetchDeviceEvents(new Date(2026, 2, 1, 0, 0, 0), new Date(2026, 2, 30, 23, 59, 59)),
      /HTTP 500/,
    );
    assert.ok(!positions.includes(870));
  });

  await t.test('zero numOfMatches advances by the rows returned', async () => {
    mode = 'zero-count';
    positions.length = 0;
    startTimes.length = 0;
    const events = await fetchDeviceEvents(new Date(2026, 2, 1, 0, 0, 0), new Date(2026, 2, 30, 23, 59, 59));
    assertMonth(events);
    const expected = [];
    for (let position = 0; position <= 870; position += 30) expected.push(position);
    assert.deepEqual(positions, expected);
  });

  await t.test('page limit fails when the device still has more', async () => {
    mode = 'capped';
    positions.length = 0;
    startTimes.length = 0;
    await assert.rejects(
      () => fetchDeviceEvents(new Date(2026, 2, 1, 0, 0, 0), new Date(2026, 2, 30, 23, 59, 59)),
      /page limit/i,
    );
    assert.equal(positions.length, 300);
    assert.equal(Math.max(...positions), 299);
    assert.ok(!positions.includes(300));
  });
});
