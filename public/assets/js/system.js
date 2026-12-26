// Aus templates/settings/system.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const systemDaten = document.currentScript.dataset;

async function starte(knopf, ziel) {
    knopf.disabled = true;
    const antwort = await foyerPost(ziel);
    knopf.textContent = antwort ? 'eingereiht' : 'Jetzt ausführen';
    knopf.disabled = !antwort;
    if (antwort) setTimeout(() => location.reload(), 1500);
}

function melde(zeilen, art) {
    const feld = document.getElementById('updateprotokoll');
    feld.style.display = 'block';
    for (const zeile of zeilen) {
        const reihe = document.createElement('div');
        reihe.className = 'row';
        reihe.innerHTML = '<span class="mark mark--' +
            (art === 'fehler' ? 'missing' : 'complete') + '"></span><span class="row__title"></span>';
        reihe.querySelector('.row__title').textContent = zeile;
        feld.appendChild(reihe);
    }
}

// Zwei Schritte, zwei Anfragen. Die Migration muss mit den Klassen der neuen
// Fassung laufen — in derselben Anfrage hätte PHP noch die alten geladen.
async function paketEinspielen(knopf) {
    const feld = document.getElementById('paket');

    if (!feld.files.length) { alert('Erst eine ZIP-Datei auswählen.'); return; }

    knopf.disabled = true;
    knopf.textContent = 'wird eingespielt';
    document.getElementById('updateprotokoll').innerHTML = '';

    const daten = new FormData();
    daten.append('paket', feld.files[0]);

    let antwort;
    try {
        const rueck = await fetch(systemDaten.urlSystemPaket, {
            method: 'POST',
            headers: { 'X-CSRF-Token': document.querySelector('meta[name=csrf-token]').content },
            body: daten
        });
        // Weist IIS die Datei ab (404.13), sieht PHP sie nie, und die Antwort
        // ist eine HTML-Seite. Dann nicht auf die php.ini verweisen.
        antwort = await rueck.json().catch(() => ({
            error: (rueck.status === 404 || rueck.status === 413)
                ? 'Der Webserver hat die Datei abgewiesen, bevor Foyer sie sah (HTTP ' + rueck.status + '). '
                  + 'Unter IIS begrenzt maxAllowedContentLength in public/web.config die Größe, derzeit 50 MB.'
                : 'Die Antwort war nicht lesbar.'
        }));
        if (!rueck.ok) {
            melde(antwort.schritte || [], 'ok');
            melde([antwort.error || 'Das Einspielen ist fehlgeschlagen.'], 'fehler');
            knopf.disabled = false; knopf.textContent = 'Einspielen';
            return;
        }
    } catch (fehler) {
        melde(['Die Verbindung brach ab: ' + fehler.message], 'fehler');
        knopf.disabled = false; knopf.textContent = 'Einspielen';
        return;
    }

    melde(antwort.schritte, 'ok');
    melde(['Programm ' + antwort.von + ' → ' + antwort.nach], 'ok');
    melde(['Unangetastet: ' + antwort.geschont.join(', ')], 'ok');
    melde(['Rückweg: ' + antwort.sicherung_dateien + ' und ' + antwort.sicherung_db], 'ok');

    knopf.textContent = 'Datenbank wird nachgezogen';
    const schema = await foyerPost(systemDaten.urlSystemSchema);

    if (!schema) {
        melde(['Die Dateien sind getauscht, die Datenbank noch nicht. Der Knopf oben zieht sie nach.'], 'fehler');
        knopf.disabled = false; knopf.textContent = 'Einspielen';
        return;
    }

    melde(schema.schritte, 'ok');
    // Startet der Worker-Dienst noch dasselbe PHP? Nur unter Windows gefragt.
    if (schema.dienst) melde([schema.dienst.text], schema.dienst.ok ? 'ok' : 'fehler');

    // Kein automatisches Neuladen: es wischte den Bericht weg, bevor man ihn
    // lesen oder kopieren konnte — und gebraucht wird er genau dann, wenn
    // etwas erklaerungsbeduerftig war. Der Bericht steht ausserdem dauerhaft
    // unter «Bericht des letzten Updates».
    knopf.textContent = 'fertig — Seite neu laden';
    knopf.disabled = false;
    knopf.setAttribute('onclick', 'location.reload()');
}

async function schemaNachziehen(knopf) {
    knopf.disabled = true;
    knopf.textContent = 'läuft';
    const antwort = await foyerPost(systemDaten.urlSystemSchema);
    if (!antwort) { knopf.disabled = false; knopf.textContent = 'Datenbank nachziehen'; return; }
    melde(antwort.schritte, 'ok');
    if (antwort.dienst) melde([antwort.dienst.text], antwort.dienst.ok ? 'ok' : 'fehler');
    knopf.textContent = 'fertig — Seite neu laden';
    knopf.disabled = false;
    knopf.setAttribute('onclick', 'location.reload()');
}

/*
 * Kopieren ueber ein Textfeld und execCommand.
 *
 * navigator.clipboard gibt es nur im sicheren Kontext. Foyer laeuft im
 * Heimnetz ueblicherweise ueber http — dort ist die Zwischenablage-API schlicht
 * nicht vorhanden, und ein Aufruf scheitert wortlos.
 */
function berichtKopieren(knopf) {
    const feld = document.getElementById('berichttext');
    feld.select();
    feld.setSelectionRange(0, feld.value.length);

    let geklappt = false;

    try {
        geklappt = document.execCommand('copy');
    } catch (fehler) {
        geklappt = false;
    }

    knopf.textContent = geklappt ? 'kopiert' : 'bitte von Hand markieren';
    setTimeout(() => { knopf.textContent = 'Kopieren'; }, 3000);
}

/*
 * Das Protokoll leeren.
 *
 * Zurücknehmen lässt sich das nicht, deshalb die Rückfrage mit der Zahl —
 * «60 Zeilen» ist eine andere Entscheidung als «3 Zeilen».
 */
async function protokollLeeren(knopf) {
    const zeilen = JSON.parse(systemDaten.protokoll);

    if (!confirm(zeilen + ' Zeilen aus dem Protokoll entfernen?\n\n'
               + 'Das lässt sich nicht zurücknehmen. Eine Zeile bleibt stehen: '
               + 'dass geleert wurde und von wem.')) {
        return;
    }

    knopf.disabled = true;

    const antwort = await foyerPost(systemDaten.urlSystemProtokollLeeren);

    if (!antwort) { knopf.disabled = false; return; }

    document.getElementById('protokoll-stand').textContent =
        antwort.zeilen + ' Zeilen entfernt';

    setTimeout(() => location.reload(), 900);
}

/*
 * Dolby Vision umwandeln. Die Knöpfe stellen nur ein; gerechnet wird im
 * Dienst. Solange eine Umwandlung läuft, fragt die Seite alle fünf Sekunden
 * nach dem Stand und lädt neu, wenn sie fertig ist.
 */
async function umwandlungPruefen(knopf) {
    knopf.disabled = true;
    const antwort = await foyerPost(systemDaten.urlUmwandlung + '/pruefen');

    if (!antwort) { knopf.disabled = false; return; }

    knopf.textContent = 'prüft …';
    const stand = await foyerAufgabe(antwort.auftrag, null, 120);

    if (!stand.fertig) { alert(stand.meldung); }
    location.reload();
}

async function umwandlungAbbrechen(knopf, id) {
    if (!confirm('Diese Umwandlung abbrechen?')) { return; }
    knopf.disabled = true;
    if (await foyerPost(systemDaten.urlUmwandlung + '/' + id + '/abbrechen')) {
        setTimeout(() => location.reload(), 1500);
    } else {
        knopf.disabled = false;
    }
}

async function umwandlungWiederholen(knopf, id) {
    knopf.disabled = true;
    if (await foyerPost(systemDaten.urlUmwandlung + '/' + id + '/wiederholen')) {
        location.reload();
    } else {
        knopf.disabled = false;
    }
}

(function () {
    const zeile = document.querySelector('[data-umwandlung-laeuft]');
    if (!zeile) { return; }

    const nachsehen = async () => {
        try {
            const antwort = await fetch(systemDaten.urlUmwandlung, { headers: { 'Accept': 'application/json' } });
            const stand = await antwort.json();

            if (String(stand.id) !== zeile.dataset.umwandlungLaeuft) {
                location.reload();
                return;
            }

            const anteil = Math.round((stand.anteil || 0) * 1000) / 10;
            zeile.querySelector('[data-umwandlung-text]').textContent = stand.fortschritt;
            zeile.querySelector('[data-umwandlung-balken]').style.width = anteil + '%';
            zeile.querySelector('.mark').style.setProperty('--fill', Math.round(anteil) + '%');
        } catch (fehler) {
            // Der nächste Versuch kommt von selbst.
        }

        setTimeout(nachsehen, 5000);
    };

    setTimeout(nachsehen, 5000);
})();
