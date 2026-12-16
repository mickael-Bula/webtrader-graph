import { Controller } from '@hotwired/stimulus';
import { gapPercent, leveragedPercent, leveragedPrice, parseNumber, targetLevel } from '../dashboard/calculator.js';

/**
 * Relie les champs de la calculatrice d'écarts à ses calculs. La sortie et l'écart se déduisent l'un de l'autre :
 * le dernier des deux saisi à la main fait foi.
 */
export default class extends Controller {
    static targets = ['entry', 'exit', 'percent', 'leverage', 'price', 'leveragedPercent', 'leveragedPrice'];

    connect() {
        this.source = 'exit';
        this.update();
    }

    fromExit() {
        this.source = 'exit';
        this.update();
    }

    fromPercent() {
        this.source = 'percent';
        this.update();
    }

    update() {
        const entry = parseNumber(this.entryTarget.value);
        let percent;

        if (this.source === 'exit') {
            percent = gapPercent(entry, parseNumber(this.exitTarget.value));
            this.percentTarget.value = format(percent, '');
        } else {
            percent = parseNumber(this.percentTarget.value);
            this.exitTarget.value = format(targetLevel(entry, percent), '');
        }

        const leverage = parseNumber(this.leverageTarget.value);
        const price = parseNumber(this.priceTarget.value);

        this.leveragedPercentTarget.textContent = format(leveragedPercent(percent, leverage), '--', ' %');
        this.leveragedPriceTarget.textContent = format(leveragedPrice(price, percent, leverage), '--', ' €');
    }
}

/**
 * Nombre à deux décimales à la française, suivi de son unité ; `missing` s'il n'y a pas de résultat
 */
function format(value, missing, unit = '') {
    if (value === null) return missing;

    return value.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + unit;
}
