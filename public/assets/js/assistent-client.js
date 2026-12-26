// Aus templates/wizard/client.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const assistentDaten = document.currentScript.dataset;

function umschalten(art) {
    document.getElementById('sab-felder').style.display    = art === 'sabnzbd' ? '' : 'none';
    document.getElementById('nzbget-felder').style.display = art === 'nzbget'  ? '' : 'none';
    const port = document.querySelector('[name=port]');
    if (port.value === '8080' || port.value === '6789') {
        port.value = art === 'nzbget' ? '6789' : '8080';
    }
}

async function speichern(knopf) {
    const form = knopf.closest('form');
    const anzeige = form.querySelector('.tafel__fuss .pruefung');
    const rumpf = {};
    for (const feld of form.querySelectorAll('input[name], select[name]')) {
        rumpf[feld.name] = feld.type === 'checkbox' ? (feld.checked ? '1' : '') : feld.value;
    }

    knopf.disabled = true;
    anzeige.textContent = 'wird gespeichert';
    anzeige.className = 'pruefung';

    const antwort = await foyerPost(assistentDaten.urlAssistentClientSpeichern, rumpf);
    knopf.disabled = false;

    if (!antwort) { anzeige.textContent = ''; return; }
    anzeige.textContent = 'gespeichert';
    anzeige.className = 'pruefung pruefung--ok';
    setTimeout(() => location.href = assistentDaten.urlAssistentFertig, 700);
}
