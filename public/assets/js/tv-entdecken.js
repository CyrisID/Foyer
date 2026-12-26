// Aus templates/tv/discover_indexer.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
var entdeckenDaten = document.currentScript.dataset;

var werk = null;

function knopf(text, beiOk, haupt) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'tv-knopf' + (haupt ? ' tv-knopf--haupt' : '');
    b.textContent = text;
    b.onclick = function () { beiOk(b); };

    return b;
}

function chip(text, art) {
    var c = document.createElement('span');
    c.className = 'tv-chip' + (art ? ' tv-chip--' + art : '');
    c.textContent = text;

    return c;
}

/* Ein Werk gewählt: was es ist, und was sich davon wünschen lässt. */
function werkWaehlen(kachel) {
    werk = kachel.dataset;

    var titel = document.querySelector('[data-werk-titel="' + CSS.escape(werk.werk) + '"]');
    document.getElementById('wunsch-titel').textContent =
        (titel ? titel.textContent : werk.titel) + (werk.jahr ? ' (' + werk.jahr + ')' : '');

    var chips = document.getElementById('wunsch-chips');
    chips.textContent = '';
    chips.appendChild(chip(werk.art === 'series' ? 'Serie' : 'Film'));
    if (werk.qualitaeten) { chips.appendChild(chip('beim Indexer: ' + werk.qualitaeten)); }
    if (werk.zustand === 'vorhanden') { chips.appendChild(chip('schon im Bestand', 'ok')); }
    if (werk.zustand === 'laedt') { chips.appendChild(chip('lädt')); }
    if (werk.zustand === 'vorgemerkt') { chips.appendChild(chip('wird schon gesucht')); }
    if (werk.zustand === 'pausiert') { chips.appendChild(chip('pausiert')); }

    var knoepfe = document.getElementById('wunsch-knoepfe');
    knoepfe.textContent = '';

    if (werk.art === 'series') {
        var ganz = knopf('Ganze Serie', function (b) { wuenschen('', b); }, true);
        ganz.setAttribute('data-tv-start', '');
        knoepfe.appendChild(ganz);
        knoepfe.appendChild(knopf('Neueste Staffel', function (b) { wuenschen('neueste:*', b); }));
        staffelnHolen(knoepfe);
    } else {
        var wunsch = knopf('Wünschen', function (b) { wuenschen('', b); }, true);
        wunsch.setAttribute('data-tv-start', '');
        knoepfe.appendChild(wunsch);
    }

    knoepfe.appendChild(knopf('Abbrechen', function () { tvDialog.schliessen(); }));
    tvDialog.oeffnen(document.getElementById('wunsch'));
}

/* Die Staffeln aus den Metadaten, still: ohne sie bleibt «Ganze Serie». */
function staffelnHolen(knoepfe) {
    var gefragt = werk;
    var merkmal = document.querySelector('meta[name=csrf-token]').content;

    fetch(entdeckenDaten.urlEntdeckenStaffeln, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-CSRF-Token': merkmal, 'Content-Type': 'application/json' },
        body: JSON.stringify({ title: werk.titel, year: werk.jahr })
    }).then(function (a) { return a.ok ? a.json() : {}; }).then(function (daten) {
        if (werk !== gefragt) { return; }

        var abbrechen = knoepfe.lastChild;

        (daten.staffeln || []).forEach(function (s) {
            if (!s.nr) { return; }

            knoepfe.insertBefore(knopf('Staffel ' + s.nr, function (b) { wuenschen(s.nr + ':*', b); }), abbrechen);
        });
    }).catch(function () {});
}

function wuenschen(folgen, b) {
    var beschriftung = b.textContent;

    b.disabled = true;
    b.textContent = 'wird gewünscht';

    tvPost(entdeckenDaten.urlAntraege, {
        title: werk.titel, year: werk.jahr, media_type: werk.art, id: '', quelle: '',
        tmdb_id: werk.tmdb, imdb_id: werk.imdb, tvdb_id: werk.tvdb, folgen: folgen
    }).then(function (antwort) {
        if (!antwort) {
            b.disabled = false;
            b.textContent = beschriftung;

            return;
        }

        tvDialog.schliessen();
        tvMeldung(antwort.status === 'exists'
            ? 'Das ist schon gewünscht.'
            : (antwort.status === 'approved'
                ? 'Aufgenommen. Foyer sucht danach.'
                : 'Gewünscht. Ein Verwalter gibt den Antrag frei.'));
    });
}
