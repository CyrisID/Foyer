// Aus templates/settings/plex.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const plexDaten = document.currentScript.dataset;

async function pruefePlex(knopf) {
    const form = knopf.closest('form');
    const anzeige = form.querySelector('.pruefung');
    const rumpf = {};
    for (const feld of form.querySelectorAll('input[name]')) {
        rumpf[feld.name] = feld.type === 'checkbox' ? (feld.checked ? '1' : '') : feld.value;
    }
    knopf.disabled = true;
    anzeige.textContent = 'wird geprüft';
    anzeige.className = 'pruefung';

    const antwort = await foyerPost(plexDaten.urlEinstellungenPlexTest, rumpf);
    knopf.disabled = false;
    if (!antwort) { anzeige.textContent = ''; return; }
    anzeige.textContent = antwort.message;
    anzeige.className = 'pruefung ' + (antwort.ok ? 'pruefung--ok' : 'pruefung--err');
}

async function uebernehmen(knopf) {
    const anzeige = knopf.parentElement.querySelector('.pruefung');
    knopf.disabled = true;
    anzeige.textContent = 'wird abgerufen';
    anzeige.className = 'pruefung';

    const antwort = await foyerPost(plexDaten.urlEinstellungenPlexNutzer);
    knopf.disabled = false;
    if (!antwort) { anzeige.textContent = ''; return; }
    anzeige.textContent = antwort.message;
    anzeige.className = 'pruefung pruefung--ok';
    setTimeout(() => location.reload(), 2000);
}
