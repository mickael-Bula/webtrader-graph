import * as Turbo from '@hotwired/turbo';

/**
 * Confirmation des formulaires qui portent data-turbo-confirm : une modale au style de l'application remplace la
 * fenêtre du navigateur. Le texte du bouton de confirmation se règle par formulaire avec data-confirm-label.
 *
 * L'élément <dialog> gère la touche Échap et garde le focus dans la modale.
 */
function confirmWithDialog(message, element) {
    const dialog = document.getElementById('confirm-dialog');
    if (!dialog) return Promise.resolve(window.confirm(message));

    dialog.querySelector('[data-confirm-message]').textContent = message;
    dialog.querySelector('[data-confirm-accept]').textContent = element.dataset.confirmLabel ?? 'Confirmer';
    dialog.returnValue = '';
    dialog.showModal();

    return new Promise((resolve) => {
        dialog.addEventListener('close', () => resolve(dialog.returnValue === 'confirm'), { once: true });
    });
}

// Un clic sur le fond, hors de la boîte, vaut un refus
document.addEventListener('click', (event) => {
    if (event.target instanceof HTMLDialogElement && event.target.id === 'confirm-dialog') {
        event.target.close('cancel');
    }
});

Turbo.config.forms.confirm = confirmWithDialog;
