import { Controller } from '@hotwired/stimulus';

/**
 * Fenêtre flottante construite sur un élément <details> : elle se referme sans rien enregistrer par son bouton
 * « Annuler », la touche Échap ou un clic ailleurs dans la page.
 */
export default class extends Controller {
    connect() {
        this.closeOnOutsideClick = (event) => {
            if (this.element.open && !this.element.contains(event.target)) this.close();
        };
        this.closeOnEscape = (event) => {
            if (event.key === 'Escape' && this.element.open) this.close();
        };
        document.addEventListener('click', this.closeOnOutsideClick);
        document.addEventListener('keydown', this.closeOnEscape);
    }

    disconnect() {
        document.removeEventListener('click', this.closeOnOutsideClick);
        document.removeEventListener('keydown', this.closeOnEscape);
    }

    /**
     * Referme la fenêtre et remet la date proposée par défaut
     */
    close() {
        this.element.open = false;
        this.element.querySelector('form')?.reset();
    }
}
