// Aus templates/wizard/_befund.twig (bis 0.8.29 eingebettet).

/*
 * Ohne Alpine, aus demselben Grund wie die Aktivitätsanzeige in base.twig:
 * die Inhaltsrichtlinie verbietet eval, und Alpine braucht es für jeden
 * Ausdruck. Text kommt nur über textContent hinein — die Meldungen stammen
 * vom Indexer oder Download-Client.
 */
document.querySelectorAll('.befund[data-ziel]:not([data-bereit])').forEach((box) => {
    box.dataset.bereit = '1';

    const knopf = box.querySelector('[data-pruefen]');
    const gelungen = box.querySelector('[data-gelungen]');
    const gescheitert = box.querySelector('[data-gescheitert]');
    const protokollKnopf = box.querySelector('[data-protokoll]');
    const ergebnis = box.querySelector('[data-ergebnis]');
    const stufen = box.querySelector('.befund__stufen');
    const aufrufe = box.querySelector('[data-aufrufe]');
    const aufrufliste = box.querySelector('[data-aufrufliste]');

    const teil = (tag, klasse, text) => {
        const element = document.createElement(tag);
        if (klasse) { element.className = klasse; }
        if (text !== undefined && text !== null) { element.textContent = String(text); }
        return element;
    };

    const protokollZeigen = (an) => {
        aufrufe.hidden = !an;
        protokollKnopf.textContent = an ? 'Protokoll ausblenden' : 'Protokoll anzeigen';
    };

    protokollKnopf.addEventListener('click', () => protokollZeigen(aufrufe.hidden));

    knopf.addEventListener('click', async () => {
        knopf.disabled = true;
        knopf.textContent = 'Wird geprüft …';
        gelungen.hidden = gescheitert.hidden = protokollKnopf.hidden = ergebnis.hidden = true;

        const rumpf = {};
        for (const feld of box.closest('form').querySelectorAll('input[name], select[name]')) {
            rumpf[feld.name] = feld.type === 'checkbox' ? (feld.checked ? '1' : '') : feld.value;
        }

        const befund = await foyerPost(box.dataset.ziel, rumpf);

        knopf.disabled = false;
        knopf.textContent = 'Verbindung prüfen';

        if (!befund) { return; }

        box.querySelector('[data-dauer]').textContent = befund.dauer;
        gelungen.hidden = !befund.gelungen;
        gescheitert.hidden = !!befund.gelungen;
        protokollKnopf.hidden = false;

        stufen.replaceChildren(...(befund.stufen || []).map((stufe) => {
            const zeile = teil('div', 'row');
            const marke = teil('span', 'mark mark--' + ({ ok: 'complete', hinweis: 'upgradable', fehler: 'missing' }[stufe.ergebnis] || 'missing'));
            const titel = teil('span', 'row__title');

            titel.append(teil('strong', '', stufe.name), teil('span', 'dim', stufe.meldung));
            if (stufe.rat) { titel.append(teil('span', 'befund__rat', stufe.rat)); }

            zeile.append(marke, titel, teil('span', 'row__size', stufe.dauer ? stufe.dauer + ' ms' : ''));
            return zeile;
        }));

        aufrufliste.replaceChildren(...(befund.aufrufe || []).map((aufruf) => {
            const block = teil('div', 'aufruf');
            const kopf = teil('div', 'aufruf__kopf');

            kopf.append(
                teil('span', 'chip ' + (aufruf.fehler ? 'chip--err' : 'chip--ok'), aufruf.status),
                teil('span', 'release', aufruf.methode + ' ' + aufruf.url),
                teil('span', 'dim', aufruf.dauer + ' ms')
            );
            block.append(kopf, teil('pre', 'aufruf__rumpf', aufruf.auszug));
            return block;
        }));

        ergebnis.hidden = false;

        // Bei einem Fehlschlag das Protokoll gleich aufklappen: dann ist es
        // genau der Moment, in dem man es braucht.
        protokollZeigen(!befund.gelungen);
    });
});
