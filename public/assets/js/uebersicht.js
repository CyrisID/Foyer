// Aus templates/dashboard.twig (bis 0.8.29 eingebettet).

// Auf der Übersicht wird öfter gefragt als anderswo: hier schaut man zu.
window.foyerTakt = 3000;

(function () {
    const box = document.getElementById('aktivitaet');

    // Antragsteller haben den Block nicht (siehe oben).
    if (!box) { return; }

    const hintergrund = box.querySelector('[data-hintergrund]');
    const auftraege = box.querySelector('[data-liste="auftraege"]');
    const downloads = box.querySelector('[data-liste="downloads"]');
    const leer = box.querySelector('[data-leer]');

    const woerter = {
        queued: 'wartet', started: 'läuft', downloading: 'lädt', paused: 'pausiert',
        completed: 'fertig', warning: 'Hinweis', failed: 'fehlgeschlagen'
    };

    const teil = (tag, klasse) => {
        const element = document.createElement(tag);
        if (klasse) { element.className = klasse; }
        return element;
    };

    const anteil = (e) => e.size > 0 ? Math.round((e.size - e.size_left) / e.size * 100) : 0;

    /*
     * Zeilen werden wiederverwendet und nur nachgetragen, nicht jedes Mal
     * neu gebaut — sonst liefe die Einblendung alle drei Sekunden von vorn.
     * Text kommt ausschliesslich über textContent hinein: Release-Namen
     * stammen vom Indexer.
     */
    const abgleichen = (liste, eintraege, bauen, fuellen) => {
        const bisher = new Map([...liste.children].map(z => [z.dataset.id, z]));
        let vorige = null;

        for (const eintrag of eintraege) {
            const id = String(eintrag.id);
            let zeile = bisher.get(id);

            if (zeile) {
                bisher.delete(id);
            } else {
                zeile = bauen();
                zeile.dataset.id = id;
            }

            fuellen(zeile, eintrag);

            const platz = vorige ? vorige.nextElementSibling : liste.firstElementChild;
            if (zeile !== platz) { liste.insertBefore(zeile, platz); }
            vorige = zeile;
        }

        bisher.forEach(z => z.remove());
    };

    const auftragszeile = () => {
        const zeile = teil('div', 'row');
        zeile.append(teil('span', 'mark mark--downloading'), teil('span', 'row__title'),
                     teil('span', 'row__meta'), teil('span', 'row__size'));
        return zeile;
    };

    const downloadzeile = () => {
        const zeile = teil('div', 'row');
        const titel = teil('span', 'row__title');
        titel.append(teil('span', 'row__name'), ' ', teil('span', 'release'));
        const balken = teil('span', 'row__balken');
        const bar = teil('span', 'bar');
        bar.append(teil('span'));
        balken.append(bar);
        zeile.append(teil('span', 'mark mark--downloading'), titel, teil('span', 'row__meta'),
                     balken, teil('span', 'row__size'));
        return zeile;
    };

    document.addEventListener('foyer:aktivitaet', (ereignis) => {
        const { commands, queue } = ereignis.detail;

        hintergrund.hidden = commands.length === 0;
        abgleichen(auftraege, commands, auftragszeile, (zeile, c) => {
            zeile.querySelector('.mark').style.setProperty('--fill', c.progress + '%');
            // Der Name, unter dem die Aufgabe auch auf der Systemseite steht,
            // und der Zustand in Worten: hier stand «RefreshMetadata» und
            // daneben «queued».
            zeile.querySelector('.row__title').textContent = c.titel || c.name;
            zeile.querySelector('.row__meta').textContent = c.message || woerter[c.status] || c.status;
            zeile.querySelector('.row__size').textContent = c.progress + ' %';
        });

        leer.hidden = queue.length > 0;
        downloads.hidden = queue.length === 0;
        abgleichen(downloads, queue, downloadzeile, (zeile, e) => {
            const stand = anteil(e);
            zeile.querySelector('.mark').style.setProperty('--fill', stand + '%');
            zeile.querySelector('.row__name').textContent = e.item_title || 'nicht zugeordnet';
            zeile.querySelector('.release').textContent = e.title;
            // Ein Hinweis mit Ursache wartet auf seinen Import (oder aufs
            // Entpacken beim Client) und laeuft von selbst weiter.
            zeile.querySelector('.row__meta').textContent = e.status === 'warning' && e.hindernis
                ? (e.hindernis === 'entpackplatz' ? 'Entpacken wartet' : 'Import wartet')
                : (woerter[e.status] || e.status);
            zeile.querySelector('.bar').classList.toggle('bar--live', e.status === 'downloading');
            zeile.querySelector('.bar span').style.width = stand + '%';
            zeile.querySelector('.row__size').textContent = stand + ' %';
        });
    });
})();

(function () {
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) { return; }

    document.querySelectorAll('[data-zaehlen]').forEach((feld) => {
        const teile = feld.textContent.trim().match(/^(\d+)(.*)$/);
        if (!teile || teile[1] === '0') { return; }

        const ziel = parseInt(teile[1], 10);
        const rest = teile[2];
        const dauer = 1100;
        const start = performance.now();

        const schritt = (jetzt) => {
            const t = Math.min(1, (jetzt - start) / dauer);
            feld.textContent = Math.round(ziel * (1 - Math.pow(1 - t, 3))) + rest;
            if (t < 1) { requestAnimationFrame(schritt); }
        };

        feld.textContent = '0' + rest;
        requestAnimationFrame(schritt);
    });
})();
