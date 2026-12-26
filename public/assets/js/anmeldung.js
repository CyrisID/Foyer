// Aus templates/login.twig (bis 0.8.29 eingebettet).

(function () {
    const formular = document.querySelector('.login__box');
    const benutzer = document.getElementById('username');
    const kennwort = document.getElementById('password');
    const auge = document.querySelector('.login__auge');
    const feststell = document.querySelector('.login__caps');
    const knopf = document.querySelector('.login__knopf');
    const knopfText = document.querySelector('.login__knopf-text');
    const warte = document.querySelector('[data-warte]');

    // Kein autofocus im Markup: damit klappte der Browser seine
    // Kennwortverwaltung sofort auf, noch bevor die Seite stand. Am Telefon
    // gar nicht, dort schöbe die Tastatur alles weg.
    const scharfstellen = () => {
        if (!matchMedia('(pointer: fine)').matches || warte) { return; }
        (benutzer.value ? kennwort : benutzer).focus({ preventScroll: true });
    };
    setTimeout(scharfstellen, 900);

    auge.addEventListener('click', () => {
        const zeigen = kennwort.type === 'password';
        kennwort.type = zeigen ? 'text' : 'password';
        auge.setAttribute('aria-pressed', zeigen ? 'true' : 'false');
        auge.setAttribute('aria-label', zeigen ? 'Kennwort verbergen' : 'Kennwort anzeigen');
        kennwort.focus();
    });

    const feststelltaste = (ereignis) => {
        if (ereignis.getModifierState) {
            feststell.hidden = !ereignis.getModifierState('CapsLock');
        }
    };
    kennwort.addEventListener('keydown', feststelltaste);
    kennwort.addEventListener('keyup', feststelltaste);
    kennwort.addEventListener('blur', () => { feststell.hidden = true; });

    let unterwegs = false;
    formular.addEventListener('submit', (ereignis) => {
        if (unterwegs || knopf.disabled) { ereignis.preventDefault(); return; }
        unterwegs = true;
        knopf.classList.add('laeuft');
        knopfText.textContent = 'Anmelden …';
    });

    // Zurück aus dem Verlauf: der Knopf darf nicht im Laufen stehen bleiben.
    addEventListener('pageshow', () => {
        unterwegs = false;
        knopf.classList.remove('laeuft');
        if (!knopf.disabled) { knopfText.textContent = 'Anmelden'; }
    });

    if (!warte) { return; }

    const text = warte.querySelector('.login__warte-text');
    const ende = Date.now() + parseInt(warte.dataset.warte, 10) * 1000;

    const zaehlen = () => {
        const rest = Math.max(0, Math.ceil((ende - Date.now()) / 1000));

        if (rest === 0) {
            warte.classList.replace('login__hinweis--warte', 'login__hinweis--frei');
            text.textContent = 'Du kannst es wieder versuchen.';
            knopf.disabled = false;
            knopfText.textContent = 'Anmelden';
            scharfstellen();
            return;
        }

        text.textContent = 'Zu viele Fehlversuche. Warte ' + (rest >= 60
            ? Math.ceil(rest / 60) + ' Minuten'
            : rest + (rest === 1 ? ' Sekunde' : ' Sekunden')) + ', dann geht es weiter.';
        knopfText.textContent = 'Warte ' + rest + ' s';
        setTimeout(zaehlen, 1000);
    };
    zaehlen();
})();
