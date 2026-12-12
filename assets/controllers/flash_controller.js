import { Controller } from '@hotwired/stimulus';

/**
 * Message affiché après une action : il se ferme par sa croix et, si un délai est donné, disparaît seul.
 */
export default class extends Controller {
    static values = { autoHide: Number };

    connect() {
        if (this.autoHideValue > 0) {
            this.timer = setTimeout(() => this.close(), this.autoHideValue);
        }
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    /**
     * Estompe le message, puis le retire de la page
     */
    close() {
        clearTimeout(this.timer);
        this.element.classList.add('opacity-0');
        setTimeout(() => this.element.remove(), 200);
    }
}
