// Aus templates/wanted.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const verwerfenDaten = document.currentScript.dataset;

async function folgeVerwerfen(knopf) {
    if (!confirm(knopf.dataset.folge + ' nicht mehr anzeigen?\n\n'
               + 'Die Zeile verschwindet aus dieser Liste. Auf der Platte wird nichts gelöscht, '
               + 'und über die Staffelauswahl auf der Detailseite kommt sie zurück.')) return;

    knopf.disabled = true;
    const antwort = await foyerPost(verwerfenDaten.urlFolge + knopf.dataset.unit + '/verwerfen');

    if (antwort && antwort.geaendert) {
        knopf.closest('.row').remove();

        return;
    }

    knopf.disabled = false;
}

async function fortsetzen(knopf) {
    knopf.disabled = true;

    // Der eigene Weg, kein Umschalter: «Fortsetzen» soll fortsetzen, auch
    // wenn der Eintrag selbst längst überwacht wird und nur die Folge nicht.
    const antwort = await foyerPost(verwerfenDaten.urlFolge + knopf.dataset.unit + '/fortsetzen');

    if (antwort && antwort.geaendert) {
        knopf.closest('.row').remove();

        return;
    }

    knopf.disabled = false;
    knopf.textContent = 'unverändert';
}
