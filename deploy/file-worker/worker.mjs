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
        if (!await isOpen()) {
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
                : await env.FILES.get(key, range ? { range: request.headers } : {});
        } catch (error) {
            return new Response(null, { status: /\(10039\)$/.test(error.message) ? 416 : 502, headers: noStore });
        }
        if (!file) return new Response(null, { status: 404, headers: noStore });

        const headers = new Headers();
        file.writeHttpMetadata(headers);
        headers.set('Cache-Control', noStore['Cache-Control']);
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
