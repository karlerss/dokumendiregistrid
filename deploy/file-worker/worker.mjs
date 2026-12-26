const home = 'https://dokumendiregistrid.karlerss.com/';
const noStore = { 'Cache-Control': 'private, no-store', 'Referrer-Policy': 'no-referrer' };
const page = `<!doctype html><html lang="et"><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Fail ei ole kättesaadav · Dokumendiregistrid</title>
<style>body{margin:0;background:#f7f8f6;color:#172f39;font:1.125rem/1.65 system-ui,sans-serif}
main{max-width:35rem;margin:min(17vh,10rem) auto;padding:0 1.5rem}
header{border-top:3px solid #185a60;padding-top:1rem;font-size:.9rem;font-weight:600}
h1{font:600 clamp(2.3rem,7vw,3.5rem)/1.1 Georgia,serif;letter-spacing:-.03em;margin:3rem 0 1.5rem}
a{color:#0c5961;text-underline-offset:.2em}</style>
<main><header>Dokumendiregistrid · HTTP 451</header><h1>Fail ei ole kättesaadav</h1>
<p>Andmekaitse Inspektsiooni ettekirjutuse tõttu ei ole see fail avalikult kättesaadav.</p>
<a href="${home}">Loe lähemalt portaali avalehelt</a></main></html>`;

const cookieName = '__Host-adr-files';
const portalOrigin = new URL(home).origin;
const sessionPattern = /^[A-Za-z0-9+/]{100,1000}={0,2}$/;

async function verify(token, method, fileHeaders = {}) {
    try {
        const response = await fetch(home + '_file-session', {
            method, headers: { Authorization: 'Bearer ' + token, ...fileHeaders },
            redirect: 'manual', cache: 'no-store', signal: AbortSignal.timeout(4000),
        });
        if (response.status === 204 && ['admin', 'reader'].includes(response.headers.get('X-Portal-Access'))) {
            return response.headers;
        }
    } catch { /* Failed verification never grants access. */ }
    return null;
}

async function exchange(request) {
    const headers = { ...noStore, 'Access-Control-Allow-Origin': portalOrigin,
        'Access-Control-Allow-Credentials': 'true' };
    const denied = () => new Response(null, { status: 451, headers });
    if (request.headers.get('Origin') !== portalOrigin || request.headers.get('Content-Length') !== '64') {
        return denied();
    }
    const grant = await request.text();
    if (!/^[a-f0-9]{64}$/.test(grant)) return denied();
    const result = await verify(grant, 'POST');
    const token = result?.get('X-File-Session') ?? '';
    const lifetime = result?.get('X-File-Lifetime') ?? '';
    if (!sessionPattern.test(token) || !/^[1-9][0-9]{0,7}$/.test(lifetime)) return denied();
    return new Response(null, { status: 204, headers: {
        ...headers,
        'Set-Cookie': `${cookieName}=${token}; Max-Age=${lifetime}; Path=/; Secure; HttpOnly; SameSite=Lax`,
    } });
}

async function canRead(request) {
    const cookies = (request.headers.get('Cookie') || '').split(';').map(c => c.trim())
        .filter(c => c.startsWith(cookieName + '='));
    if (cookies.length !== 1) return false;
    const token = cookies[0].slice(cookieName.length + 1);
    if (!sessionPattern.test(token)) return false;
    const url = new URL(request.url);
    const id = url.searchParams.get('file_id');
    // Bind verification to the exact R2 key. Never forward arbitrary query
    // parameters or client-supplied headers to the portal.
    // Approved replacements keep their negative, JavaScript-safe file IDs.
    const validId = /^-?[1-9][0-9]{0,18}$/.test(id) && (!id.startsWith('-') || Number.isSafeInteger(Number(id)));
    const headers = validId ? {
        'X-File-Id': id, 'X-File-Key': url.pathname.slice(1),
    } : {};
    return !!await verify(token, 'GET', headers);
}

async function isOpen() {
    try {
        // Never forward visitor headers, keys or query strings to the portal.
        const state = await fetch(home + '_file-access', {
            redirect: 'manual', cache: 'no-store', signal: AbortSignal.timeout(4000),
        });
        return state.status === 204 && state.headers.get('X-Portal-Access') === 'open';
    } catch {
        return false;
    }
}

export default {
    async fetch(request, env) {
        const head = request.method === 'HEAD';
        if (request.method === 'POST' && new URL(request.url).pathname === '/_session') {
            return exchange(request);
        }
        const authorized = (head || request.method === 'GET') && await canRead(request);
        if (!authorized && !await isOpen()) {
            return new Response(head ? null : page, { status: 451, headers: {
                ...noStore, 'Content-Type': 'text/html; charset=utf-8', 'X-Robots-Tag': 'noindex',
                'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'",
            } });
        }

        if (!head && request.method !== 'GET') {
            return new Response(null, { status: 405, headers: { ...noStore, Allow: 'GET, HEAD' } });
        }
        let key;
        try {
            key = decodeURIComponent(new URL(request.url).pathname.slice(1));
        } catch {
            return new Response(null, { status: 400, headers: noStore });
        }
        if (!key) return new Response(null, { status: 404, headers: noStore });

        const range = !head && /^bytes=(?:\d+-\d*|-\d+)$/.test(request.headers.get('Range') || '');
        let file;
        try {
            file = head ? await env.FILES.head(key)
                : await env.FILES.get(key, range ? { range: new Headers({ Range: request.headers.get('Range') }) } : {});
        } catch (error) {
            return new Response(null, { status: /\(10039\)$/.test(error.message) ? 416 : 502, headers: noStore });
        }
        if (!file) return new Response(null, { status: 404, headers: noStore });

        const headers = new Headers();
        file.writeHttpMetadata(headers);
        headers.set('Cache-Control', noStore['Cache-Control']);
        if (authorized) {
            headers.set('Referrer-Policy', 'no-referrer');
            headers.set('X-Robots-Tag', 'noindex');
            headers.set('Cross-Origin-Resource-Policy', 'same-site');
        }
        headers.set('ETag', file.httpEtag);
        headers.set('Accept-Ranges', 'bytes');
        headers.set('X-Content-Type-Options', 'nosniff');
        headers.set('Content-Security-Policy', "sandbox; default-src 'none'");
        const partial = range && file.range;
        if (partial) {
            const length = partial.length ?? Math.min(partial.suffix, file.size);
            const start = partial.offset ?? file.size - length;
            headers.set('Content-Range', `bytes ${start}-${start + length - 1}/${file.size}`);
            headers.set('Content-Length', String(length));
        } else {
            headers.set('Content-Length', String(file.size));
        }
        return new Response(head ? null : file.body, { status: partial ? 206 : 200, headers });
    },
};
