// Aus templates/settings/clients.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const clientsDaten = document.currentScript.dataset;

async function pruefeClient(knopf) {
    const form = knopf.closest('form');
    const anzeige = form.querySelector('.pruefung');
    const rumpf = {};
    for (const feld of form.querySelectorAll('input[name], select[name]')) {
        rumpf[feld.name] = feld.type === 'checkbox' ? (feld.checked ? '1' : '') : feld.value;
    }

    knopf.disabled = true;
    anzeige.textContent = 'wird geprüft';
    anzeige.className = 'pruefung';

    const antwort = await foyerPost(clientsDaten.urlEinstellungenClientTest, rumpf);
    knopf.disabled = false;
    if (!antwort) { anzeige.textContent = ''; return; }
    anzeige.textContent = antwort.message;
    anzeige.className = 'pruefung ' + (antwort.ok ? 'pruefung--ok' : 'pruefung--err');
}
