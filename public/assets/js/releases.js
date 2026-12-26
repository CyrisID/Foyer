// Aus templates/releases.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const releasesDaten = document.currentScript.dataset;

// Geholt wird über die Kennung des Angebots; Name und Adresse des Releases
// liegen dazu auf dem Server.
async function holen(knopf) {
    const anzeige = document.querySelector('.tafel__fuss .pruefung');
    knopf.disabled = true;
    knopf.textContent = 'wird geholt';

    const antwort = await foyerPost(
        releasesDaten.einheit,
        { angebot: knopf.dataset.angebot, tmdb_id: knopf.dataset.tmdb, imdb_id: knopf.dataset.imdb });

    if (!antwort) { knopf.disabled = false; knopf.textContent = 'Holen'; return; }

    anzeige.className = 'pruefung';
    anzeige.textContent = 'wird übergeben …';

    const stand = await foyerAufgabe(antwort.auftrag, s => {
        if (s.meldung) { anzeige.textContent = s.meldung; }
    });

    anzeige.className = 'pruefung ' + (stand.status === 'completed' ? 'pruefung--ok' : 'pruefung--err');
    anzeige.textContent = stand.meldung || (stand.status === 'completed'
        ? 'an den Download-Client übergeben' : 'hat nicht geklappt');
    knopf.textContent = stand.status === 'completed' ? 'geholt' : 'Holen';
    knopf.disabled = stand.status === 'completed';
}
