// Aus templates/_entdecken_poster.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const posterDaten = document.currentScript.dataset;

(function () {
    const stand   = {};
    const angaben = {};
    const ersatz = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" '
        + 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/>'
        + '<path d="M8 3v18M16 3v18M4 8h4M4 12h4M4 16h4M16 8h4M16 12h4M16 16h4"/></svg>';

    // Was ein Element zeigen soll: die Bildadresse, «keins» (false) oder noch
    // nichts (undefined: es wird geladen).
    function wert(el) {
        if (el.dataset.werk in stand) { return stand[el.dataset.werk]; }
        if (el.dataset.bild) { return el.dataset.bild; }

        return el.dataset.stand === 'keins' ? false : undefined;
    }

    function anwenden(el) {
        const w       = wert(el);
        const merkmal = typeof w === 'string' ? w : String(w);

        if (el.dataset.gezeigt === merkmal) { return; }

        el.dataset.gezeigt = merkmal;
        el.classList.toggle('werkbild--laedt', w === undefined);
        el.classList.toggle('werkbild--keins', w === false);
        el.textContent = '';

        if (typeof w === 'string') {
            const bild = document.createElement('img');
            bild.alt      = '';
            bild.loading  = 'lazy';
            bild.decoding = 'async';
            // Liefert der Bildserver nichts, gilt das fuer das ganze Werk.
            bild.onerror  = () => { stand[el.dataset.werk] = false; window.entdWerkbilder(); };
            bild.src      = w;
            el.appendChild(bild);
        } else if (w === false) {
            el.innerHTML = ersatz;
        }
    }

    // Titel und Jahr setzen, wo die Seite sie zeigt. Nur Text, nie Markup:
    // was TMDB nennt, ist Fremdtext wie der Releasename.
    function benennen(el, art) {
        const a    = angaben[art === 'titel' ? el.dataset.werkTitel : el.dataset.werkJahr];
        const text = a ? String((art === 'titel' ? a.titel : a.jahr) ?? '') : '';

        if (text !== '' && el.textContent !== text) { el.textContent = text; }
    }

    // Auch fuer die Trefferliste am Schreibtisch, die sich bei jedem Filter
    // neu zeichnet: die neuen Bloecke bekommen sofort, was schon bekannt ist.
    window.entdWerkbilder = function (wurzel) {
        const ort = wurzel || document;

        ort.querySelectorAll('.werkbild[data-werk]').forEach(anwenden);
        ort.querySelectorAll('[data-werk-titel]').forEach(el => benennen(el, 'titel'));
        ort.querySelectorAll('[data-werk-jahr]').forEach(el => benennen(el, 'jahr'));
    };

    let offen = {};

    try {
        offen = JSON.parse(document.getElementById('entd-poster').textContent) || {};
    } catch (fehler) {
        offen = {};
    }

    async function laden() {
        const werke   = Object.keys(offen);
        const merkmal = document.querySelector('meta[name=csrf-token]');

        for (let i = 0; i < werke.length; i += 6) {
            const teil = werke.slice(i, i + 6);
            let poster = {};

            try {
                const antwort = await fetch(posterDaten.urlEntdeckenPoster, {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': merkmal ? merkmal.content : '', 'Content-Type': 'application/json' },
                    body: JSON.stringify({ werke: teil.map(w => Object.assign({ schluessel: w }, offen[w])) }),
                });

                const daten = antwort.ok ? await antwort.json() : {};

                poster = daten.poster || {};
                Object.assign(angaben, daten.angaben || {});
            } catch (fehler) {
                poster = {};
            }

            teil.forEach(w => { stand[w] = typeof poster[w] === 'string' ? poster[w] : false; });
            window.entdWerkbilder();
        }
    }

    window.entdWerkbilder();
    laden();
})();
