// Aus templates/calendar.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const kalenderDaten = document.currentScript.dataset;

(function () {
    const daten  = JSON.parse(document.getElementById('kal-daten').textContent);
    const mehr   = JSON.parse(kalenderDaten.mehr);
    const heute  = JSON.parse(kalenderDaten.today);
    const wochentage = ['Mo','Di','Mi','Do','Fr','Sa','So'];
    let filter = 'alle', automatik = true;
    const uhren = [];


    const artName = e => ({
        kino: 'Kinostart', heim: 'Heimkino',
        serie: { da: 'liegt vor', fehlt: 'fehlt', laedt: 'lädt', kommt: 'Folge', start: 'Start' }[e.zustand]
    })[e.art] || 'Folge';

    const artKlasse = e => e.art === 'serie' ? e.zustand : e.art;

    /*
     * Fremdtext gehört maskiert, auch wenn er von TMDB oder Plex kommt.
     * Titel und Bildadressen wandern in Zeichenketten, die als HTML gesetzt
     * werden; ein Titel mit spitzer Klammer bräche das Markup auf, und im
     * schlimmsten Fall stünde da fremdes Skript. Die Quelle ist keine
     * Bürgschaft — sie liefert, was jemand dort eingetragen hat.
     */
    const sicher = foyerSicher;

    function zelle(tag) {
        const d = new Date(tag + 'T12:00');
        const heutig = tag === heute;
        const meine  = sichtbare(tag);
        const kopf = '<div class="kal__datum">'
            + (heutig ? 'heute' : wochentage[(d.getDay() + 6) % 7] + ' '
               + String(d.getDate()).padStart(2,'0') + '.' + String(d.getMonth()+1).padStart(2,'0') + '.')
            + '</div>';

        const bilder = meine.map((e, i) =>
            '<div class="kal__bild' + (i === 0 ? ' an' : '') + '">'
            + (e.bild ? '<img src="' + sicher(e.bild) + '" alt="" loading="lazy">' : '<span class="kal__ohne"></span>')
            + '<div class="kal__unten">'
            + '<span class="kal__art kal__art--' + artKlasse(e) + '">' + artName(e) + '</span>'
            + '<div class="kal__titel">' + sicher(e.titel)
            + (e.sub ? '<span class="kal__sub">' + sicher(e.sub) + '</span>' : '') + '</div></div>'
            /* Ohne Bestandseintrag fuehrte hier nur ein Knopf zum
               Vormerken. Man sah ein Poster, einen Titel und ein Datum und
               musste blind entscheiden; jetzt fuehrt das Bild auf eine
               Seite mit Beschreibung und beiden Terminen, und der Knopf
               bleibt fuer den kurzen Weg daneben. */
            + (e.ziel
                ? '<a class="kal__link" href="' + kalenderDaten.urlEintrag + e.ziel + '" aria-label="' + sicher(e.titel) + '"></a>'
                : (e.tmdb
                    ? '<a class="kal__link" href="' + kalenderDaten.urlVorschau + e.tmdb + '" aria-label="' + sicher(e.titel) + '"></a>'
                      + '<button class="kal__vormerken" type="button" data-tmdb="' + e.tmdb
                      + '" title="Für später vormerken">vormerken</button>'
                    : (e.suche
                        ? '<a class="kal__link" href="' + kalenderDaten.urlEntdecken + '?art=series&amp;q='
                          + encodeURIComponent(e.suche) + '" aria-label="' + sicher(e.titel) + '"></a>'
                        : '')))
            + '</div>').join('');

        const blaettern = meine.length > 1
            ? '<div class="kal__punkte">' + meine.map((_, i) =>
                  '<i class="' + (i === 0 ? 'an' : '') + '" data-i="' + i + '"></i>').join('') + '</div>'
              + '<button class="kal__pfeil kal__pfeil--links" type="button" data-schritt="-1" aria-label="zurück">&lsaquo;</button>'
              + '<button class="kal__pfeil kal__pfeil--rechts" type="button" data-schritt="1" aria-label="weiter">&rsaquo;</button>'
            : '';

        return '<div class="kal__tag' + (heutig ? ' kal__tag--heute' : '') + '" data-anzahl="' + meine.length + '">'
             + bilder + kopf + blaettern
             + (mehr[tag] ? '<span class="kal__mehr">+' + mehr[tag] + '</span>' : '')
             + '</div>';
    }

    const zeigen = (tag, n) => {
        const bilder = [...tag.querySelectorAll('.kal__bild')];
        const punkte = [...tag.querySelectorAll('.kal__punkte i')];
        const k = (n + bilder.length) % bilder.length;
        bilder.forEach((b, i) => b.classList.toggle('an', i === k));
        punkte.forEach((p, i) => p.classList.toggle('an', i === k));
    };
    const jetzt = tag => [...tag.querySelectorAll('.kal__bild')].findIndex(b => b.classList.contains('an'));

    /*
     * Vormerken heisst: Eintrag anlegen und überwachen. Gesucht wird der
     * Film dadurch nicht sofort — die Einheit bekommt sein
     * Erscheinungsdatum, und erst ab dem läuft er in der Suche mit.
     */
    async function vormerken(knopf) {
        knopf.disabled = true;
        knopf.textContent = 'wird vorgemerkt';

        const antwort = await foyerPost(kalenderDaten.urlKalenderVormerken,
                                        { tmdb_id: knopf.dataset.tmdb });

        if (!antwort) {
            knopf.disabled = false;
            knopf.textContent = 'vormerken';

            return;
        }

        knopf.outerHTML = '<a class="kal__link kal__vorgemerkt" href="' + kalenderDaten.urlEintrag
                        + antwort.item_id + '">vorgemerkt</a>';
    }

    function verdrahten() {
        document.querySelectorAll('.kal__vormerken').forEach(k =>
            k.onclick = e => { e.stopPropagation(); vormerken(k); });

        uhren.forEach(clearInterval); uhren.length = 0;
        const ruhig = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        document.querySelectorAll('.kal__tag[data-anzahl]').forEach((tag, nr) => {
            tag.querySelectorAll('.kal__punkte i').forEach(p => p.onclick = () => zeigen(tag, +p.dataset.i));
            tag.querySelectorAll('.kal__pfeil').forEach(b =>
                b.onclick = () => zeigen(tag, jetzt(tag) + (+b.dataset.schritt)));

            if (+tag.dataset.anzahl < 2 || !automatik || ruhig) { return; }

            // Versetzt starten: liefen alle Zellen im Gleichtakt, flackerte
            // die ganze Seite alle vier Sekunden auf einmal auf.
            let uhr = null;
            const starten = () => { uhr = setInterval(() => zeigen(tag, jetzt(tag) + 1), 4000); uhren.push(uhr); };
            setTimeout(starten, nr * 450);
            tag.onmouseenter = () => uhr && clearInterval(uhr);
            tag.onmouseleave = () => { if (automatik) { starten(); } };
        });
    }

    function zeichnen() {
        const w = document.getElementById('kal');
        w.className = 'kal';

        // Nur Tage, an denen wirklich etwas ansteht. Ein Wochenraster mit
        // leeren Zellen kostete drei Viertel der Fläche für nichts — bei
        // achtundzwanzig Tagen und sechs Terminen standen zweiundzwanzig
        // Kästen leer herum.
        const tage = Object.keys(daten).sort().filter(t => sichtbare(t).length > 0);

        if (tage.length === 0) {
            w.innerHTML = '<div class="empty"><strong>Nichts in dieser Auswahl.</strong>'
                        + ' Für die übrigen Arten oben umschalten.</div>';
            return;
        }

        /*
         * Nach Monaten gegliedert. Ein halbes Jahr am Stück ist eine
         * Bilderwand ohne Orientierung — man sieht Poster, aber nicht,
         * wann. Die Überschriften kosten eine Zeile je Monat und sagen
         * dazu, wie viel dort ansteht.
         */
        let letzterMonat = '';
        let html = '';

        tage.forEach(tag => {
            const monat = tag.slice(0, 7);

            if (monat !== letzterMonat) {
                if (letzterMonat !== '') { html += '</div>'; }

                const imMonat = tage.filter(t => t.startsWith(monat))
                    .reduce((n, t) => n + sichtbare(t).length, 0);

                html += '<div class="eyebrow kal__monat">' + monatsname(monat)
                      + '<span class="dim">' + imMonat
                      + (imMonat === 1 ? ' Termin' : ' Termine') + '</span></div>'
                      + '<div class="kal__raster">';
                letzterMonat = monat;
            }

            html += zelle(tag);
        });

        w.innerHTML = html + '</div>';
        verdrahten();
    }

    const monate = ['Januar','Februar','März','April','Mai','Juni',
                    'Juli','August','September','Oktober','November','Dezember'];

    const monatsname = m => {
        const [jahr, nr] = m.split('-');

        // Das Jahr nur, wenn es nicht das laufende ist — sonst steht es
        // sechsmal da und sagt jedes Mal dasselbe.
        return monate[Number(nr) - 1] + (jahr === heute.slice(0, 4) ? '' : ' ' + jahr);
    };

    /** Was an einem Tag nach dem gewählten Filter übrig bleibt. */
    function sichtbare(tag) {
        const alle = daten[tag] || [];

        return filter === 'alle' ? alle : alle.filter(e => e.art === filter);
    }

    document.querySelectorAll('.head__tools [data-filter]').forEach(k => k.onclick = () => {
        filter = k.dataset.filter;
        document.querySelectorAll('.head__tools [data-filter]').forEach(x => x.classList.remove('an'));
        k.classList.add('an');
        zeichnen();
    });

    document.getElementById('automatik').onclick = function () {
        automatik = !automatik;
        this.textContent = automatik ? 'Wechsel: automatisch' : 'Wechsel: von Hand';
        this.classList.toggle('an', automatik);
        zeichnen();
    };

    zeichnen();
})();
