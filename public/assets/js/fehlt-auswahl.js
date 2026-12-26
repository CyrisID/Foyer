// Aus templates/wanted.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const auswahlDaten = document.currentScript.dataset;

function wahlGezaehlt() {
    const kaesten = [...document.querySelectorAll('.zeilenwahl')];
    const leiste  = document.getElementById('auswahlleiste');

    if (!leiste) { return; }

    // Die Leiste erscheint nur, wenn es überhaupt etwas auszuwählen gibt.
    leiste.hidden = kaesten.length === 0;

    const gewaehlt = kaesten.filter(k => k.checked).length;

    document.getElementById('auswahlzahl').textContent =
        gewaehlt + (gewaehlt === 1 ? ' ausgewählt' : ' ausgewählt');
    document.getElementById('auswahlweg').disabled = gewaehlt === 0;
    document.getElementById('auswahlalle').checked =
        gewaehlt > 0 && gewaehlt === kaesten.length;
}

function alleWaehlen(kasten) {
    document.querySelectorAll('.zeilenwahl').forEach(k => { k.checked = kasten.checked; });
    wahlGezaehlt();
}

async function ausgewaehlteEntfernen(knopf) {
    const ids = [...document.querySelectorAll('.zeilenwahl:checked')].map(k => k.value);

    if (ids.length === 0) { return; }
    if (!confirm(ids.length + ' erledigte Aufträge entfernen?\n\n'
               + 'Auf der Platte wird nichts gelöscht.')) { return; }

    knopf.disabled = true;
    knopf.textContent = 'wird entfernt';

    const antwort = await foyerPost(auswahlDaten.urlWarteschlangeAufraeumen,
        { ids: ids.join(',') });

    if (antwort) { location.reload(); return; }

    knopf.disabled = false;
    knopf.textContent = 'Ausgewählte entfernen';
}

document.addEventListener('DOMContentLoaded', wahlGezaehlt);

async function ausWarteschlange(knopf) {
    if (!confirm('Diesen Auftrag entfernen? Er wird auch beim Download-Client gelöscht, samt der geladenen Dateien.')) { return; }

    if (await foyerPost(auswahlDaten.urlWarteschlange + '/' + knopf.dataset.id + '/entfernen')) {
        knopf.closest('.row').remove();
    }
}
