// Aus templates/_reihe.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const reiheDaten = document.currentScript.dataset;

/* Ein Druck auf die Pille wählt aus, der nächste wieder ab. Das Poster
   kommt dabei aus seiner Blässe zurück — eine Bestätigung, für die es
   kein zusätzliches Zeichen braucht. */
function reihenwahlUmschalten(pille) {
    const an = pille.getAttribute('aria-pressed') !== 'true';

    pille.setAttribute('aria-pressed', an ? 'true' : 'false');
    pille.textContent = an ? '✓ ausgewählt' : '+ aufnehmen';
    pille.closest('.reihenteil').classList.toggle('reihenteil--gewaehlt', an);

    reihenwahlGeaendert();
}

/* Der Knopf für die Auswahl bleibt aus, solange nichts gewählt ist:
   sonst drückt man ihn und nichts passiert, ohne zu wissen warum. */
function reihenwahlGeaendert() {
    const gewaehlt = document.querySelectorAll('.reihenwahl[aria-pressed="true"]').length;
    const knopf    = document.getElementById('reihe-auswahl');

    if (!knopf) { return; }

    knopf.disabled    = gewaehlt === 0;
    knopf.textContent = gewaehlt === 0
        ? 'Auswahl aufnehmen'
        : gewaehlt + (gewaehlt === 1 ? ' Teil aufnehmen' : ' Teile aufnehmen');
}

/*
 * Aufnehmen heisst: Eintrag anlegen, Metadaten holen, suchen. Für mehrere
 * Teile in EINER Anfrage — fünf Anfragen hintereinander bleiben bei der
 * dritten hängen, und dann weiss niemand, was davon durchging.
 */
async function reiheAufnehmen(knopf, alle) {
    const haken = [...document.querySelectorAll('.reihenwahl')]
        .filter(h => alle || h.getAttribute('aria-pressed') === 'true');

    if (haken.length === 0) { return; }

    const stand = document.getElementById('reihe-stand');
    knopf.disabled = true;
    stand.textContent = 'wird aufgenommen';

    const titel = {};
    haken.forEach(h => { titel[h.dataset.tmdb] = h.dataset.titel; });

    const antwort = await foyerPost(reiheDaten.urlReiheAufnehmen, {
        tmdb_ids: haken.map(h => h.dataset.tmdb),
        titel:    titel,
    });

    if (!antwort) {
        knopf.disabled = false;
        stand.textContent = '';

        return;
    }

    /* Jede Kachel bekommt ihren neuen Zustand, statt die Seite neu zu
       laden: wer gerade ausgewählt hat, will sehen, was daraus wurde. */
    haken.forEach(h => {
        h.closest('.reihenteil').className = 'reihenteil reihenteil--vorgemerkt';
        h.outerHTML = '<span class="chip">wird gesucht</span>';
    });

    const zahl = Object.keys(antwort.aufgenommen || {}).length;
    stand.textContent = zahl === 0
        ? 'Alles davon war schon da.'
        : zahl + (zahl === 1 ? ' Teil aufgenommen.' : ' Teile aufgenommen.');

    reihenwahlGeaendert();
}
