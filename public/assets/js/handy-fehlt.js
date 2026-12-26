// Aus templates/handy/wanted.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const fehltDaten = document.currentScript.dataset;

/*
 * «Behalten» heisst: diese Fassung ist gut genug. Die Datei bleibt, der
 * Eintrag bleibt, nur die Suche nach etwas Besserem hoert auf. Geloescht wird
 * hier nichts — dieselbe Regel wie am Schreibtisch.
 */
async function aufwertungAus(knopf) {
    knopf.disabled = true;

    const antwort = await foyerPost(fehltDaten.urlFolge + knopf.dataset.unit + '/nicht-aufwerten');

    if (!antwort) { knopf.disabled = false; return; }

    knopf.closest('.dtl__datei').remove();
}

async function aufwertungAn(knopf) {
    knopf.disabled = true;

    const antwort = await foyerPost(fehltDaten.urlEintrag + knopf.dataset.id + '/wieder-aufwerten');

    if (!antwort) { knopf.disabled = false; return; }

    document.querySelectorAll('[data-id="' + knopf.dataset.id + '"]')
        .forEach(k => k.closest('.dtl__datei').remove());
}
