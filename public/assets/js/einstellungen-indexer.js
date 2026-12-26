// Aus templates/settings/indexers.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const indexerDaten = document.currentScript.dataset;

// Die Auswahl füllt Name und Adresse. Abtippen ist fehleranfällig, und ein
// Tippfehler in der Adresse sieht später genauso aus wie ein falscher Schlüssel.
function uebernehmen(feld) {
    const gewaehlt = feld.options[feld.selectedIndex];
    const form = feld.closest('form');
    const hinweis = document.getElementById('indexer-hinweis');

    if (!feld.value) { hinweis.textContent = ''; return; }

    form.querySelector('[name=name]').value = gewaehlt.dataset.name;
    form.querySelector('[name=url]').value  = gewaehlt.dataset.url;
    hinweis.textContent = gewaehlt.dataset.hinweis || '';
    form.querySelector('[name=api_key]').focus();
}

async function pruefeIndexer(knopf) {
    const form = knopf.closest('form');
    const anzeige = form.querySelector('.pruefung');
    const rumpf = {};
    for (const feld of form.querySelectorAll('input[name]')) rumpf[feld.name] = feld.value;

    knopf.disabled = true;
    anzeige.textContent = 'wird geprüft';
    anzeige.className = 'pruefung';

    const antwort = await foyerPost(indexerDaten.urlEinstellungenIndexerTest, rumpf);
    knopf.disabled = false;
    if (!antwort) { anzeige.textContent = ''; return; }
    anzeige.textContent = antwort.message;
    anzeige.className = 'pruefung ' + (antwort.ok ? 'pruefung--ok' : 'pruefung--err');
}
