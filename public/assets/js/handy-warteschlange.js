// Aus templates/handy/queue.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const warteschlangeDaten = document.currentScript.dataset;

/*
 * Der Auftrag verschwindet aus der Warteschlange. Auf die Sperrliste kommt das
 * Release dadurch NICHT - die fuellt Foyer selbst, wenn ein Download wirklich
 * scheitert. Von Hand abgebrochen heisst nicht kaputt, und beim naechsten Lauf
 * darf dasselbe Release wieder in Frage kommen.
 */
async function ausWarteschlange(knopf) {
    if (!confirm('«' + knopf.dataset.titel + '» entfernen? Auch beim Download-Client, samt Dateien.')) {
        return;
    }

    knopf.disabled = true;

    const antwort = await foyerPost(warteschlangeDaten.urlWarteschlange + knopf.dataset.id + '/entfernen');

    if (!antwort) { knopf.disabled = false; return; }

    knopf.closest('.zeile').remove();

    if (!document.querySelector('.zeile')) { location.reload(); }
}

/* Eine Aufgabe von Hand anstossen und danach nachsehen, was daraus wurde. */
async function aufgabe(knopf, name, beschriftung) {
    knopf.disabled = true;
    knopf.textContent = 'läuft';

    const antwort = await foyerPost(warteschlangeDaten.urlAufgabe + name);

    setTimeout(() => location.reload(), antwort ? 1500 : 0);

    if (!antwort) { knopf.disabled = false; knopf.textContent = beschriftung; }
}
