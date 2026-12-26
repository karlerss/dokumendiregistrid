import test from 'node:test';
import assert from 'node:assert/strict';
import worker from './worker.mjs';

const request = (options = {}) => new Request('https://adr-docs.karlerss.com/key/t%C3%B6%C3%B6.pdf?q=private', options);
const opened = () => new Response(null, { status: 204, headers: { 'X-Portal-Access': 'open' } });

test('closed, invalid, stale redirects and unreachable state never touch storage', async t => {
    for (const result of [451, 200, 204, 301, 500, null]) {
        t.mock.method(globalThis, 'fetch', async (url, options) => {
            assert.equal(url, 'https://dokumendiregistrid.karlerss.com/_file-access');
            assert.equal(options.cache, 'no-store');
            assert.equal(options.redirect, 'manual');
            if (!result) throw new Error('timeout');
            return new Response(null, { status: result });
        });
        for (const opts of [{}, {headers:{Range:'bytes=0-0'}}, {method:'HEAD'}, {method:'POST'}]) {
            const response = await worker.fetch(request(opts), {});
            assert.equal(response.status, 451);
            assert.match(response.headers.get('Cache-Control'), /no-store/);
            const body = await response.text();
            if (opts.method === 'HEAD') assert.equal(body, '');
            else assert.match(body, /href="https:\/\/dokumendiregistrid\.karlerss\.com\/"/);
            assert.doesNotMatch(body, /pdf|private|töö/);
        }
        t.mock.restoreAll();
    }
});

test('open serves only the public bucket, then closes immediately', async t => {
    let open = true;
    t.mock.method(globalThis, 'fetch', async () => open ? opened() : new Response(null, {status:451}));
    const file = {size: 5, httpEtag: '"a"', writeHttpMetadata(h) { h.set('Cache-Control', 'public'); }};
    const env = {FILES: {
        head: async () => file,
        get: async (key, options) => {
            assert.equal(key, 'key/töö.pdf');
            return options.range ? {...file, range:{offset:0,length:1}, body:'h'} : {...file, body:'hello'};
        },
    }};
    const full = await worker.fetch(request(), env);
    assert.equal(await full.text(), 'hello');
    assert.match(full.headers.get('Cache-Control'), /no-store/);
    const partial = await worker.fetch(request({headers:{Range:'bytes=0-0'}}), env);
    assert.equal(partial.status, 206);
    assert.equal(partial.headers.get('Content-Range'), 'bytes 0-0/5');
    assert.equal(await partial.text(), 'h');
    assert.equal((await worker.fetch(request({method:'HEAD'}), env)).status, 200);
    assert.equal((await worker.fetch(request({method:'PUT'}), env)).status, 405);
    open = false;
    assert.equal((await worker.fetch(request(), env)).status, 451);
});

const portal = 'https://dokumendiregistrid.karlerss.com';
const grant = 'a'.repeat(64);
const token = 'A'.repeat(200) + '==';
const cookie = '__Host-adr-files=' + token;
const exchange = (origin = portal, body = grant) => worker.fetch(new Request('https://adr-docs.karlerss.com/_session', {
    method: 'POST', headers: { Origin: origin, 'Content-Length': String(body.length) }, body,
}), {});

test('only an approved portal grant sets the host-only file cookie', async t => {
    let calls = 0;
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        calls++;
        assert.equal(url, portal + '/_file-session');
        assert.equal(options.method, 'POST');
        assert.deepEqual(options.headers, { Authorization: 'Bearer ' + grant });
        assert.equal(options.redirect, 'manual');
        assert.equal(options.cache, 'no-store');
        return new Response(null, { status: 204, headers: {
            'X-Portal-Access': 'admin', 'X-File-Session': token, 'X-File-Lifetime': '7200',
        } });
    });
    assert.equal((await exchange('https://other.karlerss.com')).status, 451);
    assert.equal((await exchange(portal, 'x'.repeat(64))).status, 451);
    assert.equal(calls, 0);
    const response = await exchange();
    assert.equal(response.status, 204);
    assert.equal(response.headers.get('Set-Cookie'), cookie + '; Max-Age=7200; Path=/; Secure; HttpOnly; SameSite=Lax');
    assert.equal(response.headers.get('Access-Control-Allow-Origin'), portal);
    assert.equal(response.headers.get('Access-Control-Allow-Credentials'), 'true');
    assert.equal(response.headers.has('X-File-Session'), false);
});

test('a live admin session permits reads only, and is verified again for every range and HEAD', async t => {
    let active = true;
    let checks = 0;
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        if (url === portal + '/_file-access') return new Response(null, {status:451});
        checks++;
        assert.equal(url, portal + '/_file-session');
        assert.equal(options.method, 'GET');
        assert.deepEqual(options.headers, { Authorization: 'Bearer ' + token });
        assert.equal(options.redirect, 'manual');
        assert.equal(options.cache, 'no-store');
        return active ? new Response(null, { status: 204, headers: { 'X-Portal-Access': 'admin' } })
            : new Response(null, { status: 451 });
    });
    const file = {size: 5, httpEtag: '"a"', writeHttpMetadata() {}};
    const env = { FILES: {
        head: async () => file,
        get: async (key, options) => {
            if (!options.range) return {...file, body: 'hello'};
            assert.deepEqual([...options.range], [['range', 'bytes=0-0']]);
            return {...file, range:{offset:0,length:1}, body:'h'};
        },
    } };
    const headers = { Cookie: 'unrelated=secret; ' + cookie, Authorization: 'Bearer untrusted' };
    const full = await worker.fetch(request({headers}), env);
    assert.equal(await full.text(), 'hello');
    assert.match(full.headers.get('Cache-Control'), /no-store/);
    assert.equal(full.headers.get('Cross-Origin-Resource-Policy'), 'same-site');
    assert.equal((await worker.fetch(request({headers, method:'HEAD'}), env)).status, 200);
    assert.equal((await worker.fetch(request({headers:{...headers, Range:'bytes=0-0'}}), env)).status, 206);
    assert.equal((await worker.fetch(request({headers, method:'PUT'}), env)).status, 451);
    active = false;
    assert.equal((await worker.fetch(request({headers}), env)).status, 451);
    assert.equal(checks, 4);
});

test('a forged cookie, unavailable verifier or ambiguous response does not unlock storage', async t => {
    for (const result of [opened(), new Response(null, {status: 204}), new Response(null, {status: 302}), null]) {
        t.mock.method(globalThis, 'fetch', async url => {
            if (url === portal + '/_file-access') return new Response(null, {status:451});
            if (!result) throw new Error('timeout');
            return result;
        });
        for (const value of [cookie, cookie + '; ' + cookie, '__Host-adr-files=invalid', 'laravel_session=' + token]) {
            assert.equal((await worker.fetch(request({headers:{Cookie:value}}), {})).status, 451);
        }
        const response = await exchange();
        assert.equal(response.status, 451);
        assert.equal(response.headers.has('Set-Cookie'), false);
        t.mock.restoreAll();
    }
});

test('reader verification uses the exact object path and file ID, excluding other input', async t => {
    const headers = { Cookie: cookie, 'X-File-Key': 'untrusted', 'X-File-Id': '999' };
    const seen = [];
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        if (url === portal + '/_file-access') return new Response(null, {status: 451});
        seen.push(options.headers);
        return ['42', '-9007199254740991'].includes(options.headers['X-File-Id'])
            ? new Response(null, {status: 204, headers: {'X-Portal-Access': 'reader'}})
            : new Response(null, {status: 451});
    });
    const file = id => new Request('https://adr-docs.karlerss.com/K/t%C3%B6%C3%B6.pdf?file_id=' + id + '&q=private', {headers});
    for (const id of ['42', '-9007199254740991']) {
        const result = await worker.fetch(file(id), {FILES: {get: async key => ({
            size: 5, body: key, httpEtag: '"a"', writeHttpMetadata() {},
        })}});
        assert.equal(await result.text(), 'K/töö.pdf');
        assert.deepEqual(seen.shift(), {Authorization: 'Bearer ' + token, 'X-File-Key': 'K/t%C3%B6%C3%B6.pdf', 'X-File-Id': id});
    }
    for (const id of ['', '-0', '-042', '--42', '-4.2', '-42e0', '%2B42', '-9007199254740992']) {
        assert.equal((await worker.fetch(file(id), {})).status, 451);
        assert.deepEqual(seen.shift(), {Authorization: 'Bearer ' + token});
    }
});
