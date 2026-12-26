// Aus templates/handy/media.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const eintragDaten = document.currentScript.dataset;

async function profilAendern(feld) {
    feld.disabled = true;

    const antwort = await foyerPost(eintragDaten.urlEintragProfil,
                                    { profile_id: feld.value });

    feld.disabled = false;

    if (antwort) {
        // Nach dem Wechsel sucht Foyer sofort nach. Ohne diesen Hinweis
        // wüsste niemand, dass gerade etwas passiert.
        feld.insertAdjacentHTML('afterend',
            '<span class="profilwahl__hinweis">auf ' + antwort.profil + ' geändert, wird gesucht</span>');
    }
}

document.querySelectorAll('.staffelblock__kopf').forEach(k => k.onclick = () => {
    k.parentElement.classList.toggle('staffelblock--offen');
});

document.querySelectorAll('.dtl__mehrtext').forEach(b => b.onclick = () => {
    const t = b.previousElementSibling;
    t.classList.toggle('dtl__text--kurz');
    b.textContent = t.classList.contains('dtl__text--kurz') ? 'mehr' : 'weniger';
});

async function angabenAuffrischen(knopf) {
    knopf.disabled = true;
    const antwort = await foyerPost(eintragDaten.urlEintragMedienangaben);
    knopf.disabled = false;

    if (antwort) { alert('Wird aufgefrischt. Die Seite zeigt es nach dem nächsten Laden.'); }
}

async function eintragLoeschen() {
    if (!confirm('«' + eintragDaten.itemTitle + '» aus der Bibliothek löschen?')) { return; }

    const antwort = await foyerPost(eintragDaten.urlEintragLoeschen,
                                    { dateien: '0' });

    if (antwort) { location.href = eintragDaten.urlBestand; }
}

/* Aufnehmen heisst: Eintrag anlegen, Metadaten holen, suchen. Alles Fehlende
   in EINER Anfrage — fünf hintereinander bleiben bei der dritten hängen. */
async function reiheAlleAufnehmen(knopf) {
    knopf.disabled = true;
    knopf.textContent = 'wird aufgenommen';

    /* Kennung und Titel als Paar: so kann keine Liste gegen die andere
       verrutschen. Object.values, weil Twig nach dem Filtern die Schlüssel
       behält und daraus ein Objekt statt einer Liste wird. */
    const teile = Object.values(JSON.parse(knopf.dataset.teile));
    const titel = {};
    teile.forEach(([kennung, name]) => { titel[kennung] = name; });

    const antwort = await foyerPost(eintragDaten.urlReiheAufnehmen,
        { tmdb_ids: teile.map(([kennung]) => String(kennung)), titel: titel });

    if (!antwort) {
        knopf.disabled = false;
        knopf.textContent = 'Erneut versuchen';

        return;
    }

    location.reload();
}
