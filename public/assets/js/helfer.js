// Aus templates/_helfer.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const helferDaten = document.currentScript.dataset;

// Maskiert einen Wert fuer HTML, das per innerHTML entsteht. Stand bis 0.8.29
// gleich dreimal da: im Kalender, im Handykalender und unter Entdecken.
function foyerSicher(wert) {
    return String(wert ?? '')
        .replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;').replaceAll("'", '&#39;');
}

// Schickt eine Aktion an den Server. Der Rumpf geht als JSON raus, das
// Merkmal gegen fremde Seiten als Kopfzeile. Bei einem Fehler gibt es
// eine Meldung und null zurueck.
async function foyerPost(pfad, rumpf) {
    try {
        const antwort = await fetch(pfad, {
            method: 'POST',
            headers: {
                'X-CSRF-Token': document.querySelector('meta[name=csrf-token]').content,
                'Content-Type': 'application/json',
            },
            body: JSON.stringify(rumpf || {}),
        });

        const daten = await antwort.json().catch(() => ({}));

        if (!antwort.ok) {
            alert(daten.error || 'Das hat nicht geklappt.');

            return null;
        }

        return daten;
    } catch (fehler) {
        alert('Keine Verbindung zum Server.');

        return null;
    }
}

/*
 * Etwas entfernen, mit Rueckfrage.
 *
 * Stand wortgleich in vier Einstellungsseiten. Vier Fassungen derselben
 * vier Zeilen laufen frueher oder spaeter auseinander — dieselbe Lehre
 * wie bei der Besetzung und beim Reihenband.
 */
async function entfernen(knopf, ziel, frage) {
    if (!confirm(frage)) return;

    const antwort = await foyerPost(ziel);

    if (antwort) location.reload();
}

/*
 * Wartet, bis ein eingereihter Auftrag durch ist.
 *
 * Aufgaben laufen im Hintergrunddienst, nicht in der Anfrage. Ohne dieses
 * Warten laedt die Seite neu, bevor gearbeitet wurde, und man drueckt F5,
 * bis sich etwas tut. Die Staffelauswahl wird von beiden Ansichten
 * eingebunden und ruft ihn auf.
 *
 * Meldet sich der Dienst gar nicht, wird das nach einer Weile gesagt statt
 * endlos zu drehen: dann laeuft er vermutlich nicht.
 */
async function foyerAufgabe(id, melde, sekunden = 90) {
    const ende = Date.now() + sekunden * 1000;
    let angenommen = false;

    while (Date.now() < ende) {
        await new Promise(r => setTimeout(r, 700));

        let stand;
        try {
            const antwort = await fetch(helferDaten.urlApiAuftrag + id);
            if (!antwort.ok) { continue; }
            stand = await antwort.json();
        } catch (fehler) { continue; }

        if (stand.status !== 'queued') { angenommen = true; }

        // Zurueckgestellt heisst: der Dienst startet gerade neu und holt
        // den Auftrag gleich. Weiterwarten, nicht abbrechen.
        if (stand.status === 'queued' && angenommen) { angenommen = false; }
        if (melde) { melde(stand); }
        if (stand.fertig) { return stand; }
    }

    return {
        fertig: false,
        status: angenommen ? 'laeuft' : 'wartet',
        meldung: angenommen
            ? 'Der Auftrag läuft noch. Der Stand steht auf der Systemseite.'
            : 'Der Hintergrunddienst hat den Auftrag nicht angenommen. Läuft er?'
    };
}
