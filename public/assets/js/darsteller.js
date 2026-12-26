// Aus templates/_darsteller_js.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const darstellerDaten = document.currentScript.dataset;

(function () {
    const verwalter = JSON.parse(darstellerDaten.isManager);
    const kurz      = document.body.classList.contains('handy');

    // Die Biografie ist auf wenige Zeilen gekuerzt. «mehr» nur, wenn sie
    // wirklich laenger ist: bei zwei Saetzen fuehrte der Knopf ins Leere.
    const bio  = document.getElementById('darsteller-bio');
    const mehr = document.querySelector('.darsteller__mehr');

    function mehrPruefen() {
        if (bio && mehr && !bio.classList.contains('darsteller__bio--offen')) {
            mehr.hidden = bio.scrollHeight <= bio.clientHeight + 1;
        }
    }

    mehrPruefen();
    if (document.fonts) { document.fonts.ready.then(mehrPruefen); }

    window.darstellerBio = function (knopf) {
        const offen = bio.classList.toggle('darsteller__bio--offen');

        knopf.textContent = offen ? 'weniger' : 'mehr';
        knopf.setAttribute('aria-expanded', offen ? 'true' : 'false');
    };

    window.darstellerAuffrischen = async function (knopf) {
        knopf.disabled = true;

        const antwort = await foyerPost(darstellerDaten.urlDarstellerAuffrischen);

        if (antwort) {
            location.reload();
        } else {
            knopf.disabled = false;
        }
    };

    const poster = document.getElementById('darsteller-poster');

    if (!poster) { return; }

    const liste       = document.getElementById('darsteller-liste');
    const zeilen      = document.getElementById('darsteller-zeilen');
    const leer        = document.getElementById('darsteller-leer');
    const sortierung  = document.getElementById('darsteller-sortierung');
    const leiste      = document.getElementById('darsteller-auswahl');
    const anzahl      = document.getElementById('darsteller-anzahl');
    const staffeln    = document.getElementById('darsteller-staffeln');
    const staffelwahl = document.getElementById('darsteller-staffelwahl');
    const los         = document.getElementById('darsteller-los');
    const meldung     = document.getElementById('darsteller-meldung');

    // Kurz- und Gastauftritte stehen erst auf Wunsch da; ohne Schalter gibt
    // es keine.
    const klein    = document.getElementById('darsteller-klein');
    const filter   = { art: 'alle', bestand: 'alle', klein: klein ? klein.getAttribute('aria-pressed') === 'true' : true };
    const gewaehlt = new Map();

    // Die Reihenfolge von TMDB als zweiter Schluessel: bei gleichem Datum
    // springen die Titel sonst bei jedem Umsortieren.
    const karten = Array.from(poster.querySelectorAll('.darsteller__titel'));
    const reihen = zeilen ? Array.from(zeilen.querySelectorAll('.darsteller__zeile')) : [];

    karten.forEach((k, i) => { k.dataset.platz = i; });
    reihen.forEach((z, i) => { z.dataset.platz = i; });

    function passt(el) {
        if (!filter.klein && el.dataset.klein === '1') { return false; }
        if (filter.art !== 'alle' && el.dataset.art !== filter.art) { return false; }
        if (filter.bestand === 'vorhanden') { return el.dataset.zustand === 'vorhanden'; }
        if (filter.bestand === 'fehlt') { return el.dataset.zustand !== 'vorhanden'; }

        return true;
    }

    // «data-jahr» ist das Datum als Text, ohne Termin «9999»: so stehen
    // angekuendigte Titel bei «Neueste zuerst» oben und bei «Älteste» unten.
    function vergleich(a, b) {
        const richtung = sortierung && sortierung.value === 'alt' ? 1 : -1;

        if (a.dataset.jahr !== b.dataset.jahr) {
            return a.dataset.jahr < b.dataset.jahr ? -richtung : richtung;
        }

        return a.dataset.platz - b.dataset.platz;
    }

    function ordnen() {
        let sichtbar = 0;

        karten.slice().sort(vergleich).forEach(k => {
            k.hidden = !passt(k);
            sichtbar += k.hidden ? 0 : 1;
            poster.appendChild(k);
        });

        if (zeilen) {
            zeilen.querySelectorAll('.darsteller__jahrzehnt').forEach(z => z.remove());

            let zuletzt = null;

            reihen.slice().sort(vergleich).forEach(z => {
                z.hidden = !passt(z);

                if (!z.hidden && z.dataset.jahrzehnt !== zuletzt) {
                    zuletzt = z.dataset.jahrzehnt;

                    const kopf = document.createElement('div');
                    kopf.className   = 'darsteller__jahrzehnt';
                    kopf.textContent = zuletzt;
                    zeilen.appendChild(kopf);
                }

                zeilen.appendChild(z);
            });
        }

        if (leer) { leer.hidden = sichtbar > 0; }
    }

    // Die Umschalter. Nur Knoepfe in einer .toggle: die Kacheln tragen
    // dieselben Kennzeichen.
    function umschalter(merkmal, wenn) {
        const knoepfe = document.querySelectorAll('.toggle button[data-' + merkmal + ']');

        knoepfe.forEach(b => b.addEventListener('click', () => {
            knoepfe.forEach(x => x.setAttribute('aria-pressed', x === b ? 'true' : 'false'));
            wenn(b.dataset[merkmal]);
        }));
    }

    umschalter('art', w => { filter.art = w; ordnen(); });
    umschalter('bestand', w => { filter.bestand = w; ordnen(); });

    // Die Zahlen an den Umschaltern zaehlen mit, was der Schalter fuer
    // Kurzauftritte zulaesst; Art und Bestand bleiben dabei aussen vor, wie
    // die Seite sie schreibt.
    function zaehlen() {
        const basis = karten.filter(k => filter.klein || k.dataset.klein !== '1');
        const zahl  = {
            alle:      basis.length,
            movie:     basis.filter(k => k.dataset.art === 'movie').length,
            series:    basis.filter(k => k.dataset.art === 'series').length,
            vorhanden: basis.filter(k => k.dataset.zustand === 'vorhanden').length,
            fehlt:     basis.filter(k => k.dataset.zustand !== 'vorhanden').length,
        };

        document.querySelectorAll('.toggle__zahl[data-zahl]').forEach(z => { z.textContent = zahl[z.dataset.zahl]; });
    }

    if (klein) {
        klein.addEventListener('click', () => {
            filter.klein = !filter.klein;
            klein.setAttribute('aria-pressed', filter.klein ? 'true' : 'false');
            zaehlen();
            ordnen();
        });
    }
    umschalter('ansicht', w => {
        poster.hidden = w !== 'poster';
        if (liste) { liste.hidden = w !== 'liste'; }
    });

    if (sortierung) { sortierung.addEventListener('change', ordnen); }

    // --- Auswahl ------------------------------------------------------------

    function wahlKnoepfe(schluessel) {
        return document.querySelectorAll('.darsteller__wahl[data-schluessel="' + schluessel + '"]');
    }

    function wahlZeigen(knopf, an) {
        knopf.setAttribute('aria-pressed', an ? 'true' : 'false');

        if (knopf.classList.contains('chip')) {
            knopf.textContent = an ? '✓ ausgewählt' : knopf.dataset.text;
        } else {
            knopf.setAttribute('aria-label', knopf.dataset.titel + (an ? ' abwählen' : ' auswählen'));
        }

        const huelle = knopf.closest('.darsteller__titel, .darsteller__zeile');

        if (huelle) {
            huelle.classList.toggle(
                huelle.classList.contains('kachel') ? 'kachel--gewaehlt'
                    : (huelle.classList.contains('card') ? 'card--gewaehlt' : 'darsteller__zeile--gewaehlt'),
                an
            );
        }
    }

    // Nach dem Aufnehmen zeigt die Leiste ein paar Sekunden lang, was
    // geschah: sie steht dort, wo man gerade hinsieht, die Meldung oben in
    // der Liste ist nach langem Scrollen ausser Sicht.
    let quittung = null;

    function leisteZeigen() {
        if (!leiste) { return; }

        const zahl = gewaehlt.size;

        if (quittung !== null) {
            clearTimeout(quittung);
            quittung = null;
            leiste.classList.remove('darsteller__auswahl--erledigt');
        }

        leiste.hidden = zahl === 0;
        document.body.classList.toggle('darsteller--auswahl', zahl > 0);

        if (zahl === 0) { return; }

        if (staffeln) {
            staffeln.hidden = !Array.from(gewaehlt.values()).some(t => t.art === 'series');
        }

        anzahl.textContent = kurz ? zahl + ' ausgewählt' : zahl + ' Titel ausgewählt';
        los.textContent    = zahl + (kurz ? ' ' : ' Titel ') + (verwalter ? 'aufnehmen' : 'anfragen');
    }

    document.querySelectorAll('.darsteller__wahl').forEach(knopf => knopf.addEventListener('click', () => {
        const schluessel = knopf.dataset.schluessel;
        const an         = !gewaehlt.has(schluessel);

        if (an) {
            gewaehlt.set(schluessel, {
                art:     knopf.dataset.art,
                tmdb_id: Number(knopf.dataset.tmdb),
                titel:   knopf.dataset.titel,
                jahr:    knopf.dataset.jahr,
                poster:  knopf.dataset.poster,
            });
        } else {
            gewaehlt.delete(schluessel);
        }

        wahlKnoepfe(schluessel).forEach(b => wahlZeigen(b, an));
        leisteZeigen();
    }));

    window.darstellerAuswahlAufheben = function () {
        gewaehlt.forEach((t, schluessel) => wahlKnoepfe(schluessel).forEach(b => wahlZeigen(b, false)));
        gewaehlt.clear();
        leisteZeigen();
    };

    // Nach dem Aufnehmen: aus «+ aufnehmen» wird «wird gesucht» oder
    // «angefragt», an jeder Stelle, an der der Titel steht.
    function zustandSetzen(schluessel, zustand) {
        const text = zustand === 'vorgemerkt' ? 'wird gesucht' : 'angefragt';

        document.querySelectorAll('[data-schluessel="' + schluessel + '"]').forEach(el => {
            if (el.classList.contains('darsteller__wahl')) {
                if (el.classList.contains('chip')) {
                    const chip = document.createElement('span');
                    chip.className   = 'chip';
                    chip.textContent = text;
                    el.replaceWith(chip);
                } else {
                    const bild = el.closest('.kachel__foto').querySelector('.kachel__bild');
                    const art  = document.createElement('span');
                    art.className   = 'kachel__art kachel__art--' + (zustand === 'vorgemerkt' ? 'gesucht' : 'angefragt');
                    art.textContent = zustand === 'vorgemerkt' ? 'gesucht' : 'angefragt';
                    bild.appendChild(art);
                    el.remove();
                }

                return;
            }

            el.dataset.zustand = zustand;

            ['card', 'kachel'].forEach(art => {
                if (el.classList.contains(art)) {
                    el.classList.remove(art + '--fehlt', art + '--gewaehlt');
                    el.classList.add(art + '--' + zustand);
                }
            });
            el.classList.remove('darsteller__zeile--gewaehlt');
        });
    }

    window.darstellerAufnehmen = async function (knopf) {
        if (gewaehlt.size === 0) { return; }

        knopf.disabled = true;

        const antwort = await foyerPost(darstellerDaten.urlDarstellerAufnehmen, {
            titel:    Array.from(gewaehlt.values()),
            staffeln: staffelwahl ? staffelwahl.value : 'erste',
        });

        knopf.disabled = false;

        if (!antwort) { return; }

        const teile    = [];
        const erledigt = [];
        let warnung    = false;

        const melde = (welche, zustand, einzahl, mehrzahl) => {
            welche.forEach(s => { zustandSetzen(s, zustand); erledigt.push(s); });

            if (welche.length > 0) {
                teile.push(welche.length + ' ' + (welche.length === 1 ? einzahl : mehrzahl));
            }
        };

        if (verwalter) {
            melde(Object.keys(antwort.aufgenommen || {}), 'vorgemerkt',
                'Titel aufgenommen. Foyer sucht jetzt danach.', 'Titel aufgenommen. Foyer sucht jetzt danach.');
            melde(Object.keys(antwort.schon_da || {}), 'vorgemerkt',
                'Titel stand schon im Bestand.', 'Titel standen schon im Bestand.');
        } else {
            melde(antwort.angefragt || [], 'angefragt',
                'Titel angefragt. Er steht jetzt unter Anträge.', 'Titel angefragt. Sie stehen jetzt unter Anträge.');
            melde(antwort.freigegeben || [], 'vorgemerkt',
                'Titel freigegeben. Foyer sucht jetzt danach.', 'Titel freigegeben. Foyer sucht jetzt danach.');
            melde(antwort.schon_da || [], 'angefragt',
                'Titel war schon angefragt.', 'Titel waren schon angefragt.');

            if (antwort.fehler) {
                teile.push(antwort.fehler + ' Der Rest bleibt ausgewählt.');
                warnung = true;
            }
        }

        erledigt.forEach(s => gewaehlt.delete(s));
        leisteZeigen();

        if (meldung) {
            meldung.textContent = teile.join(' ');
            meldung.classList.toggle('note--ok', !warnung);
            meldung.classList.toggle('note--warn', warnung);
            meldung.hidden = teile.length === 0;

            // Bleibt etwas ausgewaehlt, steht der Grund oben; dorthin, damit
            // man ihn auch nach langem Scrollen liest.
            if (warnung) { meldung.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
        }

        if (leiste && gewaehlt.size === 0 && teile.length > 0) {
            anzahl.textContent = teile.join(' ');
            leiste.classList.add('darsteller__auswahl--erledigt');
            leiste.hidden = false;
            quittung = setTimeout(leisteZeigen, 5000);
        }
    };

    zaehlen();
    ordnen();
})();
