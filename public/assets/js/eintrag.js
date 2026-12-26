// Aus templates/media.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const eintragDaten = document.currentScript.dataset;

async function profilAendern(feld) {
    feld.disabled = true;

    const antwort = await foyerPost(eintragDaten.urlEintragProfil,
                                    { profile_id: feld.value });

    feld.disabled = false;

    // Nach dem Wechsel sucht Foyer sofort nach. Ohne Hinweis wüsste niemand,
    // dass gerade etwas passiert.
    if (antwort) {
        feld.insertAdjacentHTML('afterend',
            '<span class="chipwahl__hinweis">wird gesucht</span>');
    }
}


/*
 * Auffrischen mit Rückmeldung.
 *
 * Vorher wurde nach dem Warten stumpf neu geladen — auch wenn der Auftrag
 * fehlgeschlagen war. Aus Sicht des Benutzers passierte dann schlicht nichts,
 * und der eigentliche Grund stand nur im Protokoll. Der häufigste Grund: der
 * Hintergrunddienst läuft noch mit dem Code von vor dem Update und kennt die
 * Aufgabe gar nicht.
 */
async function angabenAuffrischen(knopf) {
    const beschriftung = knopf.textContent.trim();
    knopf.disabled = true;
    knopf.textContent = 'wird gelesen';

    const antwort = await foyerPost(eintragDaten.urlEintragMedienangaben);

    if (!antwort) { knopf.disabled = false; knopf.textContent = beschriftung; return; }

    const stand = await foyerAufgabe(antwort.auftrag);

    if (stand.fertig && stand.status === 'completed') {
        location.reload();
        return;
    }

    knopf.disabled = false;
    knopf.textContent = beschriftung;
    alert(stand.meldung || 'Das Auffrischen ist fehlgeschlagen. Der Grund steht auf der Systemseite.');
}

/*
 * Löschen mit zwei Fragen statt einer.
 *
 * Die erste ist die eigentliche. Die zweite kommt nur, wenn Dateien im Spiel
 * sind, und sie ist nötig: löscht man bloss die Datenbankzeile, liest der
 * nächste Ordner-Scan denselben Titel wieder ein, und man hält Foyer für
 * kaputt.
 */
async function eintragLoeschen() {
    const titel = JSON.parse(eintragDaten.itemTitle);
    const dateien = JSON.parse(eintragDaten.dateienGesamt);

    if (!confirm('«' + titel + '» aus der Bibliothek löschen?')) return;

    let mitDateien = false;

    if (dateien > 0) {
        mitDateien = confirm('Es liegen ' + dateien + ' Datei(en) im Medienordner.\n\n'
            + 'OK  = Dateien mit löschen (endgültig).\n'
            + 'Abbrechen = nur den Eintrag; der nächste Ordner-Scan liest sie wieder ein.');
    }

    const antwort = await foyerPost(eintragDaten.urlEintragLoeschen,
                                    { dateien: mitDateien ? '1' : '0' });

    if (antwort) location.href = eintragDaten.urlBestand;
}
