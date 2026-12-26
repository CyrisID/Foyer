// Aus templates/wanted.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const fehltDaten = document.currentScript.dataset;

/*
 * Drei Wege aus «In Bearbeitung» heraus, und sie tun verschiedene Dinge.
 *
 * «Aufgeben» betrifft nur die eine Folge; die Serie bleibt mit allem, was sie
 * hat. «Löschen» wirft den ganzen Eintrag weg — bei einem Film ist das
 * dasselbe, bei einer Serie eben nicht, deshalb heisst der Knopf dort anders
 * und fragt schärfer.
 */
function zeileWeg(knopf) {
    const zeile = knopf.closest('.row');
    zeile.style.opacity = '.35';
    setTimeout(() => zeile.remove(), 400);
}

async function folgeAufgeben(knopf) {
    if (!confirm(knopf.dataset.folge + ' nicht mehr suchen?\n\n'
               + 'Die Folge verschwindet aus «In Bearbeitung». Die Serie bleibt in der Bibliothek.')) return;
    knopf.disabled = true;
    const antwort = await foyerPost(fehltDaten.urlFolge + knopf.dataset.unit + '/nicht-suchen');

    // Nur wegräumen, wenn sich wirklich etwas geändert hat. Sonst ist die
    // Zeile beim nächsten Aufruf wieder da, und das sieht aus wie ein Fehler
    // im Speichern statt wie das, was es ist.
    if (antwort && antwort.geaendert) {
        zeileWeg(knopf);

        return;
    }

    knopf.disabled = false;

    if (antwort && antwort.hinweis) {
        knopf.textContent = 'unverändert';
    }
}

async function filmLoeschen(knopf) {
    if (!confirm('«' + knopf.dataset.titel + '» löschen?\n\n'
               + 'Der Eintrag verschwindet auch aus «Filme & Serien».')) return;
    await loeschen(knopf, false);
}

async function serieLoeschen(knopf) {
    if (!confirm('Die ganze Serie «' + knopf.dataset.titel + '» löschen?\n\n'
               + 'Auch die Folgen, die bereits vorliegen, verschwinden aus der Bibliothek.\n'
               + 'Nur diese eine Folge loswerden: «Aufgeben».')) return;
    await loeschen(knopf, false);
}

/*
 * Und die Wege auf der Aufwertungsseite. Sie loeschen nichts.
 *
 * «Behalten» heisst: diese Fassung ist gut genug. Die Datei bleibt, der
 * Eintrag bleibt, nur die Suche nach etwas Besserem hoert auf. Verschwindet
 * die Datei spaeter, wird sie weiterhin gesucht — das ist der Unterschied zu
 * «nicht ueberwacht», und er ist wichtig.
 */
async function nichtAufwerten(knopf) {
    knopf.disabled = true;
    const antwort = await foyerPost(fehltDaten.urlFolge + knopf.dataset.unit + '/nicht-aufwerten');
    if (antwort) zeileWeg(knopf); else knopf.disabled = false;
}

async function eintragNichtAufwerten(knopf) {
    const serie = knopf.dataset.art !== 'movie';

    if (!confirm((serie ? 'Für die ganze Serie «' : 'Für «') + knopf.dataset.titel
               + '» keine bessere Fassung mehr suchen?\n\n'
               + 'Es wird nichts gelöscht: alle Dateien und der Eintrag bleiben, wie sie sind.\n'
               + 'Rückgängig geht das über «ausgenommen» oben auf dieser Seite.')) return;

    knopf.disabled = true;
    const antwort = await foyerPost(fehltDaten.urlEintrag + knopf.dataset.id + '/nicht-aufwerten');

    if (!antwort) { knopf.disabled = false; return; }

    document.querySelectorAll('[data-id="' + knopf.dataset.id + '"]').forEach(k => zeileWeg(k));
}

async function wiederAufwerten(knopf) {
    knopf.disabled = true;
    const antwort = await foyerPost(fehltDaten.urlEintrag + knopf.dataset.id + '/wieder-aufwerten');

    if (!antwort) { knopf.disabled = false; return; }

    document.querySelectorAll('[data-id="' + knopf.dataset.id + '"]').forEach(k => zeileWeg(k));
}

async function loeschen(knopf, mitDateien) {
    knopf.disabled = true;
    knopf.textContent = 'wird gelöscht';
    const antwort = await foyerPost(fehltDaten.urlEintrag + knopf.dataset.id + '/loeschen',
                                    { dateien: mitDateien ? '1' : '0' });
    if (!antwort) { knopf.disabled = false; knopf.textContent = 'Löschen'; return; }

    // Ehrlich sein: ohne die Dateien liest der nächste Scan den Titel wieder ein.
    if (antwort.kommt_zurueck) {
        alert('«' + antwort.titel + '» ist aus der Datenbank weg, aber ' + antwort.dateien
            + ' Datei(en) liegen noch im Medienordner. Der nächste Scan liest sie wieder ein. '
            + 'Zum endgültigen Entfernen den Ordner löschen oder auf der Detailseite '
            + '«mit Dateien» wählen.');
    }

    // Bei einer Serie fallen alle Zeilen desselben Eintrags weg, nicht nur diese.
    document.querySelectorAll('[data-id="' + knopf.dataset.id + '"]')
            .forEach(k => zeileWeg(k));
}
// Steht seit 0.7.3 auch an den offenen Folgen, nicht nur an den pausierten.
// Die Funktion lag im Skript, das nur die pausierte Liste laedt; der Knopf
// dort erschien zudem nie, weil der Liste die Staffelkennung fehlte.
async function staffelVerwerfen(knopf) {
    const d = knopf.dataset;

    if (!confirm('Staffel ' + d.staffel + ' von «' + d.titel + '» nicht mehr anzeigen?\n\n'
               + 'Alle fehlenden Folgen dieser Staffel verschwinden aus der Liste. '
               + 'Was schon heruntergeladen ist, bleibt unangetastet.')) return;

    knopf.disabled = true;
    const antwort = await foyerPost(fehltDaten.urlStaffel + d.gruppe + '/verwerfen');

    if (!antwort) { knopf.disabled = false; return; }

    // Die ganze Staffel auf einmal: jede Zeile derselben Gruppe verschwindet,
    // nicht bloss die, auf der geklickt wurde.
    document.querySelectorAll('[data-gruppe="' + d.gruppe + '"]').forEach(k => {
        const zeile = k.closest('.row');
        if (zeile) zeile.remove();
    });

    if (antwort.behalten > 0) {
        alert(antwort.anzahl + ' Folgen verworfen. ' + antwort.behalten
            + ' vorhandene Folgen dieser Staffel bleiben unberührt.');
    }
}
