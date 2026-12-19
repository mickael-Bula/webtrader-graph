import { Controller } from '@hotwired/stimulus';

/**
 * Formulaire « Ajouter une position » : une position CORE a son propre cycle, sans rang ni cible de revente.
 * Ces champs sont désactivés (donc non envoyés) tant que CORE est coché ; le serveur refuse de toute façon leur saisie.
 */
export default class extends Controller {
    static targets = ['type', 'tradingOnly'];

    connect() {
        // Le formulaire peut revenir d'un refus avec CORE déjà coché
        this.toggle();
    }

    toggle() {
        const isCore = this.typeTarget.querySelector('input[type="radio"]:checked')?.value === 'core';
        this.tradingOnlyTargets.forEach((field) => {
            field.disabled = isCore;
        });
    }
}
