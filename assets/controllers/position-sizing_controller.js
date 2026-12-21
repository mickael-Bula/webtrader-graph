import { Controller } from '@hotwired/stimulus';
import { lineShare, parseNumber, sizingWarning } from '../settings/position_sizing.js';

/**
 * Taille d'une ligne sur la page Configuration : n'affiche que le champ du mode choisi (montant fixe ou pourcentage),
 * et avertit dès que la ligne dépasse la part du portefeuille conseillée. Le champ masqué reste envoyé : le serveur
 * l'ignore et garde la valeur du plan. Sans JavaScript, les deux champs restent visibles.
 */
export default class extends Controller {
    static targets = ['sizing', 'capital', 'percent', 'amount', 'percentRow', 'amountRow', 'warning'];

    connect() {
        // Le formulaire peut revenir d'un refus avec l'autre mode coché
        this.update();
    }

    update() {
        const sizing = this.sizingTarget.querySelector('input[type="radio"]:checked')?.value ?? null;
        this.percentRowTarget.hidden = sizing !== 'percent';
        this.amountRowTarget.hidden = sizing !== 'fixed';

        const warning = sizingWarning(lineShare({
            sizing,
            capital: parseNumber(this.capitalTarget.value),
            positionSize: parseNumber(this.amountTarget.value),
            percent: parseNumber(this.percentTarget.value),
        }));
        this.warningTarget.textContent = warning ?? '';
        this.warningTarget.hidden = warning === null;
    }
}
