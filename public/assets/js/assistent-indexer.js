// Aus templates/wizard/indexer.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const assistentDaten = document.currentScript.dataset;

function uebernehmen(schluessel) {
    const feld = document.getElementById('bekannt');
    const gewaehlt = feld.options[feld.selectedIndex];
    const hinweis = document.getElementById('indexer-hinweis');

    if (!schluessel) { hinweis.textContent = ''; return; }

    document.getElementById('f-name').value = gewaehlt.dataset.name;
    document.getElementById('f-url').value  = gewaehlt.dataset.url;
    hinweis.textContent = gewaehlt.dataset.hinweis || '';
    document.getElementById('f-api_key').focus();
}

async function speichern(knopf) {
    const form = knopf.closest('form');
    const anzeige = form.querySelector('.tafel__fuss .pruefung');
    const rumpf = {};
    for (const feld of form.querySelectorAll('input[name]')) rumpf[feld.name] = feld.value;

    knopf.disabled = true;
    anzeige.textContent = 'wird gespeichert';
    anzeige.className = 'pruefung';

    const antwort = await foyerPost(assistentDaten.urlAssistentIndexerSpeichern, rumpf);
    knopf.disabled = false;

    if (!antwort) { anzeige.textContent = ''; return; }
    anzeige.textContent = 'gespeichert';
    anzeige.className = 'pruefung pruefung--ok';
    setTimeout(() => location.href = assistentDaten.urlAssistentClient, 700);
}
