// Aus templates/_staffelwahl.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const staffelwahlDaten = document.currentScript.dataset;

/*
 * Staffelauswahl.
 *
 * Die Liste kommt aus den Metadaten, nicht aus den Suchtreffern — und was hier
 * angekreuzt wird, sucht Foyer anschliessend selbst. Damit greifen
 * Qualitaetsprofil, Sprachfilter und Staffelpakete, was beim Griff nach genau
 * einem angeklickten Release nicht der Fall waere.
 */
let serie = null;
const gewaehlt = new Set();

/*
 * Woher der Klick kam.
 *
 * Ein Treffer bei «Entdecken» ist ein Release, und ein Serienrelease nennt
 * Staffel und Folge. Diese Auskunft ging bisher verloren: die Auswahl oeffnete
 * sich ohne einen einzigen Haken, und wer dann «Alles» drueckte, bekam acht
 * Staffeln, obwohl er eine Folge gemeint hatte.
 */
let herkunft = null;

const schluessel = (s, f) => s + ':' + f;
const kommt = f => f.datum && f.datum > serie.heute;
const datumKurz = d => d ? d.split('-').reverse().join('.') : 'ohne Termin';

/** Holt die Staffeln und oeffnet die Auswahl. Fuer beide Wege derselbe Aufruf. */
async function staffelnHolen(knopf, rumpf, woher) {
    herkunft = (woher && woher.staffel !== undefined && woher.staffel !== null
        && woher.staffel !== '') ? woher : null;

    const beschriftung = knopf.textContent.trim();
    knopf.disabled = true;
    knopf.textContent = 'wird nachgeschlagen';

    const serie = await foyerPost(staffelwahlDaten.urlEntdeckenStaffeln, rumpf);

    knopf.disabled = false;
    knopf.textContent = beschriftung;

    if (serie) { staffelauswahl(serie); }
}

function auswahlSchliessen() {
    document.getElementById('blende').hidden = true;
    serie = null;
}

function staffelauswahl(daten) {
    serie = daten;
    gewaehlt.clear();

    const poster = document.getElementById('wposter');
    poster.hidden = !serie.poster;

    if (serie.poster) { poster.src = serie.poster; }

    document.getElementById('wtitel').textContent =
        serie.titel + (serie.jahr ? ' (' + serie.jahr + ')' : '');
    document.getElementById('wquelle').textContent =
        serie.staffeln.length + ' Staffeln laut ' + serie.quelle.toUpperCase()
        + ' · was du ankreuzt, sucht Foyer anschließend selbst';

    const nurFolge   = document.getElementById('wnurfolge');
    const nurStaffel = document.getElementById('wnurstaffel');
    const hatFolge   = herkunft !== null && Number(herkunft.folge) > 0;

    nurFolge.hidden   = !hatFolge;
    nurStaffel.hidden = herkunft === null;

    if (herkunft !== null) {
        const nr = Number(herkunft.staffel);

        if (hatFolge) {
            nurFolge.textContent = 'Nur S' + String(nr).padStart(2, '0')
                + 'E' + String(Number(herkunft.folge)).padStart(2, '0');
        }

        nurStaffel.textContent = 'Ganze Staffel ' + nr;
    }

    document.getElementById('wliste').innerHTML = serie.staffeln.map(s => {
        const kommend = s.folgen.filter(kommt).length;
        const da      = s.folgen.filter(f => f.da).length;
        const zusatz  = [
            s.folgen.length + (s.folgen.length === 1 ? ' Folge' : ' Folgen'),
            da ? da + ' vorhanden' : null,
            kommend ? kommend + ' kommend' : null
        ].filter(Boolean).join(' · ');

        return '<div class="staffel" data-s="' + s.nr + '">'
            + '<div class="staffel__kopf">'
            + '<input type="checkbox" class="haken" data-staffel="' + s.nr + '">'
            + '<span class="staffel__pfeil">&#9654;</span>'
            + '<span class="staffel__name">' + (s.nr === 0 ? 'Extras' : 'Staffel ' + s.nr) + '</span>'
            + '<span class="staffel__zahl">' + zusatz + '</span>'
            + '</div><div class="folgen">'
            + s.folgen.map(f =>
                '<label class="folge' + (kommt(f) ? ' folge--kommt' : '') + (f.da ? ' folge--da' : '') + '">'
                + '<input type="checkbox" class="haken" data-f="' + schluessel(s.nr, f.nr) + '"'
                + (f.da ? ' disabled' : '') + '>'
                + '<span class="folge__nr">S' + String(s.nr).padStart(2, '0')
                + 'E' + String(f.nr).padStart(2, '0') + '</span>'
                + '<span class="folge__titel"></span>'
                + '<span class="folge__datum">'
                + (f.da ? 'vorhanden' : (kommt(f) ? 'ab ' + datumKurz(f.datum) : datumKurz(f.datum)))
                + '</span></label>').join('')
            + '</div></div>';
    }).join('');

    // Titel als Text nachtragen: sie kommen aus einer fremden Quelle und
    // haetten in der Zeichenkette oben nichts verloren.
    serie.staffeln.forEach(s => s.folgen.forEach((f, i) => {
        const zeile = document.querySelectorAll('.staffel[data-s="' + s.nr + '"] .folge')[i];
        zeile.querySelector('.folge__titel').textContent = f.titel;
    }));

    document.querySelectorAll('.staffel__kopf').forEach(k => k.onclick = e => {
        if (e.target.matches('input')) { return; }
        k.parentElement.classList.toggle('staffel--offen');
    });

    document.querySelectorAll('[data-staffel]').forEach(h => h.onchange = () => {
        const s = serie.staffeln.find(x => String(x.nr) === h.dataset.staffel);
        s.folgen.forEach(f => {
            if (f.da) { return; }
            h.checked ? gewaehlt.add(schluessel(s.nr, f.nr)) : gewaehlt.delete(schluessel(s.nr, f.nr));
        });
        haken();
    });

    document.querySelectorAll('[data-f]').forEach(h => h.onchange = () => {
        h.checked ? gewaehlt.add(h.dataset.f) : gewaehlt.delete(h.dataset.f);
        haken();
    });

    if (Array.isArray(serie.vorauswahl)) {
        // Beim Ändern gilt, was schon eingestellt ist. Eine Voreinstellung
        // würde hier stillschweigend etwas anderes daraus machen.
        serie.vorauswahl.forEach(k => gewaehlt.add(k));
        haken();
    } else if (herkunft !== null) {
        // Kam der Klick von einer bestimmten Folge, ist das Engste
        // voreingestellt, was dazu passt. «Alles» war hier die falsche
        // Vorgabe: wer eine Folge anklickt, meint selten acht Staffeln — und
        // müsste sie sonst einzeln wieder abwählen.
        vorauswahl(Number(herkunft.folge) > 0 ? 'nur-folge' : 'nur-staffel');
    } else {
        vorauswahl('erschienen');
    }

    document.getElementById('blende').hidden = false;
}

/*
 * Der Haken einer Staffel kennt drei Zustaende: keine, alle, ein Teil. Ohne
 * den dritten muesste man raten, ob hinter einer leeren Staffel nichts steckt
 * oder eine einzelne Folge.
 */
function haken() {
    serie.staffeln.forEach(s => {
        const moeglich = s.folgen.filter(f => !f.da);
        const n = moeglich.filter(f => gewaehlt.has(schluessel(s.nr, f.nr))).length;
        const h = document.querySelector('[data-staffel="' + s.nr + '"]');

        h.checked = n > 0 && n === moeglich.length;
        h.indeterminate = n > 0 && n < moeglich.length;

        s.folgen.forEach(f => {
            const fh = document.querySelector('[data-f="' + schluessel(s.nr, f.nr) + '"]');
            if (fh && !fh.disabled) { fh.checked = gewaehlt.has(schluessel(s.nr, f.nr)); }
        });
    });

    // Gezaehlt wird nur, was es noch nicht gibt. Vorhandene Folgen stehen beim
    // Aendern einer Serie in der Vorauswahl, haben aber keinen Haken: «5 Folgen
    // aus 1 Staffel» bei lauter leeren Kaestchen war nicht zu verstehen.
    const vorhanden = new Set();
    serie.staffeln.forEach(s => s.folgen.forEach(f => { if (f.da) { vorhanden.add(schluessel(s.nr, f.nr)); } }));
    const offen = [...gewaehlt].filter(k => !vorhanden.has(k));
    const n = offen.length;
    const staffeln = new Set(offen.map(k => k.split(':')[0])).size;

    document.getElementById('wbilanz').innerHTML = n === 0
        ? '<span class="dim">nichts ausgewählt</span>'
        : '<strong>' + n + '</strong> ' + (n === 1 ? 'Folge' : 'Folgen')
          + ' aus <strong>' + staffeln + '</strong> ' + (staffeln === 1 ? 'Staffel' : 'Staffeln');

    // Beim Aendern einer aufgenommenen Serie heisst «nichts» auch etwas:
    // keine fehlende Folge mehr suchen.
    document.getElementById('waufnehmen').disabled = n === 0 && !serie.item_id;
}

function vorauswahl(art) {
    gewaehlt.clear();

    const neueste = Math.max(...serie.staffeln.map(x => x.nr));

    serie.staffeln.forEach(s => s.folgen.forEach(f => {
        if (f.da) { return; }

        const k = schluessel(s.nr, f.nr);

        // Extras bleiben aussen vor: dort stehen Making-ofs und Sonderfolgen,
        // selten das, was jemand meint.
        if (art === 'alle') { gewaehlt.add(k); }
        else if (art === 'erschienen' && s.nr !== 0) { gewaehlt.add(k); }
        else if (art === 'neueste' && s.nr === neueste) { gewaehlt.add(k); }
        else if (art === 'nur-staffel' && herkunft && s.nr === Number(herkunft.staffel)) { gewaehlt.add(k); }
        else if (art === 'nur-folge' && herkunft && s.nr === Number(herkunft.staffel)
                 && f.nr === Number(herkunft.folge)) { gewaehlt.add(k); }
    }));

    haken();
}

document.querySelectorAll('[data-schnell]').forEach(b =>
    b.onclick = () => vorauswahl(b.dataset.schnell));

document.getElementById('waufnehmen').onclick = async function () {
    this.disabled = true;
if (JSON.parse(staffelwahlDaten.darfhinzufuegen)) {
    this.textContent = 'wird aufgenommen';

    const antwort = await foyerPost(staffelwahlDaten.urlEntdeckenSerie, {
        title: serie.titel, year: serie.jahr, quelle: serie.quelle, id: serie.kennung,
        item_id: serie.item_id || '', folgen: [...gewaehlt].join(',')
    });

    if (!antwort) { this.disabled = false; this.textContent = 'Aufnehmen'; return; }

    this.textContent = 'wird gesucht';
    await foyerAufgabe(antwort.auftrag);
    location.href = staffelwahlDaten.urlEintrag + antwort.item_id;
} else {
    /*
     * Wer nur wuenschen darf, waehlt dieselben Folgen aus — der Antrag traegt
     * sie mit und die Freigabe uebernimmt sie. Vorher war ein Serienantrag
     * immer ein Antrag auf alles.
     */
    this.textContent = 'wird beantragt';

    const antwort = await foyerPost(staffelwahlDaten.urlAntraege, {
        title: serie.titel, year: serie.jahr, media_type: 'series',
        id: serie.kennung || '', quelle: serie.quelle || '',
        folgen: [...gewaehlt].join(',')
    });

    if (!antwort) { this.disabled = false; this.textContent = 'Aufnehmen'; return; }

    this.textContent = 'beantragt';
    setTimeout(auswahlSchliessen, 900);
}
};

document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && !document.getElementById('blende').hidden) { auswahlSchliessen(); }
});
