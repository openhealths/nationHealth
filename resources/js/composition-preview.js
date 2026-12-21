import compositionPrint from '../css/composition-print.css?inline';

export function compositionPreview() {
    return {
        load(frame) {
            const doc = frame.contentDocument;
            if (!doc) return;

            const style = doc.createElement('style');
            style.textContent = doc.querySelector('.container > .table-about tr:has(h1):has(.bar)')
                ? compositionPrint
                : '@media print { html { margin-inline: auto; } }';
            doc.head.append(style);
            this.fit(frame);
        },

        fit(frame) {
            const page = frame?.contentDocument?.documentElement;
            const container = frame?.parentElement;
            const available = container?.clientWidth;
            if (!available || !page?.offsetWidth || !page.offsetHeight) return;

            // Scale the frame, not the eHealth document that the browser prints.
            const width = Math.ceil(page.getBoundingClientRect().width);
            frame.style.width = `${width}px`;
            const height = Math.ceil(page.getBoundingClientRect().height);
            const scale = available / width;
            frame.style.height = `${height}px`;
            frame.style.transform = `scale(${scale})`;
            container.style.height = `${Math.ceil(height * scale)}px`;
        },
    };
}
