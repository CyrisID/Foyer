// Aus templates/discover_indexer.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const entdeckenDaten = document.currentScript.dataset;

async function aufnehmen(knopf) {
    const d = knopf.dataset;
    const beschriftung = knopf.textContent.trim();
    knopf.disabled = true;

    // Bei einer Serie ist die Frage nicht «dieses Release?», sondern «welche
    // Folgen?». Der Indexer kann sie nicht beantworten — er zeigt nur, was
    // gerade als Release herumliegt. Deshalb erst die Auswahl aus den
    // Metadaten, und geholt wird danach das, was dazu passt.
    //
    // Fuer Antragsteller ebenso: die Auswahl endet dort in einem Antrag, der
    // die gewaehlten Folgen traegt.
    if (d.art === 'series') {
        knopf.disabled = false;
        await staffelnHolen(knopf, { title: d.titel, year: d.jahr },
            { staffel: d.staffel, folge: d.folgenr });

        return;
    }

    if (JSON.parse(entdeckenDaten.darfhinzufuegen)) {

    knopf.textContent = 'wird geholt';

    // Ein Klick, zwei Schritte: der Eintrag entsteht als Ziel des Imports, das
    // Release geht im selben Zug an den Download-Client. Vorher musste man ein
    // zweites Mal nach dem suchen, was man gerade vor sich hatte.
    const antwort = await foyerPost(entdeckenDaten.urlBestandHinzufuegen, {
        title: d.titel, year: d.jahr, media_type: d.art,
        angebot: d.angebot,
        tmdb_id: d.tmdb, imdb_id: d.imdb, tvdb_id: d.tvdb
    });

    if (!antwort) { knopf.disabled = false; knopf.textContent = beschriftung; return; }

    /* Ohne Auftrag gibt es nichts abzuwarten.
       «foyerAufgabe(undefined)» fragte sonst endlos nach einem Auftrag, den es
       nie gab: der Knopf blieb auf «wird geholt» stehen, obwohl der Eintrag
       laengst angelegt war. Ein Ende, das nie kommt, sieht aus wie ein
       haengender Server. */
    if (!antwort.auftrag) {
        knopf.textContent = antwort.status === 'vorhanden' ? 'schon da' : 'angelegt';
        knopf.title = 'Der Eintrag steht in der Bibliothek. Es wurde kein Release geholt.';

        return;
    }

    const stand = await foyerAufgabe(antwort.auftrag);

    if (stand.fertig && stand.status === 'completed') {
        knopf.textContent = 'wird geladen';
        knopf.title = stand.meldung || '';
    } else {
        knopf.disabled = false;
        knopf.textContent = beschriftung;
        alert(stand.meldung || 'Der Auftrag ist fehlgeschlagen.');
    }
    } else {
    knopf.textContent = 'wird beantragt';

    const antwort = await foyerPost(entdeckenDaten.urlAntraege, {
        title: d.titel, year: d.jahr, media_type: d.art, id: '', quelle: '',
        tmdb_id: d.tmdb, imdb_id: d.imdb, tvdb_id: d.tvdb
    });

    knopf.textContent = antwort ? 'beantragt' : beschriftung;
    knopf.disabled = Boolean(antwort);
    }
}



/*
 * Die Trefferliste: je Werk ein Block, beurteilt, filterbar.
 *
 * Seit 0.8.17 steht jeder Film und jede Serie als Block da: das Poster einmal
 * und gross, daneben Titel, Jahr und Art, darunter die Releases. Vorher stand
 * dasselbe kleine Poster an jedem Release desselben Films, und welches
 * Release zu welchem Film gehoert, musste man am Namen ablesen.
 *
 * Fremdtext wird maskiert - Releasenamen kommen vom Indexer, und der liefert,
 * was jemand dort eingetragen hat.
 */
(function () {
    const behaelter = document.getElementById('entd-daten');

    if (!behaelter) { return; }

    let treffer;

    // Ohne diesen Fang sah ein kaputter Datenblock aus wie «nichts gefunden»:
    // die Ueberschrift nannte die Trefferzahl, darunter blieb es leer, und
    // niemand konnte den Unterschied sehen.
    try {
        treffer = JSON.parse(behaelter.textContent);
    } catch (fehler) {
        document.getElementById('entdgruppen').innerHTML =
            '<div class="note note--err"><strong>Die Trefferliste liess sich nicht lesen.</strong> '
            + 'Der Indexer hat geliefert, die Anzeige ist daran gescheitert: '
            + String(fehler.message) + '</div>';

        return;
    }

    let filter = 'alle', sortierung = 'rang';

    // Wie viele Eintraege ein Werk zeigt, bevor der Rest einklappt: so viele,
    // wie neben sein Poster passen. Ist es nur einer mehr, steht er gleich
    // mit da; ein Knopf dafuer braeuchte denselben Platz.
    const SICHTBAR    = 3;
    const offeneWerke = new Set();

    const sicher = foyerSicher;

    const gb = b => (b / 1073741824).toFixed(1).replace('.', ',') + ' GB';
    const alt = t => t === null ? '–' : (t < 60 ? t + ' Tage' : Math.round(t / 30) + ' Monate');

    const regeln = {
        alle:  { name: 'Alles',               passt: () => true },
        gut:   { name: 'erfüllt mein Profil', passt: x => x.urteil === 'gut' },
        paket: { name: 'nur Pakete',          passt: x => !x.folge },
        neu:   { name: 'ohne Vorhandenes',    passt: x => x.zustand !== 'vorhanden' },
    };

    // Nur anbieten, wenn es welche gibt: ein Knopf mit einer Null daneben ist
    // ein Knopf, den man einmal drueckt und danach nie wieder.
    if (treffer.some(x => x.urteil === 'sprache')) {
        regeln.sprache = { name: 'andere Sprache', passt: x => x.urteil === 'sprache' };
    }

    // Die Zahl am Knopf sagt, was er bringt - dann muss man ihn nicht
    // ausprobieren, um zu sehen, dass er nichts uebriglaesst.
    document.getElementById('entdfilter').innerHTML = Object.entries(regeln)
        .map(([k, r]) => '<button type="button" data-f="' + k + '"'
            + (k === 'alle' ? ' class="an"' : '') + '>' + r.name
            + '<small>' + treffer.filter(r.passt).length + '</small></button>').join('');

    const vergleich = (a, b) => ({
        rang:    b.qualitaet_rang - a.qualitaet_rang || b.groesse - a.groesse,
        groesse: b.groesse - a.groesse,
        alter:   (a.alter ?? 9e9) - (b.alter ?? 9e9),
        jefolge: b.je_folge - a.je_folge,
    }[sortierung]);

    const sortiere = liste => liste.slice().sort(vergleich);

    // Wie es um den Titel steht, mit denselben Worten wie im Reihenband.
    const ZUSTAENDE = {
        vorhanden:  '<span class="chip chip--ok">im Bestand</span>',
        laedt:      '<span class="chip chip--brass">lädt</span>',
        vorgemerkt: '<span class="chip">wird gesucht</span>',
        pausiert:   '<span class="chip">pausiert</span>',
    };

    // Nichts mehr zu holen: schon im Bestand, oder im Profil nicht erlaubt.
    const erledigt = x => x.urteil === 'vorhanden' || x.urteil === 'aus';

    function zeichnen() {
        const sichtbar = treffer.filter(regeln[filter].passt);
        const werke    = new Map();

        sichtbar.forEach(x => {
            const k = x.werk || x.titel;

            if (!werke.has(k)) { werke.set(k, []); }

            werke.get(k).push(x);
        });

        // Vorn, was etwas bietet, in der Reihenfolge seines besten Releases;
        // was nur Vorhandenes oder Verbotenes hat, steht am Ende.
        const reihe = [...werke.entries()]
            .map(([k, liste]) => ({ k, liste: sortiere(liste), fertig: liste.every(erledigt) }))
            .sort((a, b) => (a.fertig - b.fertig) || vergleich(a.liste[0], b.liste[0]));

        const ziel = document.getElementById('entdgruppen');

        ziel.innerHTML = reihe.length === 0
            ? '<div class="empty"><strong>Nichts in dieser Auswahl.</strong> '
              + 'Für eine andere oben umschalten.</div>'
            : reihe.map(w => werkblock(w.k, w.liste, w.fertig)).join('');

        // Die neuen Bloecke bekommen Poster und Titel, die schon da sind (beim
        // ersten Zeichnen steht der Nachlader noch nicht, er holt das selbst).
        if (window.entdWerkbilder) { window.entdWerkbilder(ziel); }

        ziel.querySelectorAll('.folgeblock__kopf').forEach(k => k.onclick = e => {
            if (e.target.closest('button')) { return; }

            k.parentElement.classList.toggle('folgeblock--offen');
        });

        // Auf- und Zuklappen ohne neues Zeichnen; gemerkt wird es trotzdem,
        // damit ein Filter oder eine andere Sortierung den Block offen laesst.
        ziel.querySelectorAll('.werkblock__mehr').forEach(schalter => schalter.onclick = () => {
            const block = schalter.closest('.werkblock');
            const offen = block.classList.toggle('werkblock--offen');

            schalter.setAttribute('aria-expanded', offen ? 'true' : 'false');

            if (offen) {
                offeneWerke.add(block.dataset.werkblock);
            } else {
                offeneWerke.delete(block.dataset.werkblock);
            }
        });
    }

    // Die Abschnitte eines Werks: ein Film hat einen, eine Serie Komplett- und
    // Staffelpakete vor den Einzelfolgen. Einzelfolgen je Folge gefaltet:
    // sichtbar ist die beste Fassung, der Rest klappt auf. Vierzehn Zeilen
    // fuer acht Folgen liest niemand.
    function abschnitte(liste) {
        const nach = {};

        liste.forEach(x => (nach[x.abschnitt] = nach[x.abschnitt] || []).push(x));

        const rang = s => s.startsWith('Komplett') ? 0 : (s.includes('Staffelpakete') ? 1 : 2);

        return Object.keys(nach)
            .sort((a, b) => rang(a) - rang(b) || a.localeCompare(b, 'de', { numeric: true }))
            .map(name => {
                const teil = nach[name];

                if (!teil[0].folge) {
                    return { name, einheiten: teil.map(x => ({ x })) };
                }

                const folgen = {};

                teil.forEach(x => (folgen[x.folge] = folgen[x.folge] || []).push(x));

                return {
                    name,
                    einheiten: Object.keys(folgen).sort().map(f => ({ folge: f, fassungen: sortiere(folgen[f]) })),
                };
            });
    }

    function werkblock(k, liste, fertig) {
        const x       = liste[0];
        const serie   = x.media_type === 'series';
        const gut     = liste.filter(t => t.urteil === 'gut').length;
        const zustand = (liste.find(t => t.zustand) || {}).zustand;
        const teile   = abschnitte(liste);
        const gesamt  = teile.reduce((n, a) => n + a.einheiten.length, 0);
        const grenze  = gesamt <= SICHTBAR + 1 ? gesamt : SICHTBAR;
        const offen   = offeneWerke.has(k);

        // Was im Bestand steht, sagt der Hinweis daneben; ein zweites Urteil
        // darueber waere dasselbe noch einmal.
        const urteil = fertig
            ? (zustand === 'vorhanden' ? '' : '<span class="werkblock__urteil">nichts davon erlaubt</span>')
            : '<span class="werkblock__urteil werkblock__urteil--' + (gut ? 'gut' : 'keins') + '">'
              + (gut ? gut + ' davon brauchbar' : 'nichts, was dein Profil erfüllt') + '</span>';

        let n = 0;

        const inhalt = teile.map(a => {
            // Ueberschriften nur bei Serien: ein Film hat nur einen Abschnitt.
            const kopf = serie
                ? '<div class="werkblock__abschnitt' + (n >= grenze ? ' ist-weiter' : '') + '">' + sicher(a.name) + '</div>'
                : '';

            return kopf + a.einheiten.map(e => {
                const weiter = n++ >= grenze ? ' ist-weiter' : '';

                return e.folge ? folgeblock(e.folge, e.fassungen, weiter) : zeile(e.x, false, weiter);
            }).join('');
        }).join('');

        // «Alle 5 Releases», solange jede Zeile ein Release ist; mit gefalteten
        // Folgen stimmt die Zahl der Zeilen nicht mit der der Releases ueberein.
        const nurReleases = teile.every(a => a.einheiten.every(e => !e.folge));
        const mehr = gesamt > grenze
            ? '<button type="button" class="werkblock__mehr" aria-expanded="' + (offen ? 'true' : 'false') + '">'
              + '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
              + 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>'
              + '<span class="werkblock__zu">'
              + (nurReleases ? 'Alle ' + liste.length + ' Releases zeigen' : (gesamt - grenze) + ' weitere zeigen')
              + '</span><span class="werkblock__auf">Weniger zeigen</span></button>'
            : '';

        // Titel und Jahr, wie Bestand oder TMDB sie nennen; bis TMDB geantwortet
        // hat, der Name aus dem Release. Der Nachlader setzt den richtigen ein.
        return '<article class="werkblock' + (fertig ? ' werkblock--erledigt' : '')
            + (offen ? ' werkblock--offen' : '') + '" data-werkblock="' + sicher(k) + '">'
            + '<div class="werkblock__bild">' + werkbild(x) + '</div>'
            + '<div class="werkblock__inhalt">'
            +   '<div class="werkblock__kopf">'
            +     '<div class="werkblock__name">'
            +       '<h3 class="werkblock__titel">'
            +         '<span data-werk-titel="' + sicher(x.werk) + '">' + sicher(x.werk_titel || x.erkannt || x.titel) + '</span> '
            +         '<span class="werkblock__jahr" data-werk-jahr="' + sicher(x.werk) + '">'
            +           sicher(x.werk_jahr || x.jahr || '') + '</span>'
            +       '</h3>'
            +       '<div class="werkblock__meta">'
            +         '<span class="werkblock__art">' + (serie ? 'Serie' : 'Film') + '</span>'
            +         '<span>' + liste.length + (liste.length === 1 ? ' Release' : ' Releases') + '</span>'
            +         urteil
            +       '</div>'
            +     '</div>'
            +     (ZUSTAENDE[zustand] || '')
            +   '</div>'
            +   inhalt
            +   mehr
            + '</div>'
            + '</article>';
    }

    function folgeblock(folge, fassungen, weiter) {
        const rest = fassungen.length - 1;

        return '<div class="folgeblock' + weiter + '">'
            + '<div class="folgeblock__kopf">'
            +   '<span class="folgeblock__pfeil">' + (rest ? '&#9654;' : '') + '</span>'
            +   '<span class="folgeblock__nr">' + sicher(folge) + '</span>'
            +   zeile(fassungen[0], true, '')
            +   (rest ? '<span class="folgeblock__rest">+' + rest + ' weitere</span>' : '')
            + '</div>'
            + (rest ? '<div class="folgeblock__weitere">'
                + fassungen.slice(1).map(x => zeile(x, false, '')).join('') + '</div>' : '')
            + '</div>';
    }

    // Das Poster des Werks, einmal je Block. Es traegt nur Werk und Stand;
    // was es zeigt, setzt entdWerkbilder (_entdecken_poster.twig).
    const werkbild = x => '<span class="werkbild werkblock__poster" aria-hidden="true"'
        + ' data-werk="' + sicher(x.werk) + '"'
        + (x.poster ? ' data-bild="' + sicher(x.poster) + '"' : '')
        + ' data-stand="' + sicher(x.poster_stand) + '"></span>';

    function zeile(x, schlank, weiter) {
        const jeFolge = x.je_folge && x.je_folge !== x.groesse
            ? '<small>' + gb(x.je_folge) + ' je Folge</small>' : '';
        const sprachen = x.sprachen.length ? sicher(x.sprachen.join(' ').toUpperCase()) : '—';

        return '<div class="trf trf--' + x.urteil + (x.empfohlen ? ' trf--empfohlen' : '') + weiter + '"'
            + (schlank ? ' style="flex:1;padding-left:0"' : '') + '>'
            + '<span class="trf__urteil trf__urteil--' + x.urteil + '"></span>'
            + '<div class="trf__titel">'
            +   '<div class="trf__name" title="' + sicher(x.titel) + '">' + sicher(x.titel) + '</div>'
            +   '<div class="trf__warum trf__warum--' + x.urteil + '">'
            +     (x.empfohlen
                    ? '<span class="marke--empfohlen">das würde Foyer nehmen</span> · ' : '')
            +     sicher(x.urteiltext) + '</div>'
            + '</div>'
            /* Die Zahlen in einer Huelle. Am breiten Schirm loest sie sich auf
               (display: contents), und jede Zahl steht in ihrer festen Spalte,
               untereinander ausgerichtet; wird es schmal, rueckt sie
               geschlossen unter den Namen, statt ihn auf ein paar Zeichen zu
               druecken. Die Zahl der Zellen steht fest: als «im Bestand» noch
               eine eigene Kachel war, rutschte der Knopf bei acht Kacheln in
               eine neue Zeile und schrumpfte dort zu einem Kreis. */
            + '<div class="trf__fakten">'
            +   '<span class="trf__quali"><span class="chip">' + sicher(x.qualitaet) + '</span></span>'
            +   '<span class="trf__zahl trf__sprachen" title="' + sprachen + '">' + sprachen + '</span>'
            +   '<span class="trf__zahl">' + gb(x.groesse) + jeFolge + '</span>'
            +   '<span class="trf__zahl">' + alt(x.alter)
            +     '<small>' + sicher(x.indexer)
            +     (x.auch_bei.length ? ' +' + x.auch_bei.length : '') + '</small></span>'
            +   '<span class="trf__tun">' + knopf(x) + '</span>'
            + '</div>'
            + '</div>';
    }

    /* «im Bestand» heisst: den TITEL gibt es schon — nicht diese Folge und
       nicht diese Fassung. Der Knopf verschwand deshalb genau dann, wenn man
       ihn braucht: bei einer Serie, von der eine Folge fehlt, oder bei einem
       Film, den man aufwerten will. Der Hinweis steht seit 0.8.17 einmal im
       Kopf des Werks; der Knopf bleibt an jedem Release, ohne Bedingung. */
    function knopf(x) {
        return '<button class="btn btn--small' + (x.empfohlen ? ' btn--primary' : '') + '"'
              /* Der ERKANNTE Titel, nicht der Releasename. Sonst hiess der
                 Eintrag «Die.Erfindung.Nebelwerk.2014.German.DTSHD.Dubbed.
                 DL.2160p...» — und danach findet weder TMDB einen Treffer noch
                 der Indexer beim naechsten Suchlauf etwas. */
              + ' data-art="' + sicher(x.media_type) + '"'
              + ' data-titel="' + sicher(x.erkannt || x.titel) + '"'
              + ' data-jahr="' + (x.jahr ?? '') + '"'
              /* Welches Release geholt wird, sagt die Kennung des Angebots.
                 Name und Adresse liegen dazu auf dem Server: die Adresse
                 trägt den Schlüssel des Indexers und hat im Quelltext der
                 Seite nichts verloren. Wer nur beantragen darf, bekommt
                 keine Kennung. */
              + ' data-angebot="' + sicher(x.angebot ?? '') + '"'
              /* Die Kennungen, die der Indexer zum Release nennt. Mit ihnen
                 findet der Metadatenabgleich den Film auch dann, wenn der Name
                 aus dem Release kein Katalogtitel ist. */
              + ' data-tmdb="' + (x.tmdb_id ?? '') + '" data-imdb="' + sicher(x.imdb_id ?? '') + '"'
              + ' data-tvdb="' + (x.tvdb_id ?? '') + '"'
              + ' data-staffel="' + (x.staffel ?? '') + '"'
              + ' data-folgenr="' + ((x.folgen_nr && x.folgen_nr[0]) ?? '') + '"'
              + ' onclick="aufnehmen(this)">'
              + (x.media_type === 'series' ? 'Staffeln wählen' : 'Anfragen') + '</button>';
    }

    document.getElementById('entdfilter').addEventListener('click', e => {
        const wahl = e.target.closest('[data-f]');

        if (!wahl) { return; }

        document.querySelectorAll('[data-f]').forEach(x => x.classList.remove('an'));
        wahl.classList.add('an');
        filter = wahl.dataset.f;
        zeichnen();
    });

    document.getElementById('entdsort').onchange = e => {
        sortierung = e.target.value;
        zeichnen();
    };

    zeichnen();
})();
