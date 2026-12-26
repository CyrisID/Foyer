// Aus templates/settings/users.twig (bis 0.8.29 eingebettet).

const formular = document.getElementById('konto-formular');
const kopf = document.getElementById('formular-kopf');

function bearbeiten(konto) {
    formular.id.value = konto.id;
    formular.username.value = konto.username;
    formular.display_name.value = konto.display_name || '';
    formular.password.value = '';
    formular.role.value = konto.role;
    formular.request_limit.value = konto.request_limit ?? '';
    formular.auto_approve.checked = !!Number(konto.auto_approve);
    kopf.textContent = 'Konto ' + konto.username + ' bearbeiten';
    formular.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function zuruecksetzen() {
    formular.reset();
    formular.id.value = '';
    kopf.textContent = 'Neues Konto';
}
