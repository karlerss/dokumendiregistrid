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
