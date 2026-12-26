// Aus templates/settings/profiles.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const profileDaten = document.currentScript.dataset;

/*
 * Die Vorschau zum Rueckfallprofil.
 *
 * Die Stufen stehen in der Auswahl nach Guete sortiert, oben die beste. Damit
 * genuegt der Abstand der beiden Positionen, um zu sagen, wie viele Stufen das
 * Profil erlauben wird — und ob die Wahl ueberhaupt eine Spanne ergibt. Vorher
 * musste man das Profil anlegen, um zu sehen, ob man richtig gewaehlt hatte.
 */
(function () {
    const bis  = document.getElementById('rf-bis');
    const ab   = document.getElementById('rf-ab');
    const text = document.getElementById('rf-vorschau');

    if (!bis || !ab) { return; }

    function zeige() {
        const i = bis.selectedIndex, j = ab.selectedIndex;
        const knopf = document.getElementById('rf-knopf');

        // Die niedrigere Stufe steht weiter unten in der Liste, also j > i.
        if (j < i) {
            text.textContent = 'Die niedrigste Stufe muss unter der Wunschqualität liegen.';
            text.style.color = 'var(--warn)';
            knopf.disabled = true;

            return;
        }

        text.textContent = '«' + bis.options[i].text + ', notfalls ' + ab.options[j].text
            + '» mit ' + (j - i + 1) + ' erlaubten Stufen';
        text.style.color = '';
        knopf.disabled = false;
    }

    bis.onchange = zeige;
    ab.onchange  = zeige;
    zeige();
})();

async function rueckfallProfil(knopf) {
    knopf.disabled = true;

    const antwort = await foyerPost(profileDaten.urlEinstellungenProfileRueckfall, {
        cutoff_quality_id: document.getElementById('rf-bis').value,
        min_quality_id:    document.getElementById('rf-ab').value,
    });

    knopf.disabled = false;

    if (antwort) { location.reload(); }
}

/*
 * Ein benutztes Profil loeschen heisst, seine Eintraege mitzunehmen.
 *
 * Vorher endete das mit «Dieses Profil benutzen noch 42 Eintraege», und danach
 * stand man genauso da wie davor.
 */
async function profilEntfernen(knopf, id, name, benutzt) {
    const auswahl = document.getElementById('ersatz-' + id);
    const ziel    = auswahl === null ? null : auswahl.options[auswahl.selectedIndex].text;

    const frage = benutzt === 0
        ? 'Profil ' + name + ' entfernen?'
        : 'Profil ' + name + ' entfernen und '
          + benutzt + (benutzt === 1 ? ' Eintrag' : ' Einträge') + ' auf ' + ziel + ' umstellen?';

    if (!confirm(frage)) { return; }

    knopf.disabled = true;

    const antwort = await foyerPost(profileDaten.urlEinstellungenProfile + id,
        auswahl === null ? {} : { ersatz_id: auswahl.value });

    knopf.disabled = false;

    if (antwort) { location.reload(); }
}
