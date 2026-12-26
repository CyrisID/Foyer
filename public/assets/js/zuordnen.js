// Aus templates/zuordnen.twig (bis 0.8.29 eingebettet). Werte aus der Vorlage
// kommen als data-Attribute am <script>-Tag.
const zuordnenDaten = document.currentScript.dataset;

async function waehlen(knopf, kennung, quelle) {
    const anzeige = document.querySelector('.tafel__fuss .pruefung');
    knopf.disabled = true;
    knopf.textContent = 'wird übernommen';

    const antwort = await foyerPost(zuordnenDaten.urlEintragZuordnen,
                                    { kennung: kennung, quelle: quelle });
    if (!antwort) { knopf.disabled = false; knopf.textContent = 'Diesen nehmen'; return; }

    anzeige.className = 'pruefung';
    anzeige.textContent = 'zugeordnet, die Metadaten werden geholt …';

    // Auf den Auftrag warten. Sonst zeigte die Detailseite den alten Stand und
    // man müsste selbst neu laden, bis sich etwas tut.
    const stand = await foyerAufgabe(antwort.auftrag, s => {
        if (s.meldung) { anzeige.textContent = s.meldung; }
    });

    if (stand.fertig && stand.status === 'completed') {
        anzeige.textContent = 'fertig';
        anzeige.className = 'pruefung pruefung--ok';
        location.href = zuordnenDaten.urlEintrag;
        return;
    }

    // Auch wenn es hakt, ist die Zuordnung gespeichert. Weiterleiten wäre
    // hier falsch: die Meldung soll stehenbleiben.
    anzeige.textContent = stand.meldung || 'Der Auftrag ist nicht durchgelaufen.';
    anzeige.className = 'pruefung pruefung--err';
    knopf.disabled = false;
    knopf.textContent = 'Diesen nehmen';
}

async function loesen(knopf) {
    const anzeige = document.querySelector('.tafel__fuss .pruefung');
    knopf.disabled = true;
    const antwort = await foyerPost(zuordnenDaten.urlEintragZuordnungLoesen);
    if (!antwort) { knopf.disabled = false; return; }
    anzeige.textContent = 'aufgehoben';
    setTimeout(() => location.reload(), 700);
}
