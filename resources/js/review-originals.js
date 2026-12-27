import workerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?worker&url';

async function preview(panel) {
    const link = panel.querySelector('[data-open-original]');
    const status = panel.querySelector('[role=status]');
    const fail = () => {
        status.textContent = 'Eelvaade pole saadaval. Proovi faili avada uuel vahelehel või laadi see alla.';
        status.hidden = false;
    };

    try {
        const response = await fetch(link.href, { cache: 'no-store', mode: 'same-origin', redirect: 'error' });
        if (!response.ok) return fail();
        const type = response.headers.get('Content-Type')?.split(';')[0];
        if (type === 'text/plain') {
            const text = panel.querySelector('pre');
            text.textContent = await response.text();
            text.hidden = false;
            status.hidden = true;
            return;
        }
        if (type !== 'application/pdf') return fail();

        const pdfjs = await import('pdfjs-dist');
        pdfjs.GlobalWorkerOptions.workerSrc = workerUrl;
        const pdf = await pdfjs.getDocument({ data: await response.arrayBuffer(), isEvalSupported: false }).promise;
        const canvas = panel.querySelector('canvas');
        const pages = panel.querySelector('[data-pages]');
        const prev = pages.querySelector('[data-prev]');
        const next = pages.querySelector('[data-next]');
        let current = 1;

        async function render(number) {
            prev.disabled = next.disabled = true;
            const page = await pdf.getPage(number);
            const base = page.getViewport({ scale: 1 });
            const viewport = page.getViewport({ scale: Math.min(1500 / base.width, 2200 / base.height) });
            canvas.width = viewport.width;
            canvas.height = viewport.height;
            await page.render({ canvasContext: canvas.getContext('2d'), viewport }).promise;
            page.cleanup();
            current = number;
            pages.querySelector('span').textContent = number + ' / ' + pdf.numPages;
            prev.disabled = number === 1;
            next.disabled = number === pdf.numPages;
        }

        await render(1);
        prev.addEventListener('click', () => render(current - 1).catch(fail));
        next.addEventListener('click', () => render(current + 1).catch(fail));
        pages.hidden = pdf.numPages === 1;
        canvas.hidden = false;
        status.hidden = true;
    } catch {
        fail();
    }
}

for (const panel of document.querySelectorAll('#originaalid [data-original]')) {
    const details = panel.querySelector('details');
    if (!details) continue;
    if (details.open) preview(panel);
    else details.addEventListener('toggle', () => preview(panel), { once: true });
}
