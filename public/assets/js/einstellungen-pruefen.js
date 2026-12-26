// Die Prüfknöpfe der Reiter Metadaten und Umwandlung. Bis 0.8.38 stand beides
// unter Allgemein (bis 0.8.29 eingebettet). Werte aus der Vorlage kommen als
// data-Attribute am <script>-Tag.
const pruefDaten = document.currentScript.dataset;

async function pruefeQuelle(knopf, quelle) {
    const anzeige = knopf.parentElement.querySelector('.pruefung');
    const form = knopf.closest('form');
    const rumpf = { quelle: quelle };
    for (const feld of form.querySelectorAll('input[name], select[name]')) rumpf[feld.name] = feld.value;

    knopf.disabled = true;
    anzeige.textContent = 'wird geprüft';
    anzeige.className = 'pruefung';

    const antwort = await foyerPost(pruefDaten.urlEinstellungenQuelleTest, rumpf);
    knopf.disabled = false;
    if (!antwort) { anzeige.textContent = ''; return; }
    anzeige.textContent = antwort.message;
    anzeige.className = 'pruefung ' + (antwort.ok ? 'pruefung--ok' : 'pruefung--err');
}

async function pruefe(knopf, ziel, felder) {
    const anzeige = knopf.parentElement.querySelector('.pruefung');
    const rumpf = {};
    for (const name of felder) {
        const feld = document.querySelector(`[name="${name}"]`);
        if (feld) rumpf[name] = feld.value;
    }
    const form = knopf.closest('form');
    for (const feld of form.querySelectorAll('input[name]')) rumpf[feld.name] = feld.value;

    knopf.disabled = true;
    anzeige.textContent = 'wird geprüft';
    anzeige.className = 'pruefung';

    const antwort = await foyerPost(ziel, rumpf);
    knopf.disabled = false;

    if (!antwort) { anzeige.textContent = ''; return; }
    anzeige.textContent = antwort.message;
    anzeige.className = 'pruefung ' + (antwort.ok ? 'pruefung--ok' : 'pruefung--err');
}
